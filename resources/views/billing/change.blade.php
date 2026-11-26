@extends('layouts.app')
@section('title', 'Confirm change')
@section('content')
<div class="d-md-flex d-block align-items-center justify-content-between page-breadcrumb mb-3">
	<div class="my-auto mb-2"><h2 class="mb-1">Confirm</h2>
		<nav><ol class="breadcrumb mb-0">
			<li class="breadcrumb-item"><a href="{{ route('dashboard') }}"><i class="ti ti-smart-home"></i></a></li>
			<li class="breadcrumb-item"><a href="{{ route('billing.show') }}">Billing</a></li>
			<li class="breadcrumb-item active">Confirm</li>
		</ol></nav></div>
</div>

<div class="row">
	<div class="col-lg-6">
		<div class="card">
			<div class="card-body">
				@php $changingPlan = $plan && $plan->id !== $company->plan_id; @endphp
				<h5 class="mb-3">{{ $changingPlan ? 'Move to ' . $plan->name : 'Add employees' }}</h5>
				<dl class="row small mb-3">
					<dt class="col-6">Employees now</dt><dd class="col-6">{{ $company->seats }}</dd>
					<dt class="col-6">Employees after</dt><dd class="col-6 fw-semibold">{{ $preview['seats'] }}</dd>
					@if($plan)<dt class="col-6">Plan</dt><dd class="col-6">{{ $plan->name }}</dd>@endif
					@if($preview['yearly_display'])<dt class="col-6">Yearly price from renewal</dt><dd class="col-6">{{ $preview['yearly_display'] }}</dd>@endif
					<dt class="col-6">Renewal date</dt><dd class="col-6">{{ $company->paid_until?->timezone($company->tz())->format('F j, Y') ?? '—' }} (unchanged)</dd>
				</dl>

				@php $fewer = ! $changingPlan && $preview['seats'] < (int) $company->seats; @endphp
				@if($fewer)
					<div class="alert alert-info">Fewer employees: nothing to pay now and no refund. Your next renewal bills for {{ $preview['seats'] }} employees.</div>
				@else
					<div class="alert alert-primary">
						<div class="small">To pay now, for the rest of your paid year:</div>
						<div class="fs-28 fw-bold">{{ $preview['display'] }}</div>
					</div>
				@endif

				<form method="POST" action="{{ route('billing.change.apply') }}">
					@csrf
					<input type="hidden" name="seats" value="{{ $preview['seats'] }}">
					@if($changingPlan)<input type="hidden" name="plan_id" value="{{ $plan->id }}">@endif
					<button class="btn btn-primary btn-lg"><i class="ti ti-credit-card me-1"></i>{{ $fewer ? 'Confirm' : 'Pay ' . $preview['display'] }}</button>
					<a href="{{ route('billing.show') }}" class="btn btn-link">Cancel</a>
				</form>
				<p class="small text-muted mt-3 mb-0">Charged to your saved card. If the bank asks for a check, or no card is saved, Stripe's secure page opens to finish. If the payment fails, nothing changes.</p>
			</div>
		</div>
	</div>
</div>
@endsection
