@extends('platform.layout')
@section('title', 'Plans')
@section('content')
<div class="d-flex align-items-center justify-content-between mb-3">
	<h3 class="mb-0">Plans</h3>
	<a href="{{ route('platform.plans.create') }}" class="btn btn-primary"><i class="ti ti-plus me-1"></i>Add plan</a>
</div>
<p class="small text-muted">Every plan is yearly and priced per employee. A company buys a number of employees up to the plan's limit, and can add more at any time with one payment for the rest of its year. A new price applies to new subscriptions and to any later plan change; companies already on a plan keep the price they bought at. One company's own price or limit is set on its page under <em>Custom deal</em>.</p>

<div class="card mb-4">
	<div class="table-responsive">
		<table class="table table-hover mb-0 align-middle">
			<thead><tr><th>Plan</th><th>Price per employee / year</th><th>Employee limit</th><th>Example: full plan / year</th><th>Paying companies</th><th>Status</th><th></th></tr></thead>
			<tbody>
			@forelse($plans as $p)
				<tr class="{{ $p->is_active ? '' : 'text-muted' }}">
					<td class="fw-semibold">{{ $p->name }}</td>
					<td>{{ $p->priceLabel() }}</td>
					<td>up to {{ $p->max_employees }}</td>
					<td>{{ \App\Models\Plan::money($p->price_cents * $p->max_employees, $p->currency) }}</td>
					<td>{{ $p->paying_count }}</td>
					<td>@if($p->is_active)<span class="badge bg-success">Offered</span>@else<span class="badge bg-secondary">Retired</span>@endif</td>
					<td class="text-end"><a href="{{ route('platform.plans.edit', $p) }}" class="btn btn-sm btn-outline-primary">Edit</a></td>
				</tr>
			@empty
				<tr><td colspan="7" class="text-center text-muted py-4">No plans yet. Companies cannot subscribe until there is one.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div>
</div>

<div class="card">
	<div class="card-body">
		<h6 class="text-muted text-uppercase small">Change history</h6>
		<table class="table table-sm mb-0 small">
			@forelse($history as $h)
				<tr><td class="text-nowrap">{{ $h->created_at->format('M j, Y H:i') }}</td><td>{{ $h->description }}</td><td class="text-muted">{{ $h->actor_label }}</td></tr>
			@empty
				<tr><td class="text-muted">No changes yet.</td></tr>
			@endforelse
		</table>
	</div>
</div>
@endsection
