@extends('platform.layout')
@section('title', 'Two-factor')
@section('content')
<div class="row justify-content-center">
	<div class="col-md-5">
		<div class="card shadow-sm">
			<div class="card-body p-4">
				<div class="text-center mb-4"><img src="{{ asset('assets/img/logo.png') }}" alt="{{ config('app.name') }}" class="img-fluid" style="max-height:48px"></div>
				<h4 class="mb-1">{{ $enroll ? 'Set up your authenticator' : 'Enter your code' }}</h4>
				@if($enroll)
					<p class="text-muted small">A second factor is required on every platform account. Add this account to your authenticator app, then type the 6-digit code it shows.</p>
					<div class="text-center my-3">{!! \App\Support\QrCode::svg($uri) !!}</div>
					<p class="small text-muted text-center">Or enter this key by hand: <code class="user-select-all">{{ $secret }}</code></p>
				@else
					<p class="text-muted small">Open your authenticator app and type the code for {{ config('app.name') }} Platform.</p>
				@endif
				<form method="POST" action="{{ route('platform.two-factor.verify') }}">
					@csrf
					<div class="mb-3">
						<label class="form-label" for="code">6-digit code</label>
						<input type="text" name="code" id="code" class="form-control" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required autofocus>
					</div>
					<button class="btn btn-primary w-100">Verify</button>
				</form>
			</div>
		</div>
	</div>
</div>
@endsection
