<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AssistantTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_reports_when_no_api_key_is_configured(): void
    {
        config(['services.anthropic.key' => null]);
        Http::fake();
        $this->actingAs(User::factory()->create());

        $this->getJson('/assistant')->assertOk()->assertJson(['configured' => false, 'messages' => []]);
        $this->postJson('/assistant', ['question' => 'Who owes money?'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_assistant_uses_the_key_saved_in_ai_settings(): void
    {
        config(['services.anthropic.key' => null]);
        DB::table('ai_settings')->insert(['provider' => 'anthropic', 'api_key' => Crypt::encryptString('saved-key'), 'selected' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Hello.']], 'stop_reason' => 'end_turn'])]);

        $this->actingAs(User::factory()->create())->postJson('/assistant', ['question' => 'Hi'])->assertOk()->assertJson(['answer' => 'Hello.']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', 'saved-key'));
    }

    public function test_assistant_runs_tools_and_remembers_the_conversation(): void
    {
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.assistant_model' => 'claude-sonnet-5-6']);
        $admin = User::factory()->create(['is_admin' => true]);
        $owing = Household::factory()->create(['client_name' => 'Rivera Household']);
        Invoice::factory()->create(['household_id' => $owing->id, 'number' => 'INV-77', 'total_cents' => 43000, 'due_on' => now()->subDays(5)->toDateString(), 'issued_on' => now()->subDays(35)->toDateString()]);
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'];
        Http::fakeSequence('api.anthropic.com/*')
            ->push(['content' => [$thinking, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_unit_balances', 'input' => []]], 'stop_reason' => 'tool_use'])
            ->push(['content' => [['type' => 'text', 'text' => 'Rivera Household owes $430.00, all overdue.']], 'stop_reason' => 'end_turn'])
            ->push(['content' => [['type' => 'text', 'text' => 'Unit 1.']], 'stop_reason' => 'end_turn']);

        $this->actingAs($admin)->postJson('/assistant', ['question' => 'Who owes money?'])
            ->assertOk()->assertJson(['answer' => 'Rivera Household owes $430.00, all overdue.']);

        $requests = Http::recorded()->map(fn (array $pair) => $pair[0]->data());
        $this->assertCount(2, $requests);
        $this->assertSame('claude-sonnet-5-6', $requests[0]['model']);
        $this->assertSame('default', $requests[0]['fallbacks']);
        $this->assertContains('search_invoices', array_column($requests[0]['tools'], 'name'));
        $this->assertSame($thinking, $requests[1]['messages'][1]['content'][0], 'The assistant turn is sent back unchanged.');
        $toolResult = $requests[1]['messages'][2]['content'][0];
        $this->assertSame(['tool_result', 'toolu_1'], [$toolResult['type'], $toolResult['tool_use_id']]);
        $this->assertStringContainsString('"overdue":"$430.00"', $toolResult['content']);

        $this->getJson('/assistant')->assertJson(['configured' => true, 'messages' => [
            ['role' => 'user', 'text' => 'Who owes money?'], ['role' => 'assistant', 'text' => 'Rivera Household owes $430.00, all overdue.'],
        ]]);

        $this->postJson('/assistant', ['question' => 'Which unit is that?'])->assertOk();
        Http::assertSent(fn (Request $request) => count($request['messages']) === 3 && $request['messages'][1] === ['role' => 'assistant', 'content' => 'Rivera Household owes $430.00, all overdue.']);

        $this->deleteJson('/assistant')->assertOk();
        $this->getJson('/assistant')->assertJson(['messages' => []]);
    }

    public function test_provider_errors_are_reported_without_saving_the_turn(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

        $this->actingAs(User::factory()->create())->postJson('/assistant', ['question' => 'Who owes money?'])->assertStatus(502);
        $this->getJson('/assistant')->assertJson(['messages' => []]);
    }

    public function test_residents_only_see_their_own_household_records(): void
    {
        $resident = User::factory()->create(['is_admin' => false]);
        Invoice::factory()->create(['household_id' => $resident->household_id, 'number' => 'MINE-1']);
        Invoice::factory()->create(['number' => 'THEIRS-1']);
        $tools = new AssistantTools($resident);

        $this->assertSame(['MINE-1'], array_column($tools->run('search_invoices', [])['invoices'], 'number'));
        $this->assertArrayHasKey('error', $tools->run('get_invoice', ['number' => 'THEIRS-1']));
        $this->assertCount(1, $tools->run('get_unit_balances', [])['units']);

        $admin = new AssistantTools(User::factory()->create(['is_admin' => true]));
        $this->assertEqualsCanonicalizing(['MINE-1', 'THEIRS-1'], array_column($admin->run('search_invoices', [])['invoices'], 'number'));
        $this->assertSame('THEIRS-1', $admin->run('get_invoice', ['number' => 'THEIRS-1'])['number']);
    }

    public function test_invoice_search_filters_by_unit_and_unpaid_status(): void
    {
        $tools = new AssistantTools(User::factory()->create(['is_admin' => true]));
        $household = Household::factory()->create();
        $unit = DB::table('units')->where('id', $household->unit_id)->value('number');
        Invoice::factory()->create(['household_id' => $household->id, 'number' => 'OPEN-1']);
        Invoice::factory()->create(['household_id' => $household->id, 'number' => 'PAID-1', 'historical_paid_cents' => 43000]);
        Invoice::factory()->create(['number' => 'OTHER-1']);

        $result = $tools->run('search_invoices', ['unit' => $unit, 'status' => 'unpaid']);

        $this->assertSame(['OPEN-1'], array_column($result['invoices'], 'number'));
        $this->assertSame('$430.00', $result['total_remaining_balance']);
    }

    public function test_building_services_leave_out_credentials(): void
    {
        DB::table('building_services')->insert(['name' => 'Acme Plumbing', 'category' => 'Plumbing', 'created_at' => now(), 'updated_at' => now(),
            'details' => Crypt::encryptString(json_encode(['contact' => 'Sam', 'phone' => '555-0100', 'email' => '', 'website' => '', 'account' => 'ACCT-9', 'username' => 'bldg', 'password' => 'hunter2', 'notes' => 'Call first']))]);

        $service = (new AssistantTools(User::factory()->create()))->run('get_building_services', [])['services'][0];

        $this->assertSame(['Acme Plumbing', 'Sam', 'Call first'], [$service['name'], $service['contact'], $service['notes']]);
        $this->assertSame([], array_intersect_key($service, array_flip(['password', 'username', 'account'])));
    }
}
