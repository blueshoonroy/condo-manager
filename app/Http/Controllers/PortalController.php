<?php

namespace App\Http\Controllers;

use App\Models\Household;
use App\Models\Invoice;
use App\Services\FinanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PortalController extends Controller
{
    public function dashboard(Request $request, FinanceService $finance): View
    {
        $invoices = Invoice::visibleTo($request->user())->with('household')->orderByDesc('issued_on')->get();
        $balances = $invoices->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => $invoice->balanceCents()]);
        $unitId = $request->user()->household->unit_id;
        $dues = DB::table('dues_rates')->where('unit_id', $unitId)->where('effective_on', '<=', now('America/Chicago')->toDateString())->orderByDesc('effective_on')->value('amount_cents');

        return view('dashboard', [
            'invoices' => $invoices->take(5), 'outstanding' => $balances->sum(), 'dues' => $dues, 'finance' => $finance->snapshot(),
            'unitBalances' => $request->user()->is_admin ? $this->unitBalances($invoices, $balances) : collect(),
            'transactions' => DB::table('bank_transactions')->whereNull('removed_at')->orderByDesc('posted_on')->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    /**
     * What every unit in the building still owes on its invoices.
     *
     * A unit's figure includes unpaid invoices billed to its former owners, so the rows add up to the
     * association total. That part is reported separately so it is not read as the current household's debt.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @param  Collection<int, int>  $balances  Remaining balance in cents, keyed by invoice id.
     * @return Collection<int, object{number: int, households: string, open_invoices: int, outstanding_cents: int, overdue_cents: int, former_owner_cents: int}>
     */
    private function unitBalances(Collection $invoices, Collection $balances): Collection
    {
        $today = now('America/Chicago')->toDateString();
        $households = Household::where('active', true)->orderBy('client_name')->get()->groupBy('unit_id');
        $balanceOf = fn (Invoice $invoice): int => $balances[$invoice->id];

        return DB::table('units')->orderBy('number')->get()->map(function (object $unit) use ($invoices, $households, $balanceOf, $today): object {
            $open = $invoices->where('unit_id', $unit->id)->filter(fn (Invoice $invoice) => $balanceOf($invoice) > 0);

            return (object) [
                'number' => $unit->number,
                'households' => $households->get($unit->id, collect())->pluck('client_name')->join(', '),
                'open_invoices' => $open->count(),
                'outstanding_cents' => $open->sum($balanceOf),
                'overdue_cents' => $open->filter(fn (Invoice $invoice) => $invoice->due_on->toDateString() < $today)->sum($balanceOf),
                'former_owner_cents' => $open->filter(fn (Invoice $invoice) => ! $invoice->household->active)->sum($balanceOf),
            ];
        });
    }

    public function invoices(Request $request): View
    {
        $request->validate(['status' => 'nullable|in:paid,outstanding,overdue,void', 'q' => 'nullable|string|max:80', 'unit' => 'nullable|integer|exists:units,number']);
        $units = $request->user()->is_admin ? DB::table('units')->orderBy('number')->pluck('number', 'id') : collect();
        $invoices = Invoice::visibleTo($request->user())->with('household')
            ->when($request->filled('q'), fn ($q) => $q->where('number', 'like', '%'.$request->string('q').'%'))
            ->when($request->filled('unit') && $units->isNotEmpty(), fn ($q) => $q->where('unit_id', $units->search($request->integer('unit'))))
            ->orderByDesc('issued_on')->get();
        if ($request->filled('status')) {
            $invoices = $invoices->filter(fn ($i) => $request->status === 'outstanding' ? $i->balanceCents() > 0 : $i->status() === $request->status);
        }

        return view('invoices', compact('invoices', 'units'));
    }

    public function invoice(Request $request, int $invoice): View
    {
        $invoice = Invoice::visibleTo($request->user())->with('household')->findOrFail($invoice);
        $payments = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')->where('invoice_id', $invoice->id)->whereNull('reversed_at')->select('payments.paid_on', 'payments.payment_method', 'payment_allocations.amount_cents')->get();
        $deposits = collect();
        if ($request->user()->is_admin && ! $invoice->void_reason && $invoice->balanceCents() > 0) {
            // Deposits for exactly the remaining balance. Ones already tied to a payment are listed (but not selectable) with the invoices they paid.
            $deposits = DB::table('bank_transactions')->whereNull('removed_at')->where('review_required', false)->where('amount_cents', $invoice->balanceCents())
                ->orderByDesc('posted_on')->orderByDesc('id')->get();
            $linkedPayments = DB::table('payments')->whereIn('bank_transaction_id', $deposits->pluck('id'))
                ->leftJoin('payment_allocations', 'payment_allocations.payment_id', '=', 'payments.id')
                ->leftJoin('invoices', 'invoices.id', '=', 'payment_allocations.invoice_id')
                ->select('payments.bank_transaction_id', 'invoices.number')->get()->groupBy('bank_transaction_id');
            $deposits->each(function (object $deposit) use ($linkedPayments): void {
                $deposit->is_linked = $linkedPayments->has($deposit->id);
                $deposit->linked_invoice_numbers = $linkedPayments->get($deposit->id, collect())->pluck('number')->filter()->unique()->values()->all();
            });
        }

        return view('invoice', compact('invoice', 'payments', 'deposits'));
    }

    public function finances(Request $request, FinanceService $finance): View
    {
        $request->validate(['q' => 'nullable|string|max:100', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'type' => 'nullable|in:credit,debit']);
        $transactions = DB::table('bank_transactions')
            ->when($request->filled('q'), fn ($q) => $q->where('description', 'like', '%'.$request->string('q').'%'))
            ->when($request->filled('from'), fn ($q) => $q->where('posted_on', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('posted_on', '<=', $request->to))
            ->when($request->type === 'credit', fn ($q) => $q->where('amount_cents', '>', 0))
            ->when($request->type === 'debit', fn ($q) => $q->where('amount_cents', '<', 0))
            ->orderByDesc('posted_on')->orderByDesc('id')->paginate(30)->withQueryString();

        return view('finances', ['transactions' => $transactions, 'finance' => $finance->snapshot()]);
    }

    public function directory(): View
    {
        return view('directory', ['households' => Household::where('active', true)->with(['residents' => fn ($q) => $q->where('active', true)])->orderBy('unit_id')->get()]);
    }
}
