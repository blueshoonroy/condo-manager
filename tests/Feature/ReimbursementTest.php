<?php

namespace Tests\Feature;

use App\Models\Reimbursement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReimbursementTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public function test_resident_submits_a_pending_request_with_a_receipt(): void
    {
        $resident = User::factory()->create();
        $data = ['request_key' => (string) Str::uuid(), 'description' => 'Drain repair', 'amount' => '125.50', 'receipt' => UploadedFile::fake()->createWithContent('receipt.png', base64_decode(self::PNG))];

        $this->actingAs($resident)->post('/reimbursements', $data)->assertRedirect('/reimbursements')->assertSessionHasNoErrors();
        $this->post('/reimbursements', $data)->assertRedirect('/reimbursements');

        $reimbursement = Reimbursement::sole();
        $this->assertSame([12550, 'pending', $resident->id, $resident->household_id], [$reimbursement->amount_cents, $reimbursement->status(), $reimbursement->user_id, $reimbursement->household_id]);
        $this->get('/reimbursements')->assertOk()->assertSeeInOrder(['Drain repair', 'View receipt', '$125.50', 'Pending'])->assertDontSee('Mark as reimbursed');
        $receipt = $this->get('/reimbursements/'.$reimbursement->id.'/receipt')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(base64_decode(self::PNG), $receipt->getContent());
        $this->assertDatabaseHas('audit_events', ['action' => 'reimbursement.requested', 'user_id' => $resident->id]);
    }

    public function test_receipt_is_optional(): void
    {
        $this->actingAs(User::factory()->create())->post('/reimbursements', ['request_key' => (string) Str::uuid(), 'description' => 'Light bulbs', 'amount' => '20'])->assertSessionHasNoErrors();

        $reimbursement = Reimbursement::sole();
        $this->assertSame(2000, $reimbursement->amount_cents);
        $this->get('/reimbursements/'.$reimbursement->id.'/receipt')->assertNotFound();
    }

    public function test_invalid_amounts_and_non_image_receipts_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['', '0', '-5', '1.999', '1e3', '.50', 'ten'] as $amount) {
            $this->post('/reimbursements', ['request_key' => (string) Str::uuid(), 'description' => 'Test', 'amount' => $amount])->assertSessionHasErrors('amount');
        }
        // A real file, because fake uploads report their type from the file name instead of the contents.
        $path = tempnam(sys_get_temp_dir(), 'receipt');
        file_put_contents($path, '<html><script>alert(1)</script></html>');
        $this->post('/reimbursements', ['request_key' => (string) Str::uuid(), 'description' => 'Test', 'amount' => '5', 'receipt' => new UploadedFile($path, 'receipt.png', 'image/png', null, true)])->assertSessionHasErrors('receipt');
        unlink($path);
        $this->assertDatabaseCount('reimbursements', 0);
    }

    public function test_residents_cannot_see_other_households_or_mark_requests_reimbursed(): void
    {
        $this->get('/reimbursements')->assertRedirect('/login');
        $other = Reimbursement::factory()->create(['description' => 'Private expense', 'receipt_mime' => 'image/png', 'receipt_base64' => self::PNG]);

        $this->actingAs(User::factory()->create())->get('/reimbursements')->assertOk()->assertDontSee('Private expense');
        $this->get('/reimbursements/'.$other->id.'/receipt')->assertNotFound();
        $this->post('/admin/reimbursements/'.$other->id.'/reimburse', ['reimbursed_on' => now('America/Chicago')->toDateString()])->assertForbidden();
        $this->assertSame('pending', $other->fresh()->status());
    }

    public function test_administrator_marks_a_request_reimbursed_once_with_a_payment_date(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $reimbursement = Reimbursement::factory()->create();
        $url = '/admin/reimbursements/'.$reimbursement->id.'/reimburse';
        $paidOn = now('America/Chicago')->subDays(2);

        $this->actingAs($admin)->get('/reimbursements')->assertOk()->assertSee('Mark as reimbursed');
        $this->post($url)->assertSessionHasErrors('reimbursed_on');
        $this->post($url, ['reimbursed_on' => now('America/Chicago')->addDay()->toDateString()])->assertSessionHasErrors('reimbursed_on');
        $this->post($url, ['reimbursed_on' => $paidOn->toDateString()])->assertRedirect('/reimbursements')->assertSessionHasNoErrors();
        $this->post($url, ['reimbursed_on' => now('America/Chicago')->toDateString()])->assertSessionHasErrors('reimbursed_on');

        $reimbursement->refresh();
        $this->assertSame(['reimbursed', $paidOn->toDateString(), $admin->id], [$reimbursement->status(), $reimbursement->reimbursed_on->toDateString(), $reimbursement->reimbursed_by]);
        $this->actingAs($reimbursement->user)->get('/reimbursements')->assertSeeInOrder(['Reimbursed', 'Paid '.$paidOn->format('M j, Y')]);
        $this->assertDatabaseHas('audit_events', ['action' => 'reimbursement.reimbursed', 'user_id' => $admin->id]);
    }
}
