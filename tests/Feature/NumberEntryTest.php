<?php

namespace Tests\Feature;

use App\Models as M;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\Resources;
use App\Support\Tenancy;
use Tests\TestCase;

class NumberEntryTest extends TestCase
{
    public function test_empty_boxes_mean_zero_or_one_and_never_guess_where_it_would_do_harm(): void
    {
        $this->assertSame('0', Numbers::blank('required|numeric|min:0'));
        $this->assertSame('1', Numbers::blank('required|integer|min:1|max:30'));
        $this->assertSame('1', Numbers::blank('required|numeric|min:0.01|max:100'));
        $this->assertSame('1', Numbers::blank('required|numeric|gt:0'));
        $this->assertSame('30', Numbers::blank('required|blank:30|integer|min:5'));
        $this->assertSame('1', Numbers::blank('required|integer|not_in:0|between:-100,100'));
        $this->assertSame('0', Numbers::blank(['required', 'money', 'numeric', 'gt:0'])); // money is never guessed as 1; the rule then refuses 0
        $this->assertNull(Numbers::blank('nullable|integer|min:1'));                       // empty = no limit
        $this->assertNull(Numbers::blank('required|typed|numeric|gt:0'));
        foreach (Resources::all() as $key => $d) foreach ($d['fields'] as $f => [$l, $type, $rule]) {
            if (in_array($type, ['number', 'money'], true)) $this->assertTrue(str_contains($rule, 'numeric') || str_contains($rule, 'integer'), "$key.$f");
        }
    }

    public function test_money_with_separators_and_empty_boxes_are_saved_correctly(): void
    {
        $this->hotel();
        $p = M\Property::first();
        $form = ['property_id' => $p->id, 'name' => 'Suite', 'code' => 'STE', 'category' => 'suite', 'base_rate' => '1,250,000', 'extra_bed_rate' => '', 'max_adults' => '', 'max_children' => '', 'max_occupancy' => '', 'extra_beds' => ''];
        $this->post('/app/list/room-types', $form)->assertSessionHasNoErrors()->assertSessionHas('ok');
        $t = M\RoomType::where('code', 'STE')->first();
        $this->assertSame(0, Money::cmp($t->base_rate, 1250000));
        $this->assertSame([0.0, 1, 0, 1, 0], [(float) $t->extra_bed_rate, $t->max_adults, $t->max_children, $t->max_occupancy, $t->extra_beds]);
        $this->post('/app/list/room-types', ['code' => 'ST2', 'base_rate' => ''] + $form)->assertSessionHasErrors('base_rate');
        $this->post('/app/list/room-types', ['code' => 'ST2', 'base_rate' => '1,25,0'] + $form)->assertSessionHasErrors('base_rate');
        $this->post('/app/list/promo-codes', ['code' => 'WELCOME', 'percent' => '', 'max_uses' => ''])->assertSessionHasNoErrors();
        $c = M\PromoCode::where('code', 'WELCOME')->first();
        $this->assertSame(1.0, (float) $c->percent);
        $this->assertNull($c->max_uses); // still "no limit"
        $this->get('/app/list/room-types')->assertSee('1,250,000');
        $this->get(route("app.resource.edit", ["room-types", $t->id]))->assertSee('value="1,250,000"', false);
    }

    public function test_harmful_blanks_are_refused(): void
    {
        $this->hotel();
        $this->post('/app/list/exchange-rates', ['from_currency' => 'USD', 'to_currency' => 'RWF', 'rate' => '', 'effective_on' => '2026-01-01', 'source' => 'bank'])->assertSessionHasErrors('rate');
        $this->post('/app/shift', ['amount' => ''])->assertSessionHasNoErrors(); // opening with an empty drawer is normal
        $this->post('/app/shift', ['amount' => ''])->assertSessionHasErrors('amount'); // closing needs a real count
        $bank = M\BankAccount::first();
        $acc = M\Account::where('type', 'expense')->first();
        $e = ['account_id' => $acc->id, 'bank_account_id' => $bank->id, 'spent_on' => now()->toDateString(), 'description' => 'Fuel', 'amount' => '', 'tax' => ''];
        $this->post('/app/expenses', $e)->assertSessionHasErrors('amount');
        $this->post('/app/expenses', ['amount' => '45,500'] + $e)->assertSessionHasNoErrors();
        $this->assertSame(45500.0, (float) M\Expense::first()->amount);
    }

    public function test_separators_follow_the_company_setting(): void
    {
        $this->hotel();
        $t = Tenancy::current()->tenant();
        $t->update(['settings' => ['thousands_sep' => '.'] + $t->settings]);
        $this->assertSame('USD 1.250,50', Money::format('1250.5', 'USD'));
        $this->assertSame('1.250,50', Numbers::show('1250.5000'));
        $this->assertSame('1.500', Numbers::clean('1.500')); // never silently multiplied by a thousand
    }
}
