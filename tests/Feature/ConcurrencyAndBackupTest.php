<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real parallel processes and a real dump, so these commit to the test database instead of using a rolled-back transaction. */
class ConcurrencyAndBackupTest extends TestCase
{
    public function beginDatabaseTransaction() {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--seed' => true, '--force' => true]);
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh', ['--seed' => true, '--force' => true]);
        parent::tearDown();
    }

    private function race(int $n, ?int $room): array
    {
        $from = $this->property->today()->addDays(3);
        $at = microtime(true) + 2.5;
        $ps = array_map(function () use ($from, $at, $room) {
            $p = new Process([PHP_BINARY, 'artisan', 'erp:probe', $this->tenant->id, $this->type->id, $from->toDateString(), $from->addDays(2)->toDateString(), "--at=$at", ...($room ? ["--room=$room"] : [])], base_path(), ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_DATABASE' => 'hms_test', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array']);
            $p->start();
            return $p;
        }, range(1, $n));
        return array_map(function ($p) { $p->wait(); return trim($p->getOutput().$p->getErrorOutput()); }, $ps);
    }

    public function test_ten_simultaneous_bookings_cannot_oversell_three_rooms(): void
    {
        $this->hotel(rooms: 3);
        $out = $this->race(10, null);
        $won = array_filter($out, fn ($o) => str_starts_with($o, 'BOOKED'));
        $lost = array_filter($out, fn ($o) => str_starts_with($o, 'REFUSED'));
        $this->assertCount(3, $won, implode("\n", $out));
        $this->assertCount(7, $lost, implode("\n", $out));
        $this->assertSame(3, Reservation::count());
    }

    public function test_eight_people_assigning_the_same_room_give_one_winner(): void
    {
        $this->hotel(rooms: 8);
        $room = Room::first();
        $out = $this->race(8, $room->id);
        $this->assertCount(1, array_filter($out, fn ($o) => str_starts_with($o, 'BOOKED')), implode("\n", $out));
        $this->assertSame(2, RoomNight::where('room_id', $room->id)->count());
        $this->assertSame(1, Reservation::count());
    }

    public function test_backup_restores_into_a_new_database_and_detects_damage(): void
    {
        $this->hotel();
        $r = $this->book(2);
        app(\App\Services\InvoiceService::class)->proforma($r->folio);
        $svc = app(BackupService::class);
        $b = $svc->run();
        $this->assertSame('ok', $b->status, (string) $b->error);
        $this->assertNotNull($b->verified_at);
        $path = \Illuminate\Support\Facades\Storage::path($b->path);
        $this->assertStringNotContainsString('Kivu View', file_get_contents($path));
        DB::statement('drop database if exists hms_restored');
        DB::statement('create database hms_restored');
        try {
            $svc->restore($path, 'hms_restored');
            $this->assertSame(Reservation::count(), DB::table('hms_restored.reservations')->count());
            $this->assertSame(Invoice::first()->number, DB::table('hms_restored.invoices')->value('number'));
            $this->assertSame(6, count(DB::select("select trigger_name from information_schema.triggers where trigger_schema='hms_restored'")));
            $x = file_get_contents($path);
            $x[1000] = chr(ord($x[1000]) ^ 1);
            file_put_contents($bad = $path.'.bad', $x);
            $this->expectException(\App\Services\DomainException::class);
            $svc->restore($bad, 'hms_restored');
        } finally {
            DB::statement('drop database if exists hms_restored');
            @unlink($path); @unlink($path.'.bad');
        }
    }
}
