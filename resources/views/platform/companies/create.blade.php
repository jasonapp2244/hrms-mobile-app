@extends('platform.layout')
@section('title', 'Create company')
@section('content')
<a href="{{ route('platform.companies.index') }}" class="small">&larr; All companies</a>
<h3 class="mt-2 mb-3">Create company</h3>
<div class="card"><div class="card-body">
<form method="POST" action="{{ route('platform.companies.store') }}">
	@csrf
	<div class="row g-3">
		<div class="col-md-6">
			<label class="form-label" for="company_name">Company name</label>
			<input name="company_name" id="company_name" value="{{ old('company_name') }}" class="form-control" required maxlength="255">
		</div>
		<div class="col-md-6">
			<label class="form-label" for="timezone">Timezone</label>
			<select name="timezone" id="timezone" class="form-select" required>
				@foreach($timezones as $group => $zones)
					<optgroup label="{{ $group }}">
						@foreach($zones as $id => $label)
							<option value="{{ $id }}" @selected(old('timezone', 'America/New_York') === $id)>{{ $label }}</option>
						@endforeach
					</optgroup>
				@endforeach
			</select>
		</div>
		<div class="col-md-4">
			<label class="form-label" for="owner_name">Owner name</label>
			<input name="owner_name" id="owner_name" value="{{ old('owner_name') }}" class="form-control" required maxlength="255">
		</div>
		<div class="col-md-4">
			<label class="form-label" for="owner_email">Owner email (their sign-in)</label>
			<input type="email" name="owner_email" id="owner_email" value="{{ old('owner_email') }}" class="form-control" required>
		</div>
		<div class="col-md-4">
			<label class="form-label" for="owner_password">Temporary password (10+ characters)</label>
			<input type="text" name="owner_password" id="owner_password" class="form-control" required minlength="10" autocomplete="new-password">
		</div>
		<div class="col-md-6">
			<label class="form-label" for="access">Access</label>
			<select name="access" id="access" class="form-select">
				<option value="pending" @selected(old('access') === 'pending')>Pending payment — the owner pays by Stripe after signing in</option>
				<option value="complimentary" @selected(old('access') === 'complimentary')>Complimentary — free access, no payment</option>
			</select>
		</div>
		<div class="col-md-6">
			<label class="form-label" for="paid_until">Complimentary until (leave empty for no end)</label>
			<input type="date" name="paid_until" id="paid_until" value="{{ old('paid_until') }}" class="form-control">
		</div>
	</div>
	<button class="btn btn-primary mt-3">Create company</button>
</form>
</div></div>
@endsection
