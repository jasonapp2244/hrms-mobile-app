@extends('auth.layout')

@section('title', 'Confirm your email')
@section('action', route('signup.confirm'))

@section('card')
	<div class="text-center mb-4">
		<h2 class="mb-2">Check your email</h2>
		<p class="mb-0 text-muted">We sent a 6-digit code to <strong>{{ $email }}</strong>. It expires in {{ \App\Services\Signup::CODE_MINUTES }} minutes.</p>
	</div>

	@if ($errors->any())
		<div class="alert alert-danger py-2 mb-3" role="alert">{{ $errors->first() }}</div>
	@endif

	<input type="hidden" name="token" value="{{ $token }}">
	<div class="mb-3">
		<label class="form-label" for="code">Code</label>
		<input type="text" name="code" id="code" class="form-control text-center fs-24" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required autofocus>
	</div>

	<button type="submit" class="btn btn-primary w-100 mb-3">Create my company</button>
	<p class="text-center mb-0"><a href="{{ route('signup') }}">Use a different email</a></p>
@endsection
