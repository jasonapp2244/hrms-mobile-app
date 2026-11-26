@extends('platform.layout')
@section('title', 'Payments')
@section('content')
<h3 class="mb-3">Payments</h3>

<div class="row g-3 mb-3">
	@foreach([
		['Collected this month', $tiles['month']],
		['Collected this year', $tiles['year']],
		['Failed (last 30 days)', $tiles['failed']],
		['Refunded this year', $tiles['refunded']],
	] as [$label, $value])
		<div class="col-6 col-lg-3">
			<div class="card h-100"><div class="card-body py-3">
				<div class="small text-muted">{{ $label }}</div>
				<div class="fs-24 fw-bold">{{ $value }}</div>
			</div></div>
		</div>
	@endforeach
</div>

<ul class="nav nav-tabs mb-3">
	<li class="nav-item"><a class="nav-link @if($tab === 'payments') active @endif" href="{{ route('platform.payments.index') }}">All payments</a></li>
	<li class="nav-item"><a class="nav-link @if($tab === 'overdue') active @endif" href="{{ route('platform.payments.index', ['tab' => 'overdue']) }}">Overdue <span class="badge {{ $counts['overdue'] ? 'bg-danger' : 'bg-secondary' }}">{{ $counts['overdue'] }}</span></a></li>
	<li class="nav-item"><a class="nav-link @if($tab === 'renewals') active @endif" href="{{ route('platform.payments.index', ['tab' => 'renewals']) }}">Upcoming renewals <span class="badge bg-secondary">{{ $counts['renewals'] }}</span></a></li>
	<li class="nav-item"><a class="nav-link @if($tab === 'unpaid') active @endif" href="{{ route('platform.payments.index', ['tab' => 'unpaid']) }}">Not paid yet <span class="badge bg-secondary">{{ $counts['unpaid'] }}</span></a></li>
</ul>

@if($tab === 'payments')
	<form method="GET" class="row g-2 align-items-end mb-3">
		<div class="col-md-3"><label class="form-label small" for="q">Company</label><input type="search" name="q" id="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Company name"></div>
		<div class="col-md-2"><label class="form-label small" for="type">Type</label>
			<select name="type" id="type" class="form-select form-select-sm"><option value="">Any</option>
				@foreach($types as $k => $label)<option value="{{ $k }}" @selected(request('type') === $k)>{{ $label }}</option>@endforeach
			</select></div>
		<div class="col-md-2"><label class="form-label small" for="status">Status</label>
			<select name="status" id="status" class="form-select form-select-sm"><option value="">Any</option>
				@foreach($statuses as $s)<option value="{{ $s }}" @selected(request('status') === $s)>{{ \App\Models\CompanyPayment::STATUS_LABELS[$s] ?? ucfirst($s) }}</option>@endforeach
			</select></div>
		<div class="col-md-2"><label class="form-label small" for="from">From</label><input type="date" name="from" id="from" value="{{ request('from') }}" class="form-control form-control-sm"></div>
		<div class="col-md-2"><label class="form-label small" for="to">To</label><input type="date" name="to" id="to" value="{{ request('to') }}" class="form-control form-control-sm"></div>
		@if(request('company'))<input type="hidden" name="company" value="{{ request('company') }}">@endif
		<div class="col-md-1 d-flex gap-1"><button class="btn btn-sm btn-primary w-100">Filter</button></div>
	</form>
	<div class="d-flex justify-content-between align-items-center mb-2">
		<span class="small text-muted">{{ $payments->total() }} payment(s)</span>
		<a href="{{ route('platform.payments.export', request()->query()) }}" class="btn btn-sm btn-outline-secondary"><i class="ti ti-download me-1"></i>Download CSV</a>
	</div>
	@include('platform.payments._table', ['rows' => $payments, 'showCompany' => true])
	<div class="mt-3">{{ $payments->links() }}</div>

@elseif($tab === 'overdue')
	<p class="small text-muted">Renewals that failed. These companies still work during the {{ config('billing.grace_days') }}-day grace period, then pause automatically if unpaid.</p>
	<div class="card"><div class="table-responsive">
		<table class="table table-hover mb-0 align-middle small">
			<thead><tr><th>Company</th><th>Owes</th><th>Card failed on</th><th>Days before pause</th><th>Plan</th><th>Contact</th></tr></thead>
			<tbody>
			@forelse($companies as $c)
				<tr>
					<td><a href="{{ route('platform.companies.show', $c) }}" class="fw-semibold">{{ $c->name }}</a></td>
					<td>{{ $c->owed ?? '—' }}@if($c->owed_invoice) · <a href="{{ $c->owed_invoice }}" target="_blank" rel="noopener">invoice</a>@endif</td>
					<td>{{ $c->past_due_since?->format('M j, Y') ?? '—' }}</td>
					<td><span class="badge {{ ($c->days_left ?? 0) <= 2 ? 'bg-danger' : 'bg-warning text-dark' }}">{{ $c->days_left ?? '—' }}</span></td>
					<td>{{ $c->plan?->name ?? '—' }}{{ $c->seats ? ' · ' . $c->seats . ' employees' : '' }}</td>
					<td>{{ $c->owner?->name }}<div class="text-muted">{{ $c->owner?->email }}</div></td>
				</tr>
			@empty
				<tr><td colspan="6" class="text-center text-muted py-4">Nobody is overdue.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div></div>

@elseif($tab === 'renewals')
	<div class="btn-group mb-3">
		@foreach([30, 60, 90] as $d)
			<a href="{{ route('platform.payments.index', ['tab' => 'renewals', 'days' => $d]) }}" class="btn btn-sm {{ $days === $d ? 'btn-secondary' : 'btn-outline-secondary' }}">Next {{ $d }} days</a>
		@endforeach
	</div>
	@php $expected = $companies->sum(fn ($c) => ($c->seats && $c->seat_price_cents) ? $c->seats * $c->seat_price_cents : 0); @endphp
	<p class="small"><strong>Expected:</strong> {{ \App\Models\Plan::money($expected) }} from {{ $companies->count() }} renewal(s){{ $companies->whereNull('seats')->count() ? ' (plus ' . $companies->whereNull('seats')->count() . ' on the earlier flat price)' : '' }}.</p>
	<div class="card"><div class="table-responsive">
		<table class="table table-hover mb-0 align-middle small">
			<thead><tr><th>Company</th><th>Renews on</th><th>Plan</th><th>Employees</th><th>Expected</th><th>Card saved</th><th>Contact</th></tr></thead>
			<tbody>
			@forelse($companies as $c)
				<tr>
					<td><a href="{{ route('platform.companies.show', $c) }}" class="fw-semibold">{{ $c->name }}</a></td>
					<td>{{ $c->paid_until?->format('M j, Y') }}</td>
					<td>{{ $c->plan?->name ?? ($c->hasCustomDeal() ? 'Custom' : 'Earlier flat price') }}</td>
					<td>{{ $c->seats ?? '—' }}</td>
					<td>{{ ($c->seats && $c->seat_price_cents) ? \App\Models\Plan::money($c->seats * $c->seat_price_cents) : '—' }}</td>
					<td>@if($c->pm_last_four)<span class="text-success">Yes · {{ ucfirst($c->pm_type) }} {{ $c->pm_last_four }}</span>@else<span class="text-danger">No</span>@endif</td>
					<td>{{ $c->owner?->email }}</td>
				</tr>
			@empty
				<tr><td colspan="7" class="text-center text-muted py-4">No renewals in the next {{ $days }} days.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div></div>

@else
	<p class="small text-muted">Companies that signed up and have not paid. They are removed automatically {{ $keepDays }} days after signing up.</p>
	<div class="card"><div class="table-responsive">
		<table class="table table-hover mb-0 align-middle small">
			<thead><tr><th>Company</th><th>Signed up</th><th>Removed in</th><th>Owner</th></tr></thead>
			<tbody>
			@forelse($companies as $c)
				@php $left = max(0, $keepDays - (int) floor($c->created_at->diffInDays(now()))); @endphp
				<tr>
					<td><a href="{{ route('platform.companies.show', $c) }}" class="fw-semibold">{{ $c->name }}</a></td>
					<td>{{ $c->created_at->format('M j, Y') }}</td>
					<td>{{ $left }} day(s)</td>
					<td>{{ $c->owner?->name }}<div class="text-muted">{{ $c->owner?->email }}</div></td>
				</tr>
			@empty
				<tr><td colspan="4" class="text-center text-muted py-4">Every sign-up has paid.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div></div>
@endif
@endsection
