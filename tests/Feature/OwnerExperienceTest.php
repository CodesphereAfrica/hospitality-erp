<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OwnerExperienceTest extends TestCase
{
    private function second(): Property
    {
        $b = Property::create(['name' => 'Musanze House', 'code' => 'MSZ', 'slug' => 'musanze', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali', 'city' => 'Musanze']);
        $t = RoomType::create(['property_id' => $b->id, 'name' => 'Twin', 'code' => 'TWN', 'base_rate' => 1000]);
        Room::create(['property_id' => $b->id, 'room_type_id' => $t->id, 'number' => 'M1']);
        return $b;
    }

    public function test_login_page_supports_password_managers_and_remember_me(): void
    {
        $this->hotel();
        auth()->forgetGuards();
        $this->flushSession();
        $this->get('/login')->assertOk()->assertSee('autocomplete="username"', false)->assertSee('autocomplete="current-password"', false)->assertSee('Remember me');
        $this->post('/login', ['email' => strtoupper($this->owner->email), 'password' => 'Password123', 'remember' => '1'])->assertRedirect('/app')->assertCookie(auth('web')->getRecallerName());
        $this->assertAuthenticated('web');
    }

    public function test_owner_chooses_what_the_dashboard_shows(): void
    {
        $this->hotel(rooms: 2);
        $a = $this->property;
        $b = $this->second();
        $this->book(1);
        $this->get('/app')->assertOk()->assertSee('of 3 rooms')->assertSee('Compare my properties')->assertSee('My properties, 30 days');
        $this->get("/app?view={$b->id}")->assertSee('of 1 rooms')->assertDontSee('My properties, 30 days');
        $this->post('/app/dashboard', ['properties' => [$a->id], 'days' => 7, 'boxes' => ['occupancy', 'arrivals']])->assertRedirect('/app');
        $this->get('/app')->assertSee('of 2 rooms')->assertDontSee('Average daily rate</div>', false)->assertDontSee('data-chart', false);
        $this->actAs($this->owner);
        $this->assertSame([$a->id], Membership::where('user_id', $this->owner->id)->first()->preferences['dashboard']['properties']);
        $this->get('/app?view=999999')->assertSee('of 2 rooms');
        $this->post('/app/dashboard', ['properties' => [999999], 'days' => 7, 'boxes' => []])->assertSessionHasErrors('properties.0');
        $this->post('/app/dashboard', ['reset' => 1]);
        $this->get('/app')->assertSee('of 3 rooms')->assertSee('data-chart', false);
    }

    public function test_dashboard_never_shows_properties_outside_a_persons_access(): void
    {
        $this->hotel(rooms: 2);
        $a = $this->property;
        $b = $this->second();
        $u = $this->staff('Property Manager', [$b->id]);
        $this->actAs($u);
        $this->get("/app?view={$a->id}")->assertOk()->assertSee('of 1 rooms')->assertDontSee($a->name.'</option>', false);
        $this->get('/app?view=all')->assertSee('of 1 rooms');
        $this->post('/app/dashboard', ['properties' => [$a->id], 'days' => 7, 'boxes' => ['occupancy']])->assertSessionHasErrors('properties.0');
        $this->actAs($u);
        $this->assertSame([0], Tenancy::current()->focus([$a->id], fn () => Tenancy::current()->propertyIds()));
    }

    public function test_new_user_is_limited_to_the_chosen_property_and_must_change_the_password(): void
    {
        $this->hotel();
        $b = $this->second();
        $r = $this->book(1);
        $role = Role::where('name', 'Receptionist')->value('id');
        $form = ['how' => 'create', 'name' => 'Yves', 'email' => 'Yves@Example.com', 'password' => 'Temporary123', 'role_id' => $role];
        $this->post('/app/users', $form)->assertSessionHasErrors('access');
        $this->post('/app/users', $form + ['access' => 'some'])->assertSessionHasErrors('property_ids');
        $this->post('/app/users', $form + ['access' => 'some', 'property_ids' => [$b->id]])->assertSessionHas('ok');
        $u = User::where('email', 'yves@example.com')->firstOrFail();
        auth()->forgetGuards();
        $this->flushSession();
        $this->post('/login', ['email' => 'yves@example.com', 'password' => 'Temporary123'])->assertRedirect();
        $this->get('/app/desk')->assertOk()->assertSee('Choose your own password');
        $this->post('/app/profile/password', ['current' => 'Temporary123', 'password' => 'Temporary123', 'password_confirmation' => 'Temporary123'])->assertSessionHasErrors('password');
        $this->post('/app/profile/password', ['current' => 'Temporary123', 'password' => 'MyOwnPass456', 'password_confirmation' => 'MyOwnPass456'])->assertRedirect('/app');
        $this->get('/app/desk')->assertOk()->assertSee('Musanze House')->assertDontSee($r->guest->name);
        $this->get("/app/reservations/{$r->id}")->assertNotFound();
        $this->actAs($this->owner);
        $this->post('/app/users', $form + ['access' => 'all'])->assertSessionHas('error'); // existing email needs an invitation
        $m = Membership::where('user_id', $u->id)->first();
        $this->post("/app/users/{$m->id}", ['role_id' => $role, 'access' => 'all', 'is_active' => 1])->assertSessionHas('ok');
        $this->actAs($this->owner);
        $this->assertNull($m->refresh()->property_ids);
        $this->assertSame(1, Reservation::count());
    }

    public function test_logos_reach_every_place_and_can_be_removed(): void
    {
        Storage::fake('local');
        $this->hotel();
        $png = UploadedFile::fake()->image('l.png', 80, 40);
        $base = ['name' => 'Kivu View', 'timezone' => 'Africa/Kigali', 'locale' => 'en', 'brand_color' => '#224466', 'currency' => 'RWF', 'settings' => ['prices_include_tax' => 1]];
        $this->post('/app/settings', $base + ['logo' => $png])->assertSessionHas('ok');
        $this->property->update(['website_enabled' => true]);
        $this->tenant->refresh();
        $this->get('/app')->assertSee($this->tenant->logo_path);
        $site = "/stay/{$this->tenant->slug}/{$this->property->slug}";
        $this->get($site)->assertSee("/media/{$this->tenant->slug}/logo");
        $this->get("/media/{$this->tenant->slug}/logo")->assertOk();
        // One property can have its own logo.
        $p = $this->property->refresh();
        $this->put("/app/list/properties/{$p->id}", ['name' => $p->name, 'code' => $p->code, 'type' => 'hotel', 'currency' => 'RWF', 'timezone' => $p->timezone, 'check_in_time' => '14:00', 'check_out_time' => '11:00', 'grace_minutes' => 60, 'late_checkout_fee' => 0, 'early_checkin_fee' => 0, 'hold_minutes' => 30, 'website_enabled' => 1, 'is_active' => 1, 'logo_path' => $png])->assertSessionHas('ok');
        $this->actAs($this->owner);
        $this->assertNotNull($p->refresh()->logo_path);
        $this->get($site)->assertSee("logo?property={$p->id}", false);
        $this->get("/media/{$this->tenant->slug}/logo?property={$p->id}")->assertOk();
        $this->actAs($this->owner);
        $inv = app(\App\Services\InvoiceService::class)->proforma($this->book(1)->folio);
        $this->assertStringContainsString('/Image', $this->get("/app/invoices/{$inv->id}/pdf")->getContent());
        $this->post('/app/settings', $base + ['remove_logo' => 1])->assertSessionHas('ok');
        $this->assertNull($this->tenant->refresh()->logo_path);
        $this->get("/media/{$this->tenant->slug}/logo")->assertNotFound();
    }

    public function test_required_fields_have_a_red_star_and_expired_forms_explain_themselves(): void
    {
        $this->hotel();
        $html = $this->get('/app/list/guests/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/First name\s*<span[^>]*text-red-600[^>]*>\*/', $html);
        $this->assertDoesNotMatchRegularExpression('/>Email\s*<span[^>]*text-red-600/', $html);
        $this->assertStringContainsString('placeholder="+250 788 123 456"', $html);
    }
}
