@extends('auth.layout')

{{--
	Where Stripe sends a payer back to from the app. A phone with KEMP
	installed opens the app on this link instead (verified app link); this page
	is what a browser sees. It decides nothing: the company is marked paid by
	Stripe's webhook, and the app re-reads its status when it comes forward.
--}}
@section('title', 'Payment')
@section('action', route('login'))

@section('card')
	@php($result = request('result'))
	<div class="text-center mb-4">
		@if($result === 'cancelled')
			<span class="avatar avatar-xl bg-light rounded-circle mb-3"><i class="ti ti-arrow-back-up fs-24"></i></span>
			<h2 class="mb-2">Payment cancelled</h2>
			<p class="mb-0 text-muted">Nothing was charged. You can subscribe any time from Billing in the {{ config('app.name') }} app or web panel.</p>
		@elseif($result === 'portal')
			<span class="avatar avatar-xl bg-light rounded-circle mb-3"><i class="ti ti-settings fs-24"></i></span>
			<h2 class="mb-2">All done</h2>
			<p class="mb-0 text-muted">Your billing details are saved. You can close this page and return to the {{ config('app.name') }} app.</p>
		@else
			<span class="avatar avatar-xl bg-success-transparent rounded-circle mb-3"><i class="ti ti-circle-check fs-24 text-success"></i></span>
			<h2 class="mb-2">Payment received</h2>
			<p class="mb-0 text-muted">Thank you. Return to the {{ config('app.name') }} app — it unlocks as soon as Stripe confirms, usually within a few seconds.</p>
		@endif
	</div>

	<a href="kemp://billing/done" class="btn btn-primary w-100 mb-2">Open the {{ config('app.name') }} app</a>
	<a href="{{ route('login') }}" class="btn btn-outline-secondary w-100">Open the web panel</a>
@endsection
