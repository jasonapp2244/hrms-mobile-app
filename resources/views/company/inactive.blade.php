@extends('auth.layout')

{{--
	What a held company's staff see instead of the dashboard (SaaS).

	Built on the signed-out layout because there is nothing behind it to
	navigate to. The layout wraps the card in a form; its action is the sign-out
	route, so the one button on the page is also the one way out.
--}}
@section('title', 'Account inactive')
@section('action', route('logout'))

@section('card')
	<div class="text-center mb-4">
		<span class="avatar avatar-xl bg-warning-transparent rounded-circle mb-3"><i class="ti ti-lock fs-24 text-warning"></i></span>
		<h2 class="mb-2">Account inactive</h2>
		<p class="mb-0 text-muted">
			{{ $company?->name ?? 'Your company' }}’s KEMP subscription is not active right now,
			so the dashboard and the app are paused. Nothing has been deleted.
		</p>
	</div>

	<div class="alert alert-info d-flex align-items-start py-2 mb-3">
		<i class="ti ti-info-circle me-2 mt-1"></i>
		<span>Please ask your company’s administrator to renew the subscription. Everything comes back the moment it is paid.</span>
	</div>

	<button type="submit" class="btn btn-primary w-100">Sign out</button>
@endsection
