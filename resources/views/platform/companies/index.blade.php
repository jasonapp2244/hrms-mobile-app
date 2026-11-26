@extends('platform.layout')
@section('title', 'Companies')
@section('content')
<div class="d-flex align-items-center justify-content-between mb-3">
	<h3 class="mb-0">Companies</h3>
	<a href="{{ route('platform.companies.create') }}" class="btn btn-primary"><i class="ti ti-plus me-1"></i>Create company</a>
</div>

<div class="row g-3 mb-3">
	@foreach([
		['Paying companies', $revenue['paying']],
		['Yearly revenue (plans)', $revenue['arr']],
		['Collected this year', $revenue['collected']],
		['Renewing in 30 days', $revenue['renewing_30']],
		['Payment failed', $revenue['past_due']],
		['Free (complimentary)', $revenue['complimentary']],
		['New in 30 days', $revenue['new_30']],
	] as [$label, $value])
		<div class="col-6 col-md-4 col-xl-2">
			<div class="card h-100"><div class="card-body py-3">
				<div class="small text-muted">{{ $label }}</div>
				<div class="fs-24 fw-bold">{{ $value }}</div>
			</div></div>
		</div>
	@endforeach
</div>
<p class="small text-muted">Yearly revenue = employees × price per employee for every paying company{{ $revenue['legacy'] ? ' (plus ' . $revenue['legacy'] . ' on the earlier flat price, not counted)' : '' }}. Collected = payments received this year, minus refunds. Every payment is under <a href="{{ route('platform.payments.index') }}">Payments</a>.</p>

<div class="d-flex flex-wrap gap-2 mb-3">
	<a href="{{ route('platform.companies.index') }}" class="btn btn-sm {{ request('status') ? 'btn-outline-secondary' : 'btn-secondary' }}">All ({{ $counts->sum() }})</a>
	@foreach($statuses as $s)
		<a href="{{ route('platform.companies.index', ['status' => $s]) }}" class="btn btn-sm {{ request('status') === $s ? 'btn-secondary' : 'btn-outline-secondary' }}">{{ str_replace('_', ' ', ucfirst($s)) }} ({{ $counts[$s] ?? 0 }})</a>
	@endforeach
	<a href="{{ route('platform.companies.index', ['billing' => 'complimentary']) }}" class="btn btn-sm {{ request('billing') === 'complimentary' ? 'btn-secondary' : 'btn-outline-secondary' }}">Complimentary ({{ $complimentaryCount }})</a>
	<form class="ms-auto d-flex gap-2" method="GET">
		<input type="hidden" name="status" value="{{ request('status') }}">
		<input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Name or email" aria-label="Search companies">
		<button class="btn btn-sm btn-outline-primary">Search</button>
	</form>
</div>

<div class="card">
	<div class="table-responsive">
		<table class="table table-hover mb-0 align-middle">
			<thead><tr><th>#</th><th>Company</th><th>Status</th><th>Billing</th><th>Plan</th><th>Paid until</th><th>Employees used / paid</th><th>Last sign-in</th></tr></thead>
			<tbody>
			@forelse($companies as $c)
				<tr>
					<td>{{ $c->id }}</td>
					<td><a href="{{ route('platform.companies.show', $c) }}" class="fw-semibold">{{ $c->name }}</a><div class="small text-muted">{{ $c->email }}</div></td>
					<td>@include('platform.companies._status', ['status' => $c->status])</td>
					<td class="small">{{ $c->billing_mode }}</td>
					<td class="small">{{ $c->plan?->name ?? ($c->hasCustomDeal() ? 'Custom' : '—') }}</td>
					<td class="small">{{ $c->paid_until?->format('M j, Y') ?? ($c->billing_mode === 'complimentary' ? 'no end' : '—') }}</td>
					@php $over = $c->seatLimit() !== null && $c->active_employees_count > $c->seatLimit(); @endphp
					<td class="small {{ $over ? 'text-danger fw-semibold' : '' }}">{{ $c->active_employees_count }} / {{ $c->seatLimit() ?? 'no limit' }}@if($over) <i class="ti ti-alert-triangle" title="More active employees than paid for"></i>@endif</td>
					<td class="small">{{ isset($lastSeen[$c->id]) ? \Illuminate\Support\Carbon::parse($lastSeen[$c->id])->diffForHumans() : 'never' }}</td>
				</tr>
			@empty
				<tr><td colspan="8" class="text-center text-muted py-4">No companies match.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div>
</div>
<div class="mt-3">{{ $companies->links() }}</div>
@endsection
