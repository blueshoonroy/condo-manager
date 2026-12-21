@extends('layouts.app')
@section('title', 'Reimbursements')
@section('content')
<div class="page-heading"><div><span class="eyebrow">YOU PAID, WE OWE YOU</span><h1>Reimbursements</h1><p class="muted">Covered a building expense yourself? Ask for your money back here.</p></div></div>
<section class="card"><h2>Request a reimbursement</h2>
<form method="post" action="{{ route('reimbursements.store') }}" enctype="multipart/form-data">
@csrf
<input type="hidden" name="request_key" value="{{ Str::uuid() }}">
<div class="form-row"><label>What did you pay for?<input name="description" value="{{ old('description') }}" placeholder="Plumber for the basement drain" required maxlength="255"></label><label>Amount<input name="amount" type="number" inputmode="decimal" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" placeholder="0.00" required></label></div>
<label>Receipt image (optional)<input type="file" name="receipt" accept="image/jpeg,image/png,image/webp"></label>
<p class="small muted">JPG, PNG, or WebP, up to 10 MB.</p>
<button class="button">Submit request</button>
</form></section>
<section class="card"><h2>{{ auth()->user()->is_admin ? 'All requests' : 'Your requests' }}</h2>
<div class="table-wrap"><table><thead><tr><th>Expense</th><th>Requested by</th><th>Receipt</th><th class="numeric">Amount</th><th>Status</th></tr></thead><tbody>
@forelse($reimbursements as $reimbursement)<tr>
<td class="strong">{{ $reimbursement->description }}<small>Submitted {{ $reimbursement->created_at->timezone('America/Chicago')->format('M j, Y') }}</small></td>
<td>{{ $reimbursement->user->name }}<small>Unit {{ $reimbursement->household->unit_id }}</small></td>
<td>@if($reimbursement->receipt_mime)<a href="{{ route('reimbursements.receipt', $reimbursement) }}" target="_blank" rel="noopener">View receipt</a>@else<span class="muted">None</span>@endif</td>
<td class="numeric strong">{{ \App\Support\Money::format($reimbursement->amount_cents) }}</td>
<td><span class="badge {{ $reimbursement->reimbursed_on ? 'paid' : 'outstanding' }}">{{ ucfirst($reimbursement->status()) }}</span>@if($reimbursement->reimbursed_on)<small>Paid {{ $reimbursement->reimbursed_on->format('M j, Y') }}</small>@elseif(auth()->user()->is_admin)
<details><summary class="small">Mark as reimbursed</summary><form method="post" action="{{ route('admin.reimbursements.reimburse', $reimbursement) }}">@csrf<label>Payment date<input type="date" name="reimbursed_on" value="{{ now('America/Chicago')->toDateString() }}" max="{{ now('America/Chicago')->toDateString() }}" required></label><button class="button">Mark reimbursed</button></form></details>@endif</td>
</tr>@empty<tr><td colspan="5" class="empty">No reimbursement requests yet.</td></tr>@endforelse
</tbody></table></div></section>
@endsection
