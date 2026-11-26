<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=0">
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<title>@yield('title', 'My Attendance') | {{ config('app.name') }}</title>
	<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
	<link rel="apple-touch-icon" href="{{ asset('assets/img/favicon.png') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/icons/feather/feather.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/tabler-icons/tabler-icons.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
	<style>
		body { background:#f5f6f8; }
		.emp-topbar { background:#fff; border-bottom:1px solid #e6e9ef; }
		.emp-topbar .logo { height:34px; }
		.emp-wrap { max-width:1200px; margin:0 auto; padding:20px 16px 60px; }
		.emp-avatar { width:44px; height:44px; border-radius:50%; background:#EAF0FA; color:#033C93;
			display:inline-flex; align-items:center; justify-content:center; font-weight:700; }
	</style>
</head>
<body>

	{{-- SaaS: the platform owner's read-only view of this company. --}}
	@isset($viewingAs)
		{{-- Fixed to the bottom: the template's header is fixed to the top, and a banner there hides it. --}}
		<div style="position:fixed;left:0;right:0;bottom:0;z-index:2000" class="bg-danger text-white text-center py-2 px-3 small shadow">
			<i class="ti ti-eye me-1"></i>Read-only view of <strong>{{ $viewingAs['company'] }}</strong> as {{ $viewingAs['as'] }} — nothing can be changed.
			<form method="POST" action="{{ route('platform.view-as.stop') }}" class="d-inline ms-2">
				@csrf
				<button class="btn btn-sm btn-light py-0">Stop viewing</button>
			</form>
		</div>
	@endisset
	<div class="emp-topbar">
		<div class="emp-wrap d-flex align-items-center justify-content-between py-2" style="padding-bottom:8px!important;padding-top:8px!important">
			<img src="{{ asset('assets/img/logo.png') }}" class="logo" alt="{{ config('app.name') }}">
			<div class="d-flex align-items-center gap-2">
				<span class="d-none d-sm-inline text-muted small">{{ auth()->user()->name }}</span>
				@include('layouts.partials.notification-bell')
				{{-- Deliberately its own icon rather than hanging off the name
					 above: that name is d-none below sm, which would leave a
					 phone user — most of this portal's traffic — with no way
					 to change their own password. --}}
				<a href="{{ route('profile.index') }}"
					class="btn btn-sm {{ request()->routeIs('profile.*') ? 'btn-primary' : 'btn-outline-secondary' }}"
					title="My profile" aria-label="My profile"><i class="ti ti-user"></i></a>
				<form method="POST" action="{{ route('logout') }}">
					@csrf
					<button type="submit" class="btn btn-sm btn-outline-secondary"><i class="ti ti-logout me-1"></i>Logout</button>
				</form>
			</div>
		</div>
	</div>

	<div class="emp-wrap">
		{{-- Portal nav. Two destinations only — this area is deliberately small. --}}
		<ul class="nav nav-pills mb-3 gap-2">
			<li class="nav-item">
				<a class="nav-link {{ request()->routeIs('employee.dashboard') ? 'active' : 'bg-white' }}"
					href="{{ route('employee.dashboard') }}"><i class="ti ti-calendar-check me-1"></i>Attendance</a>
			</li>
			@module('leave')
			<li class="nav-item">
				<a class="nav-link {{ request()->routeIs('employee.leave.*') ? 'active' : 'bg-white' }}"
					href="{{ route('employee.leave.index') }}"><i class="ti ti-calendar-off me-1"></i>My Leave</a>
			</li>
			@endmodule
			@module('shifts')
			<li class="nav-item">
				<a class="nav-link {{ request()->routeIs('employee.swaps.*') ? 'active' : 'bg-white' }}"
					href="{{ route('employee.swaps.index') }}"><i class="ti ti-arrows-exchange me-1"></i>Shift Swaps</a>
			</li>
			@endmodule
			<li class="nav-item">
				<a class="nav-link {{ request()->routeIs('employee.regularisations.*') ? 'active' : 'bg-white' }}"
					href="{{ route('employee.regularisations.index') }}"><i class="ti ti-edit me-1"></i>Fix Attendance</a>
			</li>
			@can('approve-leave')
			<li class="nav-item">
				<a class="nav-link {{ request()->routeIs('employee.approvals.*') ? 'active' : 'bg-white' }}"
					href="{{ route('employee.approvals.index') }}"><i class="ti ti-checklist me-1"></i>Team Approvals</a>
			</li>
			@endcan
			@role('manager')
			{{-- The way back out. A manager clocks in here like everybody else, and
				 without this the portal is a one-way door — their own dashboard is
				 reachable only by editing the address bar. Gated on the role rather
				 than a permission because that is exactly what the /manager group
				 is gated on, so the link can never point somewhere refused. --}}
			<li class="nav-item ms-auto">
				<a class="nav-link bg-white" href="{{ route('manager.dashboard') }}"><i class="ti ti-layout-dashboard me-1"></i>Team Dashboard</a>
			</li>
			@endrole
		</ul>

		@yield('content')
	</div>

	<script src="{{ asset('assets/js/jquery-3.7.1.min.js') }}"></script>
	<script src="{{ asset('assets/js/bootstrap.bundle.min.js') }}"></script>
	@stack('scripts')
</body>
</html>
