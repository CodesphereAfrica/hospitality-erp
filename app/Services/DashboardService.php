<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Support\Money;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;

/** What each person sees on their own dashboard: which properties, which period, which boxes. */
class DashboardService
{
    /** key => [label, needs access to money] */
    public const BOXES = [
        'occupancy' => ['Occupancy now', false], 'arrivals' => ['Arrivals and departures today', false], 'ready' => ['Rooms ready', false], 'owed' => ['Money owed to us', true],
        'revenue' => ['Room revenue', true], 'adr' => ['Average daily rate', true], 'revpar' => ['Revenue per available room', true], 'cancelled' => ['Cancellations and returning guests', false],
        'compare' => ['Compare my properties', false], 'chart_revenue' => ['Chart: room revenue', true], 'chart_occupancy' => ['Chart: occupancy', false], 'chart_forecast' => ['Chart: booked for the next 14 days', false],
        'chart_sources' => ['Chart: where bookings come from', false], 'departments' => ['Revenue by department', true], 'payments' => ['Payments by method', true],
    ];
    public const PERIODS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    public function __construct(private ReportService $reports) {}

    public function settings(Membership $m, mixed $view, mixed $days): array
    {
        $p = $m->preferences['dashboard'] ?? [];
        $all = Property::where('is_active', true)->orderBy('id')->get();
        $saved = array_values(array_intersect($p['properties'] ?? [], $all->pluck('id')->all()));
        $ids = $view === 'all' ? $all->pluck('id')->all() : ($all->contains('id', (int) $view) ? [(int) $view] : ($saved ?: $all->pluck('id')->all()));
        $days = isset(self::PERIODS[(int) $days]) ? (int) $days : ($p['days'] ?? 30);
        return ['all' => $all, 'ids' => $ids, 'saved' => $saved, 'view' => $view === 'all' || $all->contains('id', (int) $view) ? (string) $view : 'mine', 'days' => $days, 'default_days' => $p['days'] ?? 30, 'hidden' => $p['hidden'] ?? []];
    }

    public function data(array $s, bool $money): array
    {
        return Tenancy::current()->focus($s['ids'], function () use ($s, $money) {
            $m = $this->reports->dashboard(null, $s['days']);
            $rows = [];
            if (count($s['ids']) > 1 && ! in_array('compare', $s['hidden'], true)) {
                $cur = Tenancy::current()->tenant()->currency;
                $from = CarbonImmutable::parse($m['today'])->subDays($s['days'] - 1)->toDateString();
                foreach ($s['all']->whereIn('id', $s['ids']) as $p) {
                    $d = $this->reports->daily($from, $m['today'], $p->id);
                    $sold = array_sum(array_column($d, 'sold'));
                    $cap = array_sum(array_column($d, 'rooms'));
                    $rev = Money::sum($d, 'revenue');
                    $rows[] = ['id' => $p->id, 'name' => $p->name, 'city' => $p->city, 'rooms' => end($d)['rooms'], 'arrivals' => ReservationRoom::where(['property_id' => $p->id, 'status' => 'booked', 'arrival' => $m['today']])->count(), 'in_house' => ReservationRoom::where(['property_id' => $p->id, 'status' => 'in_house'])->count(),
                        'occupancy' => $cap ? round($sold / $cap * 100, 1) : 0, 'revenue' => $money ? $rev : null, 'adr' => $money ? ($sold ? Money::round(Money::div($rev, $sold), $cur) : '0') : null];
                }
            }
            return $m + ['compare' => $rows];
        });
    }
}
