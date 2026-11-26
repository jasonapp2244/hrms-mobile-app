@extends('platform.layout')
@section('title', $company->name)
@section('content')
<a href="{{ route('platform.companies.index') }}" class="small">&larr; All companies</a>
<div class="d-flex align-items-center gap-2 mt-2 mb-3">
	<h3 class="mb-0">{{ $company->name }}</h3>
	@include('platform.companies._status', ['status' => $company->status])
</div>

<div class="row g-3">
	<div class="col-lg-6">
		<div class="card h-100"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Subscription</h6>
			<dl class="row mb-0 small">
				<dt class="col-5">Billing</dt><dd class="col-7">{{ $company->billing_mode }}</dd>
				<dt class="col-5">Paid until</dt><dd class="col-7">{{ $company->paid_until?->format('M j, Y') ?? ($company->isComplimentary() ? 'no end date' : '—') }}</dd>
				@if($company->past_due_since)
					<dt class="col-5">Past due since</dt><dd class="col-7">{{ $company->past_due_since->format('M j, Y') }}</dd>
				@endif
				@if($company->suspended_reason)
					<dt class="col-5">Reason</dt><dd class="col-7">{{ $company->suspended_reason }}</dd>
				@endif
				@if($company->status === 'cancelled' && $company->cancelled_at)
					<dt class="col-5 text-danger">Data deleted on</dt><dd class="col-7 text-danger">{{ $company->cancelled_at->copy()->addDays(config('billing.purge_after_days'))->format('M j, Y') }}</dd>
				@endif
				<dt class="col-5">Plan</dt><dd class="col-7">{{ $company->plan?->name ?? '—' }}@if($company->hasCustomDeal()) <span class="badge bg-info text-dark">custom deal</span>@endif</dd>
				<dt class="col-5">Employees</dt><dd class="col-7">{{ $active }} active / {{ $company->seatLimit() ?? 'no limit' }} paid @if($company->seatLimit() !== null && $active > $company->seatLimit()) <span class="text-danger fw-semibold">(over the limit)</span>@endif</dd>
				@if($company->seat_price_cents !== null)
					<dt class="col-5">Price</dt><dd class="col-7">{{ \App\Models\Plan::money($company->seat_price_cents) }}/employee/year @if($company->seats)= {{ \App\Models\Plan::money($company->seats * $company->seat_price_cents) }}/year @endif</dd>
				@endif
				<dt class="col-5">Paid to date</dt><dd class="col-7">{{ $paidTotal }}</dd>
				<dt class="col-5">Stripe customer</dt><dd class="col-7">{{ $company->stripe_id ?? '—' }}</dd>
				<dt class="col-5">Owner</dt><dd class="col-7">{{ $owner ? $owner->name . ' — ' . $owner->email : '—' }}</dd>
				<dt class="col-5">Timezone</dt><dd class="col-7">{{ $company->tz() }}</dd>
				<dt class="col-5">Created</dt><dd class="col-7">{{ $company->created_at?->format('M j, Y') }}</dd>
			</dl>
		</div></div>
	</div>

	<div class="col-lg-6">
		<div class="card h-100"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Usage</h6>
			<div class="d-flex gap-4">
				<div><div class="fs-28 fw-bold">{{ $active }}</div><div class="small text-muted">active employees</div></div>
				<div><div class="fs-28 fw-bold">{{ $users }}</div><div class="small text-muted">sign-in accounts</div></div>
				<div><div class="fs-28 fw-bold">{{ $company->offices_count }}</div><div class="small text-muted">branches</div></div>
			</div>
			<h6 class="text-muted text-uppercase small mt-3">Administrators</h6>
			<ul class="small mb-0">
				@forelse($admins as $a)
					<li>{{ $a->name }} — {{ $a->email }}</li>
				@empty
					<li class="text-muted">none</li>
				@endforelse
			</ul>
		</div></div>
	</div>

	<div class="col-lg-6">
		<div class="card"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Actions</h6>
			<form method="POST" action="{{ route('platform.companies.view-as', $company) }}" class="mb-3">
				@csrf
				<button class="btn btn-sm btn-outline-dark"><i class="ti ti-eye me-1"></i>Open read-only view of their panel</button>
				<div class="form-text">Signs in as the owner, can change nothing, and is recorded on the company's own activity log.</div>
			</form>
			<form method="POST" action="{{ route('platform.companies.complimentary', $company) }}" class="row g-2 align-items-end mb-3">
				@csrf
				<div class="col">
					<label class="form-label small" for="paid_until">Complimentary until (empty = no end)</label>
					<input type="date" name="paid_until" id="paid_until" class="form-control form-control-sm">
				</div>
				<div class="col-auto"><button class="btn btn-sm btn-success">Grant free access</button></div>
			</form>
			@if($company->allowsAccess())
				<form method="POST" action="{{ route('platform.companies.suspend', $company) }}" class="row g-2 align-items-end">
					@csrf
					<div class="col">
						<label class="form-label small" for="reason">Suspend — reason</label>
						<input name="reason" id="reason" class="form-control form-control-sm" required maxlength="255">
					</div>
					<div class="col-auto"><button class="btn btn-sm btn-danger">Suspend</button></div>
				</form>
			@else
				<form method="POST" action="{{ route('platform.companies.reactivate', $company) }}">
					@csrf
					<button class="btn btn-sm btn-primary">Reactivate without payment</button>
				</form>
			@endif
		</div></div>
	</div>

	<div class="col-lg-6">
		<div class="card"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Modules</h6>
			<p class="small text-muted">What this company may use. Switching a module off hides it from the panel and the app at once and removes its permissions from every role in the company. The data is kept.</p>
			<form method="POST" action="{{ route('platform.companies.modules', $company) }}">
				@csrf
				@method('PUT')
				@foreach($modules as $key => $m)
					<div class="form-check mb-2">
						<input class="form-check-input" type="checkbox" name="modules[]" value="{{ $key }}" id="mod-{{ $key }}" @checked($company->moduleEnabled($key))>
						<label class="form-check-label" for="mod-{{ $key }}"><strong>{{ $m['label'] }}</strong> <span class="small text-muted">— {{ $m['description'] }}</span></label>
					</div>
				@endforeach
				<button class="btn btn-sm btn-primary mt-2">Save modules</button>
			</form>
		</div></div>
	</div>

	<div class="col-lg-6">
		<div class="card h-100"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Custom deal</h6>
			<p class="small text-muted">This company's own price and/or employee limit, instead of the plan's (a dealer, a big customer, more than {{ $plans->where('is_active', true)->max('max_employees') ?? 100 }} employees). Leave a field empty to use the plan's. Applies to its next purchase or change of employees.</p>
			<form method="POST" action="{{ route('platform.companies.deal', $company) }}" class="row g-2">
				@csrf
				@method('PUT')
				<div class="col-12">
					<label class="form-label small" for="deal-plan">Plan</label>
					<select name="plan_id" id="deal-plan" class="form-select form-select-sm">
						<option value="">(none)</option>
						@foreach($plans as $p)<option value="{{ $p->id }}" @selected($company->plan_id === $p->id)>{{ $p->name }} ({{ $p->priceLabel() }}, up to {{ $p->max_employees }}){{ $p->is_active ? '' : ' (retired)' }}</option>@endforeach
					</select>
				</div>
				<div class="col-sm-6">
					<label class="form-label small" for="custom_price">Price per employee / year ($)</label>
					<input type="number" step="0.01" min="0.5" name="custom_price" id="custom_price" class="form-control form-control-sm" value="{{ $company->custom_price_cents !== null ? number_format($company->custom_price_cents / 100, 2, '.', '') : '' }}" placeholder="plan price">
				</div>
				<div class="col-sm-6">
					<label class="form-label small" for="custom_max_employees">Employee limit</label>
					<input type="number" min="1" name="custom_max_employees" id="custom_max_employees" class="form-control form-control-sm" value="{{ $company->custom_max_employees }}" placeholder="plan limit">
				</div>
				<div class="col-12"><button class="btn btn-sm btn-primary">Save deal</button></div>
			</form>
		</div></div>
	</div>

	<div class="col-lg-6">
		<div class="card h-100"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Record manual payment</h6>
			<p class="small text-muted">Money paid outside Stripe (bank transfer, cash, a dealer). It is saved in Payments with your name.</p>
			<form method="POST" action="{{ route('platform.companies.payments.store', $company) }}" class="row g-2">
				@csrf
				<div class="col-sm-4"><label class="form-label small" for="m-amount">Amount ($)</label><input type="number" step="0.01" min="0.01" name="amount" id="m-amount" class="form-control form-control-sm" required></div>
				<div class="col-sm-4"><label class="form-label small" for="m-date">Paid on</label><input type="date" name="paid_on" id="m-date" class="form-control form-control-sm" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required></div>
				<div class="col-sm-4"><label class="form-label small" for="m-method">Method</label>
					<select name="method" id="m-method" class="form-select form-select-sm">@foreach($methods as $m)<option>{{ $m }}</option>@endforeach</select></div>
				<div class="col-sm-6"><label class="form-label small" for="m-seats">Employees paid for (optional)</label><input type="number" min="1" name="seats" id="m-seats" class="form-control form-control-sm" placeholder="{{ $company->seats ?? 'unchanged' }}"></div>
				<div class="col-sm-6"><label class="form-label small" for="m-until">Extend paid until (optional)</label><input type="date" name="extend_until" id="m-until" class="form-control form-control-sm"></div>
				<div class="col-12"><label class="form-label small" for="m-note">Note</label><input name="note" id="m-note" maxlength="500" class="form-control form-control-sm" placeholder="Reference, receipt number"></div>
				<div class="col-12"><button class="btn btn-sm btn-success">Record payment</button></div>
			</form>
		</div></div>
	</div>

	<div class="col-12">
		<div class="d-flex justify-content-between align-items-center mb-2">
			<h6 class="text-muted text-uppercase small mb-0">Payments</h6>
			<a href="{{ route('platform.payments.index', ['company' => $company->id]) }}" class="small">All payments for {{ $company->name }} &rarr;</a>
		</div>
		@include('platform.payments._table', ['rows' => $payments, 'showCompany' => false])
	</div>

	@if($dealHistory->isNotEmpty())
	<div class="col-12">
		<div class="card"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Deal and payment changes</h6>
			<table class="table table-sm mb-0 small">
				@foreach($dealHistory as $h)
					<tr><td class="text-nowrap">{{ $h->created_at->format('M j, Y H:i') }}</td><td>{{ $h->description }}</td><td class="text-muted">{{ $h->actor_label }}</td></tr>
				@endforeach
			</table>
		</div></div>
	</div>
	@endif

	<div class="col-12">
		<div class="card"><div class="card-body">
			<h6 class="text-muted text-uppercase small">Subscription history</h6>
			<table class="table table-sm mb-0 small">
				@forelse($history as $h)
					<tr><td class="text-nowrap">{{ $h->created_at->format('M j, Y H:i') }}</td><td>{{ $h->description }}</td></tr>
				@empty
					<tr><td class="text-muted">No changes recorded.</td></tr>
				@endforelse
			</table>
		</div></div>
	</div>
</div>
@endsection
