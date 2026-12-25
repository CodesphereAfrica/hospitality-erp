<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomNight;
use App\Models\RoomType;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for what can be sold. Desk, website, portal and API all come through here.
 * Two layers: a row lock on the room type while counting, and a unique (room, night) key underneath.
 */
class AvailabilityService
{
    public static function nights(string|\DateTimeInterface $from, string|\DateTimeInterface $to): array
    {
        $a = CarbonImmutable::parse($from)->startOfDay();
        $b = CarbonImmutable::parse($to)->startOfDay();
        if ($b <= $a) return [];
        return array_map(fn ($d) => $d->toDateString(), iterator_to_array(CarbonPeriod::create($a, '1 day', $b->subDay()), false));
    }

    /** Free rooms of a type on each night. With $lock, reads the latest committed rows and holds them. */
    public function perNight(RoomType $type, string $from, string $to, ?int $ignoreReservationRoom = null, bool $lock = false): array
    {
        $nights = self::nights($from, $to);
        $rooms = Room::where('room_type_id', $type->id)->where('is_active', true)->pluck('id');
        $taken = RoomNight::whereIn('room_id', $rooms)->whereBetween('night', [$nights[0] ?? $from, end($nights) ?: $from])
            ->when($ignoreReservationRoom, fn ($q) => $q->where(fn ($q) => $q->where('source', '!=', 'stay')->orWhere('source_id', '!=', $ignoreReservationRoom)))
            ->when($lock, fn ($q) => $q->sharedLock())->get(['night'])->countBy(fn ($n) => $n->night->toDateString());
        $demand = ReservationRoom::where('room_type_id', $type->id)->whereNull('room_id')->where('status', 'booked')
            ->where('arrival', '<', $to)->where('departure', '>', $from)
            ->when($ignoreReservationRoom, fn ($q) => $q->where('id', '!=', $ignoreReservationRoom))
            ->when($lock, fn ($q) => $q->sharedLock())->get(['arrival', 'departure']);
        $free = [];
        foreach ($nights as $n) {
            $pending = $demand->filter(fn ($d) => $d->arrival->toDateString() <= $n && $d->departure->toDateString() > $n)->count();
            $free[$n] = $rooms->count() - ($taken[$n] ?? 0) - $pending;
        }
        return $free;
    }

    public function free(RoomType $type, string $from, string $to, ?int $ignore = null, bool $lock = false): int
    {
        $n = $this->perNight($type, $from, $to, $ignore, $lock);
        return $n ? max(0, min($n)) : 0;
    }

    /** Specific rooms with no conflicting night. */
    public function freeRooms(RoomType $type, string $from, string $to, ?int $ignore = null): Collection
    {
        $busy = RoomNight::whereIn('night', self::nights($from, $to))
            ->when($ignore, fn ($q) => $q->where(fn ($q) => $q->where('source', '!=', 'stay')->orWhere('source_id', '!=', $ignore)))->select('room_id');
        return Room::where('room_type_id', $type->id)->where('is_active', true)->whereNotIn('id', $busy)->orderByRaw("status = 'ready' desc")->orderBy('number')->get();
    }

    /** Serializes bookings per room type. Must run inside a transaction, before counting. */
    public function lockTypes(array $typeIds): void
    {
        $ids = array_unique(array_map('intval', $typeIds));
        sort($ids);
        RoomType::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function assertFree(RoomType $type, string $from, string $to, int $count = 1, ?int $ignore = null): void
    {
        if ($this->free($type, $from, $to, $ignore, true) < $count) {
            throw new DomainException("{$type->name} is not available for every night from $from to $to.");
        }
    }

    public function occupy(Room $room, string $from, string $to, string $source, int $sourceId): void
    {
        $now = now();
        $rows = array_map(fn ($n) => ['tenant_id' => $room->tenant_id, 'room_id' => $room->id, 'night' => $n, 'source' => $source, 'source_id' => $sourceId, 'created_at' => $now, 'updated_at' => $now], self::nights($from, $to));
        try {
            DB::table('room_nights')->insert($rows);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException("Room {$room->number} is already taken on one or more of these nights.");
        }
    }

    public function release(string $source, int $sourceId, ?string $from = null): void
    {
        RoomNight::where(['source' => $source, 'source_id' => $sourceId])->when($from, fn ($q) => $q->where('night', '>=', $from))->delete();
    }

    public function block(Room $room, string $from, string $to, string $reason, ?int $maintenanceId = null): RoomBlock
    {
        if ($to <= $from) throw new DomainException('The block must end after it starts.');
        return DB::transaction(function () use ($room, $from, $to, $reason, $maintenanceId) {
            $this->lockTypes([$room->room_type_id]);
            $b = RoomBlock::create(['room_id' => $room->id, 'starts_on' => $from, 'ends_on' => $to, 'reason' => $reason, 'maintenance_request_id' => $maintenanceId, 'created_by' => auth('web')->id()]);
            $this->occupy($room, $from, $to, 'block', $b->id);
            return $b;
        }, 3);
    }

    public function unblock(RoomBlock $b): void
    {
        DB::transaction(function () use ($b) {
            $this->lockTypes([$b->room->room_type_id]);
            $this->release('block', $b->id, $b->room->property->today()->toDateString());
            $b->update(['released_at' => now()]);
        }, 3);
    }

    /** Data for the room rack. */
    public function rack(Property $p, string $from, int $days, array $filter = []): array
    {
        $to = CarbonImmutable::parse($from)->addDays($days)->toDateString();
        $rooms = Room::with('roomType')->where('property_id', $p->id)->where('is_active', true)
            ->when($filter['room_type_id'] ?? null, fn ($q, $v) => $q->where('room_type_id', $v))
            ->when($filter['floor'] ?? null, fn ($q, $v) => $q->where('floor', $v))
            ->when($filter['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderBy('room_type_id')->orderByRaw('length(number), number')->get();
        $bars = ReservationRoom::with('reservation.guest')->where('property_id', $p->id)->whereIn('status', ['booked', 'in_house', 'departed'])
            ->where('arrival', '<', $to)->where('departure', '>', $from)->get();
        $blocks = RoomBlock::whereIn('room_id', $rooms->pluck('id'))->whereNull('released_at')->where('starts_on', '<', $to)->where('ends_on', '>', $from)->get();
        return compact('rooms', 'bars', 'blocks');
    }

    public function occupancy(int $propertyId, string $date): float
    {
        $rooms = Room::where('property_id', $propertyId)->where('is_active', true)->count();
        if (! $rooms) return 0;
        $sold = ReservationRoom::where('property_id', $propertyId)->whereIn('status', ['booked', 'in_house', 'departed'])->where('arrival', '<=', $date)->where('departure', '>', $date)->count();
        return round($sold / $rooms * 100, 2);
    }
}
