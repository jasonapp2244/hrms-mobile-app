@extends('auth.layout')

@section('title', 'Create company account')
@section('action', route('signup.start'))

@section('card')
	<div class="text-center mb-4">
		<h2 class="mb-2">Create company account</h2>
		<p class="mb-0 text-muted">One yearly price for your whole company. After this you confirm your email, pay by card through Stripe, and add your team.</p>
	</div>

	@if ($errors->any())
		<div class="alert alert-danger py-2 mb-3" role="alert">
			<ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
		</div>
	@endif

	<div class="mb-3">
		<label class="form-label" for="company_name">Company name</label>
		<input name="company_name" id="company_name" value="{{ old('company_name') }}" class="form-control" required maxlength="255" autofocus>
	</div>
	<div class="mb-3">
		<label class="form-label" for="name">Your name</label>
		<input name="name" id="name" value="{{ old('name') }}" class="form-control" required maxlength="255" autocomplete="name">
	</div>
	<div class="mb-3">
		<label class="form-label" for="email">Your work email</label>
		<input type="email" name="email" id="email" value="{{ old('email') }}" class="form-control" required autocomplete="email">
	</div>
	<div class="mb-3">
		<label class="form-label" for="password">Password (at least 10 characters)</label>
		<input type="password" name="password" id="password" class="form-control" required minlength="10" autocomplete="new-password">
	</div>
	<div class="mb-3">
		<label class="form-label" for="timezone">Company timezone</label>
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

	<button type="submit" class="btn btn-primary w-100 mb-3">Send my code</button>
	<p class="text-center mb-0">Already have an account? <a href="{{ route('login') }}">Sign in</a></p>
@endsection
