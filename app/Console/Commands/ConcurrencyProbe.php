<?php

namespace App\Console\Commands;

use App\Models\Guest;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\DomainException;
use App\Services\ReservationService;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/** Used by the automated tests: several of these run as separate processes and fight over the same room. */
class ConcurrencyProbe extends Command
{
    protected $signature = 'erp:probe {tenant} {type} {from} {to} {--room=} {--at=}';
    protected $description = 'Test helper: try one booking from a separate process';
    protected $hidden = true;

    public function handle(ReservationService $svc): int
    {
        if (app()->isProduction()) return 2;
        return Tenancy::current()->run(Tenant::findOrFail($this->argument('tenant')), function () use ($svc) {
            $type = RoomType::findOrFail($this->argument('type'));
            Property::findOrFail($type->property_id);
            $guest = Guest::create(['first_name' => 'Probe', 'last_name' => (string) getmypid()]);
            while (microtime(true) < (float) $this->option('at')) usleep(200);
            try {
                $r = $svc->create(['property_id' => $type->property_id, 'guest' => $guest, 'arrival' => $this->argument('from'), 'departure' => $this->argument('to'), 'rooms' => [['room_type_id' => $type->id, 'room_id' => $this->option('room') ?: null]]]);
                $this->line("BOOKED {$r->reference}");
            } catch (DomainException $e) { $this->line('REFUSED '.$e->getMessage()); }
            return 0;
        });
    }
}
