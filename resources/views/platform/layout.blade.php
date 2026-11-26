{{--
	The platform owner's panel. Deliberately its own plain chrome rather than
	the company dashboard's: nothing here belongs to a company, and the two must
	never be mistaken for each other on screen.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="robots" content="noindex, nofollow">
	<title>@yield('title') | {{ config('app.name') }} Platform</title>
	<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/tabler-icons/tabler-icons.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
</head>
<body class="bg-light">
	<nav class="navbar navbar-expand bg-dark navbar-dark px-3">
		<a class="navbar-brand fw-bold" href="{{ route('platform.home') }}"><i class="ti ti-building-skyscraper me-1"></i>{{ config('app.name') }} Platform</a>
		@auth('platform')
		<ul class="navbar-nav me-auto">
			<li class="nav-item"><a class="nav-link @if(request()->routeIs('platform.companies.*')) active @endif" href="{{ route('platform.companies.index') }}">Companies</a></li>
			<li class="nav-item"><a class="nav-link @if(request()->routeIs('platform.payments.*')) active @endif" href="{{ route('platform.payments.index') }}">Payments</a></li>
			<li class="nav-item"><a class="nav-link @if(request()->routeIs('platform.plans.*')) active @endif" href="{{ route('platform.plans.index') }}">Plans</a></li>
			<li class="nav-item"><a class="nav-link @if(request()->routeIs('platform.roles.*')) active @endif" href="{{ route('platform.roles.index') }}">Built-in roles</a></li>
			<li class="nav-item"><a class="nav-link @if(request()->routeIs('platform.security.*')) active @endif" href="{{ route('platform.security.index') }}">Security</a></li>
		</ul>
		<form method="POST" action="{{ route('platform.logout') }}" class="d-flex align-items-center gap-2">
			@csrf
			<span class="text-white-50 small">{{ auth('platform')->user()->email }}</span>
			{{-- Solid: the theme greys out btn-outline-light, which left "Sign out" unreadable on the dark bar. --}}
			<button class="btn btn-sm btn-light">Sign out</button>
		</form>
		@endauth
	</nav>

	<main class="container py-4">
		@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
		@if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
		@if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

		@yield('content')
	</main>
</body>
</html>
