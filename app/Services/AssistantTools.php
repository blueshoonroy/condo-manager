<?php

namespace App\Services;

use App\Models\Household;
use App\Models\Invoice;
use App\Models\Reimbursement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Read-only lookups the portal assistant can call.
 *
 * Every tool is limited to what the signed-in user can already see in the portal: administrators see the whole
 * association, other residents see only their own household's invoices, payments and reimbursements.
 */
class AssistantTools
{
    private const MAX_ROWS = 200;

    /** @var array<int, int>|null */
    private ?array $unitNumbers = null;

    public function __construct(private User $user) {}

    /**
     * Tool definitions in the Messages API format.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $unit = ['type' => 'integer', 'description' => 'Unit number, e.g. 3.'];
        $household = ['type' => 'string', 'description' => 'Part of a household or owner name.'];
        $date = fn (string $description): array => ['type' => 'string', 'description' => $description.' (YYYY-MM-DD).'];
        $limit = ['type' => 'integer', 'description' => 'Most rows to return (default 50, max '.self::MAX_ROWS.').'];

        return [...$this->financeDefinitions($unit, $household, $date, $limit), ...$this->documentDefinitions()];
    }

    /**
     * @param  array<string, string>  $unit
     * @param  array<string, string>  $household
     * @param  \Closure(string): array<string, string>  $date
     * @param  array<string, string>  $limit
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    private function financeDefinitions(array $unit, array $household, \Closure $date, array $limit): array
    {
        return [
            ['name' => 'get_unit_balances', 'description' => 'What every unit owes right now: open invoice count, outstanding and overdue balance, and any part owed by former owners of the unit. The quickest way to answer "who owes money".',
                'input_schema' => ['type' => 'object', 'properties' => (object) []]],
            ['name' => 'search_invoices', 'description' => 'List invoices with their remaining balance and status (paid, outstanding, overdue, void), newest first.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'unit' => $unit, 'household' => $household,
                    'status' => ['type' => 'string', 'enum' => ['unpaid', 'paid', 'outstanding', 'overdue', 'void'], 'description' => '"unpaid" means any invoice with a balance left (outstanding or overdue).'],
                    'issued_from' => $date('Earliest issue date'), 'issued_to' => $date('Latest issue date'), 'limit' => $limit,
                ]]],
            ['name' => 'get_invoice', 'description' => 'One invoice in full: line items, totals and the payments applied to it.',
                'input_schema' => ['type' => 'object', 'properties' => ['number' => ['type' => 'string', 'description' => 'Invoice number.']], 'required' => ['number']]],
            ['name' => 'search_payments', 'description' => 'Recorded payments from households, newest first, with the invoices each one paid.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'unit' => $unit, 'household' => $household, 'from' => $date('Earliest payment date'), 'to' => $date('Latest payment date'),
                    'include_reversed' => ['type' => 'boolean', 'description' => 'Include payments that were reversed. Default false.'], 'limit' => $limit,
                ]]],
            ['name' => 'get_directory', 'description' => 'Units, the households living in them, residents with contact details, move-in dates and the current monthly dues for each unit.',
                'input_schema' => ['type' => 'object', 'properties' => ['include_former' => ['type' => 'boolean', 'description' => 'Also list former households. Default false.']]]],
            ['name' => 'get_bank_summary', 'description' => 'The association bank balance, when it was last updated, and money in and out so far this month.',
                'input_schema' => ['type' => 'object', 'properties' => (object) []]],
            ['name' => 'search_bank_transactions', 'description' => 'Association bank account transactions, newest first. Positive amounts are money in, negative are money out.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'description' => ['type' => 'string', 'description' => 'Text the bank description contains, e.g. "ComEd".'],
                    'from' => $date('Earliest posted date'), 'to' => $date('Latest posted date'),
                    'direction' => ['type' => 'string', 'enum' => ['in', 'out']], 'limit' => $limit,
                ]]],
            ['name' => 'get_budget_year', 'description' => 'The association budget for one calendar year from bank activity: income and expenses by category and month, the expense plan, and what each unit was billed and still owes for that year.',
                'input_schema' => ['type' => 'object', 'properties' => ['year' => ['type' => 'integer', 'description' => 'Calendar year, e.g. 2026.']], 'required' => ['year']]],
            ['name' => 'search_reimbursements', 'description' => 'Reimbursement requests residents submitted for building expenses they paid themselves.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'status' => ['type' => 'string', 'enum' => ['pending', 'reimbursed']], 'unit' => $unit, 'limit' => $limit,
                ]]],
            ['name' => 'get_building_services', 'description' => 'Vendors and services the building uses (plumber, cleaning, utilities and so on) with their contact details and notes.',
                'input_schema' => ['type' => 'object', 'properties' => (object) []]],
        ];
    }

    /**
     * The Google Drive tools, offered only once the association folder is connected.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    private function documentDefinitions(): array
    {
        if (! $this->documents()->isConfigured()) {
            return [];
        }

        return [
            ['name' => 'search_documents', 'description' => 'Find files in the association\'s shared Google Drive folder: bylaws, declarations, rules, meeting minutes, insurance, contracts, invoices, financial reports, photos and so on. Matches file and folder names and the text inside the files. Leave the query out to list every file.',
                'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'A few words to look for, e.g. "pet policy" or "2025 minutes".']]]],
            ['name' => 'read_document', 'description' => 'Read one file from the association folder, by the id search_documents returned. Works for Google Docs, Sheets (first tab), Slides, Word, Excel and PowerPoint files, PDFs, photos and text files. When a file has a markdown copy (the same name ending in .md), read the .md copy: it is the cleanest text.',
                'input_schema' => ['type' => 'object', 'properties' => ['file_id' => ['type' => 'string']], 'required' => ['file_id']]],
        ];
    }

    /**
     * Run a tool and shape its result as tool_result content: JSON text, or a PDF document block with a short note.
     *
     * @param  array<string, mixed>  $input
     * @return string|list<array<string, mixed>>
     */
    public function resultContent(string $name, array $input): string|array
    {
        $result = $this->run($name, $input);
        if (isset($result['pdf_base64'])) {
            return [
                ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $result['pdf_base64']], 'title' => $result['name']],
                ['type' => 'text', 'text' => 'This is the PDF "'.$result['path'].'", last modified '.$result['modified'].'. Link: '.$result['link']],
            ];
        }
        if (isset($result['image_base64'])) {
            return [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $result['image_media_type'], 'data' => $result['image_base64']]],
                ['type' => 'text', 'text' => 'This is the image "'.$result['path'].'", last modified '.$result['modified'].'. Link: '.$result['link']],
            ];
        }

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Run one tool and return its result.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(string $name, array $input): array
    {
        return match ($name) {
            'get_unit_balances' => $this->unitBalances(),
            'search_invoices' => $this->searchInvoices($input),
            'get_invoice' => $this->invoice((string) ($input['number'] ?? '')),
            'search_payments' => $this->searchPayments($input),
            'get_directory' => $this->directory((bool) ($input['include_former'] ?? false)),
            'get_bank_summary' => $this->bankSummary(),
            'search_bank_transactions' => $this->searchBankTransactions($input),
            'get_budget_year' => $this->budgetYear((int) ($input['year'] ?? now('America/Chicago')->year)),
            'search_reimbursements' => $this->searchReimbursements($input),
            'get_building_services' => $this->buildingServices(),
            'search_documents' => $this->searchDocuments((string) ($input['query'] ?? '')),
            'read_document' => $this->readDocument((string) ($input['file_id'] ?? '')),
            default => ['error' => 'Unknown tool '.$name],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function unitBalances(): array
    {
        $today = $this->today();
        $invoices = Invoice::visibleTo($this->user)->with('household')->whereNull('void_reason')->get()
            ->map(fn (Invoice $invoice) => ['invoice' => $invoice, 'balance' => $invoice->balanceCents()])->filter(fn (array $row) => $row['balance'] > 0);
        $households = Household::where('active', true)->orderBy('client_name')->get()->groupBy('unit_id');
        $units = DB::table('units')->orderBy('number')
            ->when(! $this->user->is_admin, fn ($query) => $query->where('id', $this->user->household?->unit_id ?? 0))->get();

        $rows = $units->map(function (object $unit) use ($invoices, $households, $today): array {
            $open = $invoices->filter(fn (array $row) => $row['invoice']->unit_id === $unit->id);

            return [
                'unit' => $unit->number,
                'current_households' => $households->get($unit->id, collect())->pluck('client_name')->join(', '),
                'open_invoices' => $open->count(),
                'outstanding' => Money::format($open->sum('balance')),
                'overdue' => Money::format($open->filter(fn (array $row) => $row['invoice']->due_on->toDateString() < $today)->sum('balance')),
                'owed_by_former_owners' => Money::format($open->filter(fn (array $row) => ! $row['invoice']->household->active)->sum('balance')),
            ];
        });

        return ['today' => $today, 'units' => $rows->values()->all(), 'association_total_outstanding' => Money::format($invoices->sum('balance'))];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function searchInvoices(array $input): array
    {
        $status = $input['status'] ?? null;
        $invoices = $this->scopeToHousehold(Invoice::visibleTo($this->user)->with('household'), $input)
            ->when(isset($input['issued_from']), fn ($query) => $query->where('issued_on', '>=', $input['issued_from']))
            ->when(isset($input['issued_to']), fn ($query) => $query->where('issued_on', '<=', $input['issued_to']))
            ->orderByDesc('issued_on')->orderByDesc('id')->get()
            ->filter(fn (Invoice $invoice) => match ($status) {
                null => true,
                'unpaid' => $invoice->balanceCents() > 0,
                default => $invoice->status() === $status,
            });

        $limit = $this->limit($input);

        return [
            'matching_invoices' => $invoices->count(),
            'total_remaining_balance' => Money::format($invoices->sum(fn (Invoice $invoice) => $invoice->balanceCents())),
            'invoices' => $invoices->take($limit)->map(fn (Invoice $invoice) => $this->invoiceSummary($invoice))->values()->all(),
            'truncated' => $invoices->count() > $limit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(string $number): array
    {
        $invoice = Invoice::visibleTo($this->user)->with('household')->where('number', $number)->first();
        if (! $invoice) {
            return ['error' => 'No invoice numbered '.$number.' that you can see.'];
        }
        $payments = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('invoice_id', $invoice->id)->whereNull('payments.reversed_at')
            ->orderBy('payments.paid_on')->get(['payments.paid_on', 'payments.payment_method', 'payment_allocations.amount_cents']);

        return $this->invoiceSummary($invoice) + [
            'items' => collect($invoice->items)->map(fn (array $item) => ['name' => $item['name'] ?? '', 'description' => $item['description'] ?? '', 'amount' => Money::format((int) ($item['amount_cents'] ?? 0))])->all(),
            'paid_before_portal' => Money::format((int) $invoice->historical_paid_cents),
            'payments' => $payments->map(fn (object $payment) => ['paid_on' => $payment->paid_on, 'method' => $payment->payment_method, 'amount' => Money::format((int) $payment->amount_cents)])->all(),
            'void_reason' => $invoice->void_reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function searchPayments(array $input): array
    {
        $households = $this->scopeToHousehold(Household::query()->when(! $this->user->is_admin, fn ($query) => $query->whereKey($this->user->household_id ?? 0)), $input, 'id');
        $payments = DB::table('payments')->join('households', 'households.id', '=', 'payments.household_id')->join('units', 'units.id', '=', 'households.unit_id')
            ->whereIn('payments.household_id', $households->select('id'))
            ->when(! ($input['include_reversed'] ?? false), fn ($query) => $query->whereNull('payments.reversed_at'))
            ->when(isset($input['from']), fn ($query) => $query->where('payments.paid_on', '>=', $input['from']))
            ->when(isset($input['to']), fn ($query) => $query->where('payments.paid_on', '<=', $input['to']))
            ->orderByDesc('payments.paid_on')->orderByDesc('payments.id')
            ->get(['payments.id', 'payments.paid_on', 'payments.amount_cents', 'payments.payment_method', 'payments.note', 'payments.reversed_at', 'households.client_name', 'units.number as unit']);
        $limit = $this->limit($input);
        $shown = $payments->take($limit);
        $allocations = DB::table('payment_allocations')->join('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
            ->whereIn('payment_id', $shown->pluck('id'))->get(['payment_id', 'invoices.number', 'payment_allocations.amount_cents'])->groupBy('payment_id');

        return [
            'matching_payments' => $payments->count(),
            'total' => Money::format((int) $payments->whereNull('reversed_at')->sum('amount_cents')),
            'payments' => $shown->map(fn (object $payment) => [
                'paid_on' => $payment->paid_on, 'unit' => $payment->unit, 'household' => $payment->client_name,
                'amount' => Money::format((int) $payment->amount_cents), 'method' => $payment->payment_method, 'note' => $payment->note,
                'reversed' => $payment->reversed_at !== null,
                'applied_to' => $allocations->get($payment->id, collect())->map(fn (object $allocation) => $allocation->number.' ('.Money::format((int) $allocation->amount_cents).')')->all(),
            ])->values()->all(),
            'truncated' => $payments->count() > $limit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function directory(bool $includeFormer): array
    {
        $today = $this->today();
        $dues = DB::table('dues_rates')->where('effective_on', '<=', $today)->orderBy('effective_on')->get()->keyBy('unit_id');
        $households = Household::with(['residents' => fn ($query) => $query->where('active', true)])
            ->when(! $includeFormer, fn ($query) => $query->where('active', true))->get()->groupBy('unit_id');

        return ['units' => DB::table('units')->orderBy('number')->get()->map(fn (object $unit) => [
            'unit' => $unit->number,
            'current_monthly_dues' => $dues->has($unit->id) ? Money::format((int) $dues[$unit->id]->amount_cents) : null,
            'households' => $households->get($unit->id, collect())->map(fn (Household $household) => [
                'name' => $household->client_name, 'current' => $household->active, 'move_in' => $household->move_in?->toDateString(),
                'residents' => $household->residents->map(fn (User $resident) => ['name' => $resident->name, 'email' => $resident->email, 'phone' => $resident->phone])->all(),
            ])->values()->all(),
        ])->all()];
    }

    /**
     * @return array<string, mixed>
     */
    private function bankSummary(): array
    {
        $snapshot = app(FinanceService::class)->snapshot();

        return [
            'balance' => $snapshot['balance'] === null ? null : Money::format((int) $snapshot['balance']),
            'balance_note' => $snapshot['balance_caption'],
            'feed_note' => $snapshot['bank_notice'],
            'activity_through' => $snapshot['as_of'],
            'money_in_this_month' => Money::format($snapshot['income']),
            'money_out_this_month' => Money::format($snapshot['expenses']),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function searchBankTransactions(array $input): array
    {
        $query = DB::table('bank_transactions')->whereNull('removed_at')
            ->when(isset($input['description']), fn ($query) => $query->where('description', 'like', '%'.addcslashes((string) $input['description'], '%_\\').'%'))
            ->when(isset($input['from']), fn ($query) => $query->where('posted_on', '>=', $input['from']))
            ->when(isset($input['to']), fn ($query) => $query->where('posted_on', '<=', $input['to']))
            ->when(($input['direction'] ?? null) === 'in', fn ($query) => $query->where('amount_cents', '>', 0))
            ->when(($input['direction'] ?? null) === 'out', fn ($query) => $query->where('amount_cents', '<', 0));
        $limit = $this->limit($input);
        $count = (clone $query)->count();

        return [
            'matching_transactions' => $count,
            'total_in' => Money::format((int) (clone $query)->where('amount_cents', '>', 0)->sum('amount_cents')),
            'total_out' => Money::format((int) -(clone $query)->where('amount_cents', '<', 0)->sum('amount_cents')),
            'transactions' => $query->orderByDesc('posted_on')->orderByDesc('id')->limit($limit)->get(['posted_on', 'description', 'amount_cents'])
                ->map(fn (object $row) => ['posted_on' => $row->posted_on, 'description' => $row->description, 'amount' => Money::format((int) $row->amount_cents)])->all(),
            'truncated' => $count > $limit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function budgetYear(int $year): array
    {
        $report = app(LiveBudgetReport::class)->build($year);
        $unitNumbers = $this->unitNumbers();
        $months = fn (array $values): array => collect($values)->mapWithKeys(fn (int $cents, int $month) => [date('M', mktime(0, 0, 0, $month, 1)) => Money::format($cents)])->all();

        return [
            'year' => $year,
            'transactions_from' => $report['first_date'], 'transactions_to' => $report['last_date'],
            'income' => Money::format($report['income']), 'expenses' => Money::format($report['expenses']), 'net' => Money::format($report['net']),
            'planned_expenses' => $report['has_plan'] ? Money::format($report['planned_expenses']) : null,
            'transactions_needing_category' => $report['needs_review'],
            'categories' => collect($report['rows'])->filter(fn (array $row) => $row['total'] !== 0 || $row['target'] !== null)->map(fn (array $row) => [
                'category' => $row['label'], 'type' => $row['type'], 'total' => Money::format($row['total']),
                'plan' => $row['target'] === null ? null : Money::format($row['target']), 'by_month' => $months($row['months']),
            ])->values()->all(),
            'billed_to_units' => Money::format($report['billed']),
            'units' => $this->user->is_admin ? collect($report['units'])->map(fn (array $unit, int $id) => [
                'unit' => $unitNumbers[$id] ?? $id, 'billed' => Money::format($unit['billed']), 'still_owed' => Money::format($unit['outstanding']),
            ])->values()->all() : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function searchReimbursements(array $input): array
    {
        $reimbursements = Reimbursement::visibleTo($this->user)->with(['household', 'user'])
            ->when(($input['status'] ?? null) === 'pending', fn ($query) => $query->whereNull('reimbursed_on'))
            ->when(($input['status'] ?? null) === 'reimbursed', fn ($query) => $query->whereNotNull('reimbursed_on'))
            ->when(isset($input['unit']), fn ($query) => $query->whereHas('household', fn ($households) => $households->whereIn('unit_id', DB::table('units')->where('number', (int) $input['unit'])->select('id'))))
            ->latest()->get();
        $limit = $this->limit($input);
        $unitNumbers = $this->unitNumbers();

        return [
            'matching_requests' => $reimbursements->count(),
            'pending_total' => Money::format((int) $reimbursements->whereNull('reimbursed_on')->sum('amount_cents')),
            'requests' => $reimbursements->take($limit)->map(fn (Reimbursement $reimbursement) => [
                'submitted_on' => $reimbursement->created_at->timezone('America/Chicago')->toDateString(),
                'unit' => $unitNumbers[$reimbursement->household->unit_id] ?? null, 'requested_by' => $reimbursement->user->name,
                'description' => $reimbursement->description, 'amount' => Money::format($reimbursement->amount_cents),
                'status' => $reimbursement->status(), 'reimbursed_on' => $reimbursement->reimbursed_on?->toDateString(),
            ])->values()->all(),
            'truncated' => $reimbursements->count() > $limit,
        ];
    }

    /**
     * Service details without the account numbers, usernames and passwords the services page keeps behind a click.
     *
     * @return array<string, mixed>
     */
    private function buildingServices(): array
    {
        return ['services' => DB::table('building_services')->orderBy('category')->orderBy('name')->get()->map(function (object $service): array {
            $details = json_decode(Crypt::decryptString($service->details), true, flags: JSON_THROW_ON_ERROR);

            return ['name' => $service->name, 'category' => $service->category] + array_intersect_key($details, array_flip(['contact', 'phone', 'email', 'website', 'notes']));
        })->all()];
    }

    /**
     * @return array<string, mixed>
     */
    private function searchDocuments(string $query): array
    {
        $files = $this->documents()->files();
        $query = trim($query);
        if ($query !== '') {
            $words = preg_split('/\s+/', mb_strtolower($query));
            $byName = array_keys(array_filter($files, fn (array $file) => collect($words)->every(fn (string $word) => str_contains(mb_strtolower($file['path']), $word))));
            $ids = array_values(array_unique([...$byName, ...$this->documents()->searchContents($query)]));
            $files = array_values(array_intersect_key($files, array_flip($ids)));
        }
        $files = array_values($files);

        return [
            'matching_files' => count($files),
            'files' => array_map(fn (array $file) => ['id' => $file['id'], 'path' => $file['path'], 'type' => $file['mime_type'], 'modified' => $file['modified'], 'link' => $this->documents()->link($file['id'])], array_slice($files, 0, self::MAX_ROWS)),
            'truncated' => count($files) > self::MAX_ROWS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readDocument(string $id): array
    {
        $file = $this->documents()->files()[$id] ?? null;
        if (! $file) {
            return ['error' => 'No file with that id in the association folder. Use search_documents to find it.'];
        }
        $contents = $this->documents()->read($id);
        $about = ['name' => $file['name'], 'path' => $file['path'], 'modified' => $file['modified'], 'link' => $this->documents()->link($id)];

        return match ($contents['type']) {
            'pdf' => $about + ['pdf_base64' => $contents['base64']],
            'image' => $about + ['image_base64' => $contents['base64'], 'image_media_type' => $contents['media_type']],
            'text' => $about + ['text' => $contents['text']] + ($contents['truncated'] ? ['note' => 'Only the first '.number_format(GoogleDriveDocuments::MAX_TEXT_CHARACTERS).' characters are shown. Tell the user the rest is in the linked file.'] : []),
            default => $about + ['error' => $contents['reason']],
        };
    }

    private function documents(): GoogleDriveDocuments
    {
        return app(GoogleDriveDocuments::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceSummary(Invoice $invoice): array
    {
        return [
            'number' => $invoice->number, 'unit' => $this->unitNumbers()[$invoice->unit_id] ?? null,
            'household' => $invoice->household->client_name.($invoice->household->active ? '' : ' (former owner)'),
            'issued_on' => $invoice->issued_on->toDateString(), 'due_on' => $invoice->due_on->toDateString(),
            'description' => collect($invoice->items)->pluck('name')->filter()->join(', '),
            'total' => Money::format($invoice->total_cents), 'balance' => Money::format($invoice->balanceCents()), 'status' => $invoice->status(),
        ];
    }

    /**
     * Narrow a query to the unit number and household name the model asked about.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  array<string, mixed>  $input
     * @return TQuery
     */
    private function scopeToHousehold(Builder $query, array $input, string $householdKey = 'household_id'): Builder
    {
        return $query
            ->when(isset($input['unit']), fn ($query) => $query->whereIn('unit_id', DB::table('units')->where('number', (int) $input['unit'])->select('id')))
            ->when(isset($input['household']), fn ($query) => $query->whereIn($householdKey, Household::where('client_name', 'like', '%'.addcslashes((string) $input['household'], '%_\\').'%')->select('id')));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function limit(array $input): int
    {
        return max(1, min(self::MAX_ROWS, (int) ($input['limit'] ?? 50)));
    }

    /**
     * @return array<int, int> Unit number keyed by unit id.
     */
    private function unitNumbers(): array
    {
        return $this->unitNumbers ??= DB::table('units')->pluck('number', 'id')->all();
    }

    private function today(): string
    {
        return now('America/Chicago')->toDateString();
    }
}
