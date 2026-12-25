<?php

namespace App\Services;

use App\Models\HousekeepingTask;
use App\Models\MaintenanceRequest;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomNight;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

class HousekeepingService
{
    public function __construct(private AvailabilityService $availability, private StayService $stays) {}

    public function start(HousekeepingTask $t): void
    {
        if ($t->status !== 'pending') throw new DomainException('This task has already started.');
        $t->update(['status' => 'in_progress', 'started_at' => now(), 'assigned_to' => $t->assigned_to ?? auth('web')->id()]);
        if ($t->room->status === 'dirty') $t->room->update(['status' => 'cleaning']);
    }

    public function finish(HousekeepingTask $t, array $done = []): void
    {
        if ($t->status !== 'in_progress') throw new DomainException('Start the task first.');
        $list = array_map(fn ($c, $i) => ['item' => $c['item'], 'done' => in_array($i, $done)], $t->checklist ?? [], array_keys($t->checklist ?? []));
        if (array_filter($list, fn ($c) => ! $c['done'])) throw new DomainException('Tick every checklist item before finishing.');
        DB::transaction(function () use ($t, $list) {
            $inspect = $t->property->inspection_required;
            $t->update(['status' => $inspect ? 'inspection' : 'approved', 'checklist' => $list, 'finished_at' => now()]);
            if (in_array($t->room->status, ['cleaning', 'dirty'])) $inspect ? $t->room->update(['status' => 'inspection']) : $this->makeReady($t->room);
        });
    }

    public function inspect(HousekeepingTask $t, bool $pass, ?string $note = null): void
    {
        if ($t->status !== 'inspection') throw new DomainException('This room is not waiting for inspection.');
        DB::transaction(function () use ($t, $pass, $note) {
            if ($pass) {
                $t->update(['status' => 'approved', 'inspected_by' => auth('web')->id(), 'inspected_at' => now(), 'note' => $note]);
                if ($t->room->status === 'inspection') $this->makeReady($t->room);
            } else {
                $t->update(['status' => 'pending', 'note' => $note ?: 'Sent back at inspection', 'checklist' => array_map(fn ($c) => ['item' => $c['item'], 'done' => false], $t->checklist ?? [])]);
                if ($t->room->status === 'inspection') $t->room->update(['status' => 'dirty']);
            }
        });
    }

    /** Only route back to "ready for sale". A room with open serious maintenance stays out. */
    public function makeReady(Room $room): void
    {
        $blocked = MaintenanceRequest::where('room_id', $room->id)->whereIn('severity', ['high', 'critical'])->where('status', '!=', 'approved')->exists();
        $room->update(['status' => $blocked ? 'maintenance' : 'ready']);
    }

    /** @return array{0:MaintenanceRequest,1:array} request, and nights already sold that need moving */
    public function report(array $d): array
    {
        return DB::transaction(function () use ($d) {
            $m = MaintenanceRequest::create($d + ['number' => Sequence::next('maintenance', 'MR'), 'reported_by' => auth('web')->id()]);
            $conflicts = [];
            if ($m->room_id && in_array($m->severity, ['high', 'critical'])) {
                $from = $m->property->today();
                $conflicts = $this->blockFree($m, $from->toDateString(), $from->addDays(max(1, $m->expected_days))->toDateString());
                if (! in_array($m->room->status, ['occupied', 'checkout'])) $m->room->update(['status' => 'maintenance']);
            }
            return [$m, $conflicts];
        }, 3);
    }

    private function blockFree(MaintenanceRequest $m, string $from, string $to): array
    {
        $this->availability->lockTypes([$m->room->room_type_id]);
        $taken = RoomNight::where('room_id', $m->room_id)->where('night', '>=', $from)->where('night', '<', $to)->sharedLock()->get()->map(fn ($n) => $n->night->toDateString());
        $b = RoomBlock::create(['room_id' => $m->room_id, 'starts_on' => $from, 'ends_on' => $to, 'reason' => "{$m->number}: {$m->title}", 'maintenance_request_id' => $m->id, 'created_by' => auth('web')->id()]);
        foreach (array_diff(AvailabilityService::nights($from, $to), $taken->all()) as $n) $this->availability->occupy($m->room, $n, \Carbon\CarbonImmutable::parse($n)->addDay()->toDateString(), 'block', $b->id);
        return $taken->all();
    }

    /** Overnight: a repair that overran keeps its room off sale for one more day. */
    public function extendOverdue(): void
    {
        foreach (MaintenanceRequest::whereNotNull('room_id')->whereIn('severity', ['high', 'critical'])->where('status', '!=', 'approved')->get() as $m) {
            $today = $m->property->today();
            if (! RoomBlock::where('maintenance_request_id', $m->id)->whereNull('released_at')->where('ends_on', '>', $today->toDateString())->exists()) {
                DB::transaction(fn () => $this->blockFree($m, $today->toDateString(), $today->addDay()->toDateString()), 3);
            }
        }
    }

    public function resolve(MaintenanceRequest $m, string $resolution, mixed $cost): void
    {
        if (! in_array($m->status, ['open', 'in_progress'])) throw new DomainException('This request is already resolved.');
        $m->update(['status' => 'resolved', 'resolution' => $resolution, 'cost' => $cost ?: 0, 'resolved_at' => now()]);
    }

    public function approve(MaintenanceRequest $m): void
    {
        if ($m->status !== 'resolved') throw new DomainException('The work must be resolved before approval.');
        DB::transaction(function () use ($m) {
            $m->update(['status' => 'approved', 'approved_by' => auth('web')->id()]);
            foreach (RoomBlock::with('room.property')->where('maintenance_request_id', $m->id)->whereNull('released_at')->get() as $b) $this->availability->unblock($b);
            if ($m->asset && $m->asset->service_interval_days) $m->asset->update(['next_service_on' => now()->addDays($m->asset->service_interval_days)->toDateString()]);
            if ($m->room && $m->room->status === 'maintenance') $this->stays->toHousekeeping($m->room, 'after maintenance');
        }, 3);
    }
}
