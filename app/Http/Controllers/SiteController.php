<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Models\Guest;
use App\Models\PaymentIntent;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Services\AvailabilityService;
use App\Services\DomainException;
use App\Services\Payments\GatewayFactory;
use App\Services\PaymentService;
use App\Services\RateService;
use App\Services\ReservationService;
use App\Services\SubscriptionService;
use App\Services\TenantFiles;
use App\Support\Money;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** The public booking website, embeddable widget, booking page and provider callbacks. */
class SiteController extends Controller
{
    private function open(string $tenant, string $property): Property
    {
        $t = Tenant::with('subscription.plan')->where(['slug' => $tenant, 'is_blocked' => false])->firstOrFail();
        Tenancy::current()->set($t);
        $loc = session('site_locale', $t->locale);
        app()->setLocale(array_key_exists($loc, config('erp.locales')) ? $loc : 'en');
        $p = Property::where(['slug' => $property, 'is_active' => true, 'website_enabled' => true])->firstOrFail();
        abort_unless($t->subscription?->hasFeature('website') && $t->subscription->allowsWrites(), 404);
        return $p;
    }

    public function locale(Request $r, string $locale) { if (array_key_exists($locale, config('erp.locales'))) session(['site_locale' => $locale]); return back(); }

    public function show(Request $r, string $tenant, string $property)
    {
        $p = $this->open($tenant, $property);
        $t = Tenancy::current()->tenant();
        $cur = in_array($r->currency, $t->currencies(), true) ? $r->currency : $p->currency;
        $today = $p->today();
        $results = null;
        $error = null;
        $q = ['arrival' => $r->input('arrival', $today->addDay()->toDateString()), 'departure' => $r->input('departure', $today->addDays(2)->toDateString()), 'adults' => max(1, min(10, $r->integer('adults', 2))), 'children' => max(0, min(10, $r->integer('children'))), 'promo' => mb_substr((string) $r->promo, 0, 30), 'currency' => $cur];
        if ($r->filled('arrival')) {
            try {
                $a = CarbonImmutable::createFromFormat('!Y-m-d', $q['arrival']); $b = CarbonImmutable::createFromFormat('!Y-m-d', $q['departure']);
                if ($a < $today || $b <= $a || $a->diffInDays($b) > 60) throw new DomainException('Choose an arrival from today and a stay of 1 to 60 nights.');
                $results = $this->search($p, $q);
            } catch (DomainException $e) { $error = $e->getMessage(); } catch (\InvalidArgumentException) { $error = 'Choose valid dates.'; }
        }
        return view($r->is('widget/*') ? 'site.widget' : 'site.property', compact('p', 't', 'q', 'results', 'error') + ['types' => RoomType::where(['property_id' => $p->id, 'is_public' => true, 'is_active' => true])->get(), 'reviews' => Feedback::where(['property_id' => $p->id, 'kind' => 'feedback'])->selectRaw('count(rating) n, avg(rating) a')->first()]);
    }

    private function search(Property $p, array $q): array
    {
        $out = [];
        $plans = RatePlan::where(['property_id' => $p->id, 'is_active' => true, 'is_public' => true])->whereNull('company_id')->get();
        foreach (RoomType::where(['property_id' => $p->id, 'is_public' => true, 'is_active' => true])->get() as $type) {
            $free = app(AvailabilityService::class)->free($type, $q['arrival'], $q['departure']);
            $offers = [];
            if ($free > 0) foreach ($plans->isEmpty() ? [null] : $plans as $plan) {
                try { $x = app(RateService::class)->quote($type, $plan, $q['arrival'], $q['departure'], $q['adults'], $q['children'], $q['currency'], $q['promo'] ?: null); $offers[] = ['plan' => $plan, 'quote' => $x]; }
                catch (DomainException $e) { if (str_contains($e->getMessage(), 'promo')) throw $e; }
            }
            $out[] = ['type' => $type, 'free' => $free, 'offers' => $offers];
        }
        return $out;
    }

    public function book(Request $r, string $tenant, string $property)
    {
        $p = $this->open($tenant, $property);
        $d = $r->validate(['room_type_id' => 'required|integer', 'rate_plan_id' => 'nullable|integer', 'arrival' => 'required|date_format:Y-m-d', 'departure' => 'required|date_format:Y-m-d|after:arrival', 'adults' => 'required|integer|min:1|max:10', 'children' => 'required|integer|min:0|max:10', 'quantity' => 'required|integer|min:1|max:5', 'currency' => $this->currencyRule(), 'promo' => 'nullable|string|max:30', 'first_name' => 'required|string|max:80', 'last_name' => 'required|string|max:80', 'email' => 'required|email|max:190', 'phone' => ['required', 'regex:/^\+?[0-9 ()-]{8,20}$/'], 'special_requests' => 'nullable|string|max:1000', 'marketing' => 'nullable', 'terms' => 'accepted', 'idempotency_key' => 'required|string|max:60', 'website' => 'prohibited']);
        $type = RoomType::where(['property_id' => $p->id, 'is_public' => true, 'is_active' => true])->findOrFail($d['room_type_id']);
        $plan = ! empty($d['rate_plan_id']) ? RatePlan::where(['property_id' => $p->id, 'is_public' => true, 'is_active' => true])->whereNull('company_id')->findOrFail($d['rate_plan_id']) : null;
        // Always a new profile: matching on email here would let a stranger attach bookings to someone else's record.
        $guest = Guest::create(['first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'email' => strtolower($d['email']), 'phone' => $d['phone'], 'language' => app()->getLocale(), 'marketing_consent' => $r->boolean('marketing')]);
        $needsPay = $plan && ((float) $plan->deposit_percent > 0 || ! $plan->is_refundable);
        $res = app(ReservationService::class)->create(['property_id' => $p->id, 'guest' => $guest, 'arrival' => $d['arrival'], 'departure' => $d['departure'], 'rate_plan_id' => $plan?->id, 'currency' => $d['currency'], 'promo_code' => $d['promo'] ?? null, 'special_requests' => $d['special_requests'] ?? null,
            'status' => $needsPay ? 'hold' : 'confirmed', 'source' => 'website', 'idempotency_key' => 'web:'.$d['idempotency_key'], 'rooms' => array_fill(0, (int) $d['quantity'], ['room_type_id' => $type->id, 'adults' => $d['adults'], 'children' => $d['children']])]);
        if ($needsPay && ! $plan->is_refundable && (float) $plan->deposit_percent == 0) $res->update(['deposit_required' => $res->total]);
        return redirect()->route('site.booking', $res->public_token);
    }

    private function reservation(string $token): Reservation
    {
        $r = Tenancy::current()->unscoped(fn () => Reservation::where('public_token', $token)->first()) ?? abort(404);
        $t = Tenant::with('subscription.plan')->where('is_blocked', false)->findOrFail($r->tenant_id);
        Tenancy::current()->set($t);
        app()->setLocale(session('site_locale', $t->locale));
        return Reservation::with('guest', 'property', 'rooms.roomType', 'folio')->findOrFail($r->id);
    }

    public function booking(string $token)
    {
        $r = $this->reservation($token);
        $due = Money::sub($r->status === 'hold' ? $r->deposit_required : $r->total, $r->folio->paid());
        return view('site.booking', ['r' => $r, 'due' => Money::cmp($due, 0) > 0 ? $due : '0', 'providers' => app(GatewayFactory::class)->tenantProviders(), 'fee' => app(ReservationService::class)->cancellationFee($r), 'given' => Feedback::where('guest_id', $r->guest_id)->whereNotNull('rating')->exists()]);
    }

    public function pay(Request $rq, string $token, PaymentService $svc)
    {
        $r = $this->reservation($token);
        $d = $rq->validate(['provider' => 'required|string|max:30', 'payer' => 'nullable|string|max:30']);
        if (! in_array($r->status, ['hold', 'tentative', 'confirmed', 'checked_in'])) throw new DomainException('This booking can no longer be paid online.');
        $due = Money::sub($r->status === 'hold' ? $r->deposit_required : $r->total, $r->folio->paid());
        // Mobile money and most local providers settle in the accounting currency.
        $cur = in_array($d['provider'], ['mtn_momo', 'airtel_money']) ? Tenancy::current()->tenant()->currency : $r->currency;
        $amount = app(\App\Services\FxService::class)->convert($due, $r->currency, $cur);
        $i = $svc->startOnline($r->folio, $d['provider'], $amount, $cur, $d['payer'] ?? $r->guest->phone, route('pay.return', 'INTENT'));
        if ($i->status === 'failed') throw new DomainException($i->error ?? 'The payment could not be started.');
        return $i->checkout_url ? redirect()->away($i->checkout_url) : back()->with('ok', __('Approve the payment on your phone, then refresh this page.'));
    }

    public function cancel(Request $rq, string $token, ReservationService $svc)
    {
        $r = $this->reservation($token);
        if (! in_array($r->status, ['confirmed', 'hold'])) throw new DomainException('This booking cannot be cancelled online.');
        $svc->cancel($r, 'Cancelled by guest online');
        return back()->with('ok', __('Your booking is cancelled.'));
    }

    public function review(Request $rq, string $token)
    {
        $r = $this->reservation($token);
        abort_unless($r->status === 'checked_out', 404);
        $d = $rq->validate(['rating' => 'required|integer|between:1,5', 'comments' => 'nullable|string|max:2000']);
        Feedback::updateOrCreate(['guest_id' => $r->guest_id, 'stay_id' => $r->stays()->value('id')], $d + ['property_id' => $r->property_id]);
        return back()->with('ok', __('Thank you for your feedback.'));
    }

    /** Browser return: only a prompt to ask the provider's server. */
    public function payReturn(string $reference, PaymentService $svc)
    {
        $i = Tenancy::current()->unscoped(fn () => PaymentIntent::where('reference', $reference)->first()) ?? abort(404);
        Tenancy::current()->set(Tenant::findOrFail($i->tenant_id));
        $i = $svc->verifyIntent(PaymentIntent::findOrFail($i->id));
        return redirect()->route('site.booking', $i->reservation->public_token)->with($i->status === 'succeeded' ? 'ok' : 'error', $i->status === 'succeeded' ? __('Payment received. Thank you!') : ($i->status === 'pending' ? __('We are waiting for confirmation from the payment provider.') : __('The payment did not go through.')));
    }

    public function webhook(Request $r, string $tenant, string $provider, PaymentService $svc)
    {
        $t = Tenant::where('slug', $tenant)->firstOrFail();
        Tenancy::current()->set($t);
        try { $hook = app(GatewayFactory::class)->forTenant($provider)->webhook($r); } catch (DomainException) { abort(404); }
        if (! $hook || ! $hook[0]) return response()->json(['message' => 'rejected'], 401);
        [$ref, $event] = $hook;
        $i = PaymentIntent::where(['reference' => $ref, 'provider' => $provider])->first();
        if (! $i) return response()->json(['message' => 'unknown reference'], 202);
        $e = WebhookEvent::firstOrCreate(['provider' => $provider, 'event_id' => mb_substr($event, 0, 190)], ['payload' => $r->all()]);
        if ($e->status === 'done') return response()->json(['message' => 'already processed']);
        try { $svc->verifyIntent($i); $e->update(['status' => 'done']); }
        catch (\Throwable $x) { $e->update(['status' => 'failed', 'error' => mb_substr($x->getMessage(), 0, 500)]); report($x); return response()->json(['message' => 'retry'], 503); }
        return response()->json(['message' => 'ok']);
    }

    public function platformWebhook(Request $r, string $provider, SubscriptionService $svc)
    {
        try { $hook = app(GatewayFactory::class)->forPlatform($provider)->webhook($r); } catch (DomainException) { abort(404); }
        if (! $hook) return response()->json(['message' => 'rejected'], 401);
        if ($p = \App\Models\SubscriptionPayment::where(['reference' => $hook[0], 'provider' => $provider])->first()) $svc->verify($p);
        return response()->json(['message' => 'ok']);
    }

    public function photo(string $tenant, string $type)
    {
        $t = Tenant::where('slug', $tenant)->firstOrFail();
        Tenancy::current()->set($t);
        $x = RoomType::where('is_public', true)->findOrFail((int) $type);
        abort_unless($x->photo_path && Storage::exists($x->photo_path), 404);
        return Storage::response($x->photo_path, null, ['Cache-Control' => 'public, max-age=86400']);
    }

    public function logo(Request $r, string $tenant)
    {
        $t = Tenant::where('slug', $tenant)->firstOrFail();
        Tenancy::current()->set($t);
        $path = ($r->integer('property') ? Property::find($r->integer('property'))?->logo_path : null) ?? $t->logo_path;
        abort_unless($path && TenantFiles::owns($path) && Storage::exists($path), 404);
        return Storage::response($path, null, ['Cache-Control' => 'public, max-age=3600']);
    }

    // Development-only checkout page.
    public function sandbox(Request $r, string $reference)
    {
        abort_if(app()->isProduction(), 404);
        $s = Cache::get("sandbox:$reference") ?? abort(404);
        if ($r->isMethod('post')) {
            Cache::put("sandbox:$reference", ['status' => $r->input('result') === 'pay' ? 'succeeded' : 'failed'] + $s, now()->addDay());
            return redirect()->to($s['return_url']);
        }
        return view('site.sandbox', ['s' => $s]);
    }
}
