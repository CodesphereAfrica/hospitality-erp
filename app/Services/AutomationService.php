<?php

namespace App\Services;

use App\Models\Automation;
use App\Models\MessageLog;
use App\Models\Reservation;
use App\Services\Messaging\MessageSender;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

class AutomationService
{
    /** event => [label, reservation statuses in which the message still makes sense when it is due] */
    public const EVENTS = [
        'reservation.confirmed' => ['Booking confirmed', ['confirmed', 'checked_in']],
        'reservation.pre_arrival' => ['Day before arrival', ['confirmed']],
        'reservation.cancelled' => ['Booking cancelled', ['cancelled']],
        'reservation.no_show' => ['Guest did not arrive', ['no_show']],
        'booking.abandoned' => ['Unpaid booking expired', ['expired']],
        'payment.received' => ['Payment received', null],
        'stay.checked_in' => ['Guest checked in', ['checked_in']],
        'stay.checkout_due' => ['Morning of departure', ['checked_in']],
        'stay.checked_out' => ['Guest checked out', ['checked_out', 'checked_in']],
        'service.updated' => ['Service request updated', ['checked_in']],
    ];

    public function fire(string $event, Reservation $r, ?string $key = null, array $vars = []): void
    {
        if (! app(SubscriptionService::class)->has('automation')) return;
        foreach (Automation::with('messageTemplate')->where(['event' => $event, 'is_active' => true])->get() as $a) {
            if ($a->source_condition && $a->source_condition !== $r->source) continue;
            $g = $r->guest;
            $to = $a->channel === 'email' ? $g->email : $g->phone;
            if (! $to || $g->messaging_opt_out || ($a->is_marketing && ! $g->marketing_consent)) continue;
            $v = $this->vars($r) + array_combine(array_map(fn ($k) => "{{$k}}", array_keys($vars)), array_values($vars));
            MessageLog::firstOrCreate(['dedupe_key' => "{$a->id}:$event:".($key ?? "res:{$r->id}")], ['guest_id' => $g->id, 'reservation_id' => $r->id, 'automation_id' => $a->id, 'channel' => $a->channel, 'recipient' => $to,
                'subject' => strtr($a->messageTemplate->subject ?? '', $v), 'body' => strtr($a->messageTemplate->body, $v), 'send_at' => now()->addMinutes($a->delay_minutes)]);
        }
    }

    public function vars(Reservation $r): array
    {
        $t = Tenancy::current()->tenant();
        return ['{guest_name}' => $r->guest->first_name, '{reference}' => $r->reference, '{property}' => $r->property->name, '{company}' => $t->display_name, '{arrival}' => $r->arrival->format('d M Y'), '{departure}' => $r->departure->format('d M Y'), '{check_in_time}' => substr($r->property->check_in_time, 0, 5), '{check_out_time}' => substr($r->property->check_out_time, 0, 5),
            '{total}' => Money::format($r->total, $r->currency), '{balance}' => $r->folio ? Money::format($r->folio->balance(), $r->currency) : '', '{booking_link}' => route('site.booking', $r->public_token), '{pin}' => '', '{room}' => '', '{amount}' => ''];
    }

    /** Runs every minute. Re-checks that the message is still true, wanted and at a polite hour. */
    public function sendDue(): int
    {
        $t = Tenancy::current()->tenant();
        $n = 0;
        foreach (MessageLog::where('status', 'queued')->where('send_at', '<=', now())->orderBy('id')->limit(200)->pluck('id') as $id) {
            $m = DB::transaction(function () use ($id) {
                $m = MessageLog::lockForUpdate()->find($id);
                if ($m->status !== 'queued') return null;
                $m->update(['status' => 'sending', 'attempts' => $m->attempts + 1]);
                return $m;
            });
            if (! $m) continue;
            if ($why = $this->unwanted($m)) { $m->update(['status' => 'skipped', 'error' => $why]); continue; }
            if ($m->automation?->is_marketing || $m->channel !== 'email') {
                $hour = (int) now($m->reservation?->property->timezone ?? $t->timezone)->format('G');
                [$from, $to] = [(int) $t->setting('quiet_from', 21), (int) $t->setting('quiet_to', 7)];
                if (! in_array($m->automation?->event, ['stay.checked_in', 'payment.received', 'service.updated', null], true) && ($from > $to ? ($hour >= $from || $hour < $to) : ($hour >= $from && $hour < $to))) {
                    $m->update(['status' => 'queued', 'attempts' => $m->attempts - 1, 'send_at' => now()->addMinutes(30)]);
                    continue;
                }
            }
            try {
                app(SubscriptionService::class)->assertLimit('messages_month');
                $m->update(['provider_ref' => app(MessageSender::class)->send($m), 'status' => 'sent', 'sent_at' => now(), 'error' => null]);
                $n++;
            } catch (\Throwable $e) {
                $again = $m->attempts < 4 && ! $e instanceof DomainException;
                $m->update(['status' => $again ? 'queued' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'send_at' => now()->addMinutes(5 ** $m->attempts)]);
            }
        }
        return $n;
    }

    private function unwanted(MessageLog $m): ?string
    {
        if ($m->guest?->messaging_opt_out) return 'Guest opted out';
        if ($m->automation?->is_marketing && ! $m->guest?->marketing_consent) return 'No marketing consent';
        $ok = self::EVENTS[$m->automation?->event][1] ?? null;
        if ($ok && $m->reservation && ! in_array($m->reservation->status, $ok, true)) return "Booking is now {$m->reservation->status}";
        return null;
    }
}
