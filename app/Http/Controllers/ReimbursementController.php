<?php

namespace App\Http\Controllers;

use App\Models\Reimbursement;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReimbursementController extends Controller
{
    public function index(Request $request): View
    {
        // Receipt images live in the database, so leave their contents out of the list query.
        $reimbursements = Reimbursement::visibleTo($request->user())->with(['household', 'user'])
            ->select(['id', 'household_id', 'user_id', 'description', 'amount_cents', 'receipt_mime', 'reimbursed_on', 'created_at'])
            ->orderByRaw('case when reimbursed_on is null then 0 else 1 end')->orderByDesc('created_at')->orderByDesc('id')->get();

        return view('reimbursements', compact('reimbursements'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'request_key' => 'required|uuid',
            'description' => 'required|string|max:255',
            'amount' => ['bail', 'required', 'string', 'regex:/^\d{1,6}(\.\d{1,2})?$/D', 'numeric', 'min:0.01'],
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:10240',
        ], ['amount.regex' => 'Enter the amount as dollars and cents, such as 125.50.', 'amount.min' => 'Enter an amount greater than zero.']);
        $receipt = $request->file('receipt');

        DB::transaction(function () use ($data, $receipt, $request): void {
            $reimbursement = Reimbursement::firstOrCreate(['request_key' => $data['request_key']], [
                'household_id' => $request->user()->household_id, 'user_id' => $request->user()->id,
                'description' => $data['description'], 'amount_cents' => Money::cents($data['amount']),
                'receipt_mime' => $receipt?->getMimeType(), 'receipt_base64' => $receipt ? base64_encode($receipt->getContent()) : null,
            ]);
            if ($reimbursement->wasRecentlyCreated) {
                Audit::record('reimbursement.requested', 'reimbursement:'.$reimbursement->id, ['amount_cents' => $reimbursement->amount_cents]);
            }
        });

        return redirect()->route('reimbursements')->with('status', 'Reimbursement request submitted. It is pending until the association pays you back.');
    }

    public function receipt(Request $request, int $reimbursement): Response
    {
        $record = Reimbursement::visibleTo($request->user())->whereNotNull('receipt_base64')->findOrFail($reimbursement);

        return response(base64_decode($record->receipt_base64), 200, [
            'Content-Type' => $record->receipt_mime, 'Content-Disposition' => 'inline; filename="receipt-'.$record->id.'"',
        ]);
    }

    public function markReimbursed(Request $request, int $reimbursement): RedirectResponse
    {
        $data = $request->validate(['reimbursed_on' => 'required|date_format:Y-m-d|before_or_equal:'.now('America/Chicago')->toDateString()]);

        DB::transaction(function () use ($data, $reimbursement, $request): void {
            $record = Reimbursement::select(['id', 'amount_cents', 'reimbursed_on'])->lockForUpdate()->findOrFail($reimbursement);
            if ($record->reimbursed_on) {
                throw ValidationException::withMessages(['reimbursed_on' => 'This request was already marked reimbursed on '.$record->reimbursed_on->format('M j, Y').'.']);
            }
            $record->update(['reimbursed_on' => $data['reimbursed_on'], 'reimbursed_by' => $request->user()->id]);
            Audit::record('reimbursement.reimbursed', 'reimbursement:'.$record->id, ['amount_cents' => $record->amount_cents, 'reimbursed_on' => $data['reimbursed_on']]);
        });

        return redirect()->route('reimbursements')->with('status', 'Marked as reimbursed.');
    }
}
