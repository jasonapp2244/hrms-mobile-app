@extends('layouts.app')
@section('title', 'Billing')
@section('content')
@php
	$action = $summary['action'];
	$status = $summary['status'];
	$held = ! in_array($status, ['active', 'past_due'], true);
	$plans = $summary['plans'];
	$used = $summary['seats_used'];
@endphp

<div class="d-md-flex d-block align-items-center justify-content-between page-breadcrumb mb-3">
	<div class="my-auto mb-2"><h2 class="mb-1">Billing</h2>
		<nav><ol class="breadcrumb mb-0">
			<li class="breadcrumb-item"><a href="{{ route('dashboard') }}"><i class="ti ti-smart-home"></i></a></li>
			<li class="breadcrumb-item active">Billing</li>
		</ol></nav></div>
</div>

@if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

@if(request('paid'))
	<div class="alert alert-success d-flex align-items-center">
		<i class="ti ti-circle-check me-2"></i>
		<div>Thank you — Stripe is confirming your payment. This page updates within a few seconds; refresh if it still says unpaid.</div>
	</div>
@endif

@if($status === 'pending_payment')
	<div class="alert alert-info d-flex align-items-center">
		<i class="ti ti-info-circle me-2"></i>
		<div><strong>{{ $company->name }} is almost ready.</strong> Choose a plan and subscribe to switch on the web panel and the {{ config('app.name') }} app for your whole team.</div>
	</div>
@elseif($status === 'past_due')
	<div class="alert alert-warning d-flex align-items-center">
		<i class="ti ti-alert-triangle me-2"></i>
		<div><strong>Your renewal payment did not go through.</strong> Everything keeps working for a few more days. Pay now or update your card to avoid a pause.</div>
	</div>
@elseif($status === 'cancelled' && $company->cancelled_at)
	<div class="alert alert-danger d-flex align-items-center">
		<i class="ti ti-trash me-2"></i>
		<div><strong>Your subscription has ended.</strong> Your data is kept until
			<strong>{{ $company->cancelled_at->copy()->addDays(config('billing.purge_after_days'))->timezone($company->tz())->format('F j, Y') }}</strong>
			and then permanently deleted. Download it below, or subscribe again to keep everything.</div>
	</div>
@elseif($held)
	<div class="alert alert-danger d-flex align-items-center">
		<i class="ti ti-lock me-2"></i>
		<div><strong>Your subscription is not active</strong>, so the panel and the app are paused for your staff. Nothing has been deleted — pay to switch everything back on.</div>
	</div>
@endif

@include('partials.setup-checklist')

<div class="row">
	<div class="col-lg-7">
		<div class="card">
			<div class="card-body">
				<h5 class="mb-1">{{ config('app.name') }} — yearly plan</h5>
				<p class="text-muted mb-4">Priced per employee, per year. Everyone in the company uses the web panel and the mobile app; you pay for the active employees you need, and can add more at any time.</p>

				<dl class="row small mb-4">
					<dt class="col-sm-4">Status</dt>
					<dd class="col-sm-8">{{ ucfirst(str_replace('_', ' ', $status)) }}{{ $summary['cancels_at_end'] ? ' — cancels at the end of the paid year' : '' }}</dd>
					@if($summary['plan'])
						<dt class="col-sm-4">Plan</dt>
						<dd class="col-sm-8">{{ $summary['plan']['name'] }}{{ $summary['plan']['custom'] ? ' (custom)' : '' }} — up to {{ $summary['max_employees'] }} employees</dd>
					@endif
					@if($summary['seats'] !== null)
						<dt class="col-sm-4">Employees</dt>
						<dd class="col-sm-8"><strong>{{ $used }}</strong> active of <strong>{{ $summary['seats'] }}</strong> paid for</dd>
					@endif
					@if($summary['price'])
						<dt class="col-sm-4">Price</dt>
						<dd class="col-sm-8">{{ $summary['price']['display'] }}@if($summary['yearly_total']) — {{ $summary['yearly_total'] }}@endif</dd>
					@endif
					<dt class="col-sm-4">{{ $summary['billing_mode'] === 'complimentary' ? 'Free access until' : 'Paid until' }}</dt>
					<dd class="col-sm-8">{{ $company->paid_until ? $company->paid_until->timezone($company->tz())->format('F j, Y') : ($summary['billing_mode'] === 'complimentary' ? 'No end date' : '—') }}</dd>
					@if($summary['card'])
						<dt class="col-sm-4">Card</dt>
						<dd class="col-sm-8">{{ ucfirst($summary['card']['brand']) }} ending {{ $summary['card']['last4'] }}</dd>
					@endif
				</dl>

				@if($action === 'none')
					<p class="mb-0 text-muted">Your company has complimentary access. There is nothing to pay.</p>
				@elseif(! $summary['configured'])
					<div class="alert alert-secondary mb-0">Online payment is not set up on this server yet. Please contact {{ config('app.name') }} support.</div>
				@elseif($action === 'subscribe')
					<form method="POST" action="{{ route('billing.subscribe') }}" id="subscribe-form">
						@csrf
						<label class="form-label fw-semibold">Choose a plan</label>
						<div class="list-group mb-3">
							@foreach($plans as $i => $p)
								<label class="list-group-item d-flex align-items-center gap-3">
									<input class="form-check-input mt-0" type="radio" name="plan_id" value="{{ $p['id'] }}"
										data-price="{{ $p['price_cents'] }}" data-max="{{ $p['max_employees'] }}"
										@checked(old('plan_id', $plans[0]['id'] ?? null) == $p['id'])>
									<span class="flex-grow-1"><strong>{{ $p['name'] }}</strong>{{ $p['custom'] ? ' (custom)' : '' }}<br>
										<span class="small text-muted">{{ $p['display'] }} per employee per year · up to {{ $p['max_employees'] }} employees</span></span>
								</label>
							@endforeach
						</div>
						<div class="row g-2 align-items-end mb-2">
							<div class="col-sm-5">
								<label class="form-label fw-semibold" for="seats">How many employees?</label>
								<input type="number" class="form-control" name="seats" id="seats" min="{{ max(1, $used) }}" value="{{ old('seats', max(1, $used)) }}" required>
							</div>
							<div class="col-sm-7"><div class="fs-20 fw-bold" id="subscribe-total" aria-live="polite"></div></div>
						</div>
						@if($used > 0)<p class="small text-muted">You have {{ $used }} active employees, so choose at least {{ $used }}.</p>@endif
						<button class="btn btn-primary btn-lg mt-2"><i class="ti ti-credit-card me-1"></i>Subscribe</button>
						<p class="small text-muted mt-2 mb-0">You will be taken to Stripe's secure payment page. {{ config('app.name') }} never sees your card number. Above {{ collect($plans)->max('max_employees') }} employees? Contact {{ config('app.name') }} for a custom price.</p>
					</form>
				@elseif($action === 'pay')
					<form method="POST" action="{{ route('billing.pay') }}" class="d-inline">
						@csrf
						<button class="btn btn-warning btn-lg"><i class="ti ti-credit-card me-1"></i>Pay now</button>
					</form>
					<form method="POST" action="{{ route('billing.portal') }}" class="d-inline ms-2">
						@csrf
						<button class="btn btn-outline-secondary">Update card</button>
					</form>
				@else
					@if($summary['can_change'])
						<div class="border rounded p-3 mb-3">
							<h6 class="mb-2"><i class="ti ti-users-plus me-1"></i>Add employees</h6>
							@if($summary['seats'] < $summary['max_employees'])
								<form method="GET" action="{{ route('billing.change') }}" class="row g-2 align-items-end">
									<div class="col-sm-6">
										<label class="form-label small" for="new-seats">New total (up to {{ $summary['max_employees'] }})</label>
										<input type="number" class="form-control" name="seats" id="new-seats" min="{{ max(1, $used) }}" max="{{ $summary['max_employees'] }}" value="{{ min($summary['max_employees'], $summary['seats'] + 1) }}" required>
									</div>
									<div class="col-sm-6"><button class="btn btn-primary w-100">See the price</button></div>
								</form>
								<p class="small text-muted mt-2 mb-0">One payment now, for the rest of your paid year only. Your plan and renewal date stay the same.</p>
							@else
								<p class="small mb-2">Your plan is full: it covers up to {{ $summary['max_employees'] }} employees.</p>
							@endif
							@if($summary['next_plan'])
								<form method="GET" action="{{ route('billing.change') }}" class="mt-2">
									<input type="hidden" name="plan_id" value="{{ $summary['next_plan']['id'] }}">
									<input type="hidden" name="seats" value="{{ min($summary['next_plan']['max_employees'], $summary['seats'] + 1) }}">
									<button class="btn btn-outline-primary btn-sm">Move to {{ $summary['next_plan']['name'] }} ({{ $summary['next_plan']['display'] }} per employee, up to {{ $summary['next_plan']['max_employees'] }})</button>
								</form>
							@elseif($summary['seats'] >= $summary['max_employees'])
								<p class="small text-muted mb-0">Need more? Contact {{ config('app.name') }} for a custom price.</p>
							@endif
						</div>
					@elseif($summary['seats'] === null && $action === 'manage')
						<p class="small text-muted">You are on the earlier yearly plan with no employee limit.</p>
					@endif
					<form method="POST" action="{{ route('billing.portal') }}">
						@csrf
						<button class="btn btn-outline-primary"><i class="ti ti-settings me-1"></i>Manage card, invoices or cancel</button>
					</form>
				@endif

				<hr class="my-4">
				<a href="{{ route('billing.export') }}" class="btn btn-outline-secondary btn-sm"><i class="ti ti-download me-1"></i>Download all company data (ZIP of CSV files)</a>
			</div>
		</div>
	</div>

	<div class="col-lg-5">
		<div class="card">
			<div class="card-body">
				<h5 class="mb-3">Payments</h5>
				@forelse($summary['payments'] as $p)
					<div class="d-flex justify-content-between border-bottom py-2 small">
						<div>
							<div class="fw-semibold">{{ $p['type_label'] }}</div>
							<div class="text-muted">{{ \Illuminate\Support\Carbon::parse($p['date'])->timezone($company->tz())->format('M j, Y') }}</div>
						</div>
						<div class="text-end">
							<div class="fw-semibold">{{ $p['amount'] }}</div>
							<div class="{{ $p['status'] === 'failed' ? 'text-danger' : 'text-muted' }}">{{ ucfirst($p['status']) }}@if($p['invoice_url']) · <a href="{{ $p['invoice_url'] }}" target="_blank" rel="noopener">Invoice</a>@endif</div>
						</div>
					</div>
				@empty
					<p class="text-muted small mb-0">No payments yet.</p>
				@endforelse
			</div>
		</div>
	</div>
</div>
@endsection

@push('scripts')
<script>
	// The yearly total for the chosen plan and number, before going to Stripe.
	(function () {
		var form = document.getElementById('subscribe-form');
		if (!form) return;
		var seats = document.getElementById('seats');
		var out = document.getElementById('subscribe-total');
		function update() {
			var plan = form.querySelector('input[name="plan_id"]:checked');
			if (!plan) { out.textContent = ''; return; }
			var max = parseInt(plan.dataset.max, 10);
			seats.max = max;
			var n = parseInt(seats.value, 10) || 0;
			if (n > max) { out.textContent = 'This plan covers up to ' + max + ' employees.'; return; }
			var total = (parseInt(plan.dataset.price, 10) * n) / 100;
			out.textContent = '$' + total.toFixed(2) + ' / year';
		}
		form.addEventListener('change', update);
		seats.addEventListener('input', update);
		update();
	})();
</script>
@endpush
