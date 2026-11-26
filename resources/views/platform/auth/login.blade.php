@extends('platform.layout')
@section('title', 'Sign in')
@section('content')
<div class="row justify-content-center">
	<div class="col-md-5">
		<div class="card shadow-sm">
			<div class="card-body p-4">
				<div class="text-center mb-4"><img src="{{ asset('assets/img/logo.png') }}" alt="{{ config('app.name') }}" class="img-fluid" style="max-height:48px"></div>
				<h4 class="mb-1">Platform sign in</h4>
				<p class="text-muted small mb-4">For the people who run {{ config('app.name') }} itself. Company staff sign in at <a href="{{ route('login') }}">the company login</a>.</p>
				<form method="POST" action="{{ route('platform.login.attempt') }}">
					@csrf
					<div class="mb-3">
						<label class="form-label" for="email">Email</label>
						<input type="email" name="email" id="email" value="{{ old('email') }}" class="form-control" required autofocus>
					</div>
					<div class="mb-3">
						<label class="form-label" for="password">Password</label>
						<input type="password" name="password" id="password" class="form-control" required>
					</div>
					<button class="btn btn-primary w-100">Continue</button>
				</form>
			</div>
		</div>
	</div>
</div>
@endsection
