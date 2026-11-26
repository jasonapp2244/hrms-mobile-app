@extends('platform.layout')
@section('title', $plan->exists ? 'Edit ' . $plan->name : 'Add plan')
@section('content')
<a href="{{ route('platform.plans.index') }}" class="small">&larr; All plans</a>
<h3 class="mt-2 mb-3">{{ $plan->exists ? 'Edit ' . $plan->name : 'Add plan' }}</h3>

<div class="row">
	<div class="col-lg-6">
		<div class="card"><div class="card-body">
			<form method="POST" action="{{ $plan->exists ? route('platform.plans.update', $plan) : route('platform.plans.store') }}">
				@csrf
				@if($plan->exists) @method('PUT') @endif

				<div class="mb-3">
					<label class="form-label" for="name">Name</label>
					<input name="name" id="name" class="form-control" maxlength="60" required value="{{ old('name', $plan->name) }}">
				</div>
				<div class="row g-3 mb-3">
					<div class="col-sm-6">
						<label class="form-label" for="price">Price per employee, per year (USD)</label>
						<div class="input-group">
							<span class="input-group-text">$</span>
							<input type="number" step="0.01" min="0.5" name="price" id="price" class="form-control" required value="{{ old('price', $plan->exists ? number_format($plan->price_cents / 100, 2, '.', '') : '') }}">
						</div>
					</div>
					<div class="col-sm-6">
						<label class="form-label" for="max_employees">Employee limit</label>
						<input type="number" min="1" name="max_employees" id="max_employees" class="form-control" required value="{{ old('max_employees', $plan->max_employees) }}">
					</div>
				</div>
				<input type="hidden" name="currency" value="USD">
				<div class="mb-3">
					<label class="form-label" for="sort">Order on the billing page</label>
					<input type="number" min="0" name="sort" id="sort" class="form-control" value="{{ old('sort', $plan->sort ?? 0) }}">
				</div>
				<div class="form-check mb-3">
					<input type="hidden" name="is_active" value="0">
					<input class="form-check-input" type="checkbox" name="is_active" value="1" id="is_active" @checked(old('is_active', $plan->is_active))>
					<label class="form-check-label" for="is_active">Offered to companies (untick to retire it; companies already on it keep it)</label>
				</div>

				@if($plan->exists)
					<div class="alert alert-info small">Changing the price: new subscriptions and later plan changes pay the new price. Companies already on {{ $plan->name }} keep their current price, including at renewal. Changing the limit applies to everyone on the plan straight away.</div>
				@endif

				<button class="btn btn-primary">{{ $plan->exists ? 'Save plan' : 'Add plan' }}</button>
			</form>
		</div></div>
	</div>
</div>
@endsection
