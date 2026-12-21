<?php

namespace Tests\Feature;

use App\Mail\LoginCode;
use App\Models\Household;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_view_private_pages(): void
    {
        foreach (['/', '/invoices', '/finances', '/directory', '/documents', '/admin'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_residents_can_view_household_invoices_but_not_other_households(): void
    {
        $resident = User::factory()->create();
        $own = Invoice::factory()->create(['household_id' => $resident->household_id]);
        $other = Invoice::factory()->create();
        $this->actingAs($resident)->get('/invoices')->assertOk()->assertSee($own->number)->assertDontSee($other->number);
        $this->get('/invoices/'.$other->id)->assertNotFound();
        $this->get('/invoices/'.$own->id)->assertOk();
        $this->get('/admin')->assertForbidden();
        $this->post('/admin/balance', [])->assertForbidden();
    }

    public function test_administrator_can_filter_invoices_by_unit(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $household = Household::factory()->create();
        $former = Household::factory()->create(['unit_id' => $household->unit_id, 'active' => false]);
        $paid = Invoice::factory()->create(['household_id' => $household->id, 'total_cents' => 43000, 'historical_paid_cents' => 43000]);
        $formerOwner = Invoice::factory()->create(['household_id' => $former->id, 'total_cents' => 43000]);
        $other = Invoice::factory()->create();
        $number = DB::table('units')->where('id', $household->unit_id)->value('number');

        $response = $this->actingAs($admin)->get('/invoices?unit='.$number)->assertOk()->assertSee('<option value="'.$number.'" selected>', false);
        $this->assertEqualsCanonicalizing([$paid->id, $formerOwner->id], $response->viewData('invoices')->pluck('id')->all());
        $this->assertSame([$paid->id], $this->get('/invoices?status=paid&unit='.$number)->viewData('invoices')->pluck('id')->all());
        $this->assertCount(3, $this->get('/invoices?unit=')->viewData('invoices'));
        $this->get('/invoices?unit=9999')->assertSessionHasErrors('unit');

        $resident = User::factory()->create(['household_id' => $other->household_id]);
        $this->actingAs($resident)->get('/invoices?unit='.$number)->assertOk()->assertDontSee('All units')
            ->assertDontSee($paid->number)->assertDontSee($formerOwner->number);
    }

    public function test_former_owner_invoices_are_not_visible_to_current_unit_residents(): void
    {
        $resident = User::factory()->create();
        $former = Household::factory()->create(['unit_id' => $resident->household->unit_id, 'active' => false]);
        $invoice = Invoice::factory()->create(['household_id' => $former->id]);
        $this->actingAs($resident)->get('/invoices/'.$invoice->id)->assertNotFound();
    }

    public function test_administrator_can_view_all_portal_screens(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $invoice = Invoice::factory()->create();
        foreach (['/', '/invoices', '/invoices/'.$invoice->id, '/finances', '/directory', '/documents', '/admin', '/admin/payments/new/'.$admin->household_id] as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
        }
    }

    public function test_overview_shows_administrators_what_each_unit_owes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $owing = Household::factory()->create(['client_name' => 'Owing Household']);
        Invoice::factory()->create(['household_id' => $owing->id, 'total_cents' => 43000, 'historical_paid_cents' => 13000]);
        Invoice::factory()->create(['household_id' => $owing->id, 'total_cents' => 25000, 'due_on' => now()->subDays(10)->toDateString()]);
        Invoice::factory()->create(['household_id' => $owing->id, 'total_cents' => 99900, 'void_reason' => 'Issued in error']);
        $former = Household::factory()->create(['unit_id' => $owing->unit_id, 'client_name' => 'Former Owner', 'active' => false]);
        Invoice::factory()->create(['household_id' => $former->id, 'total_cents' => 10000]);
        $unitNumber = fn (Household $household): int => (int) DB::table('units')->where('id', $household->unit_id)->value('number');

        $response = $this->actingAs($admin)->get('/')->assertOk()
            ->assertSeeInOrder(['Outstanding by unit', 'Owing Household', 'Includes $100.00 billed to a former owner', '$250.00', '$650.00']);
        $units = $response->viewData('unitBalances')->keyBy('number');
        $this->assertCount(2, $units);
        $this->assertSame(
            ['households' => 'Owing Household', 'open_invoices' => 3, 'outstanding_cents' => 65000, 'overdue_cents' => 25000, 'former_owner_cents' => 10000],
            collect((array) $units[$unitNumber($owing)])->except('number')->all(),
        );
        $this->assertSame(0, $units[$unitNumber($admin->household)]->outstanding_cents);
        $this->assertSame($response->viewData('outstanding'), $units->sum('outstanding_cents'));

        $resident = User::factory()->create(['household_id' => $owing->id]);
        $this->actingAs($resident)->get('/')->assertOk()->assertDontSee('Outstanding by unit')->assertDontSee('Former Owner');
        $this->assertCount(0, $this->get('/')->viewData('unitBalances'));
    }

    public function test_email_code_is_single_use_and_unknown_email_gets_same_response(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email])->assertRedirect('/login/verify');
        $code = Mail::sent(LoginCode::class)->first()->code;
        $challenge = session('login_challenge');
        $this->post('/login/verify', ['code' => $code])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');
        $this->withSession(['login_challenge' => $challenge])->post('/login/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login', ['email' => 'unknown@example.test'])->assertRedirect('/login/verify');
        Mail::assertSentCount(1);
    }

    public function test_expired_codes_and_disabled_residents_cannot_sign_in(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email]);
        $code = Mail::sent(LoginCode::class)->first()->code;
        $this->travel(11)->minutes();
        $this->post('/login/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $user->update(['active' => false]);
        $this->actingAs($user)->get('/')->assertRedirect('/login');
    }

    public function test_five_wrong_attempts_exhaust_a_code(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email]);
        $code = Mail::sent(LoginCode::class)->first()->code;
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        }
        $this->post('/login/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }
}
