<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=0">
	<meta name="description" content="{{ config('app.name') }}">
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<title>@yield('title', 'Dashboard') | {{ config('app.name') }}</title>

	<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
	<link rel="apple-touch-icon" href="{{ asset('assets/img/favicon.png') }}">
	<script src="{{ asset('assets/js/theme-script.js') }}"></script>

	<link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/icons/feather/feather.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/tabler-icons/tabler-icons.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/select2/css/select2.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/fontawesome/css/fontawesome.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/fontawesome/css/all.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/bootstrap-datetimepicker.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/plugins/daterangepicker/daterangepicker.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/dataTables.bootstrap5.min.css') }}">
	<link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
	@stack('styles')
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

	<div id="global-loader" style="display: none;">
		<div class="page-loader"></div>
	</div>

	<!-- Main Wrapper -->
	<div class="main-wrapper">

		@include('layouts.partials.header')
		{{-- The shell is shared; the menu is not. Admin and HR get the sidebar of
			 their own app, the manager area passes its own, and neither can render
			 a link the other's middleware would refuse. --}}
		@include($sidebarPartial ?? 'layouts.partials.sidebar')

		<!-- Page Wrapper -->
		<div class="page-wrapper">
			<div class="content">
				@yield('content')
			</div>

			<div class="footer d-sm-flex align-items-center justify-content-between border-top bg-white p-3">
				<p class="mb-0">2026 &copy; {{ config('app.name') }}.</p>
			</div>
		</div>
		<!-- /Page Wrapper -->

	</div>
	<!-- /Main Wrapper -->

	<script src="{{ asset('assets/js/jquery-3.7.1.min.js') }}"></script>
	<script src="{{ asset('assets/js/bootstrap.bundle.min.js') }}"></script>
	<script src="{{ asset('assets/js/feather.min.js') }}"></script>
	<script src="{{ asset('assets/js/jquery.slimscroll.min.js') }}"></script>
	<script src="{{ asset('assets/plugins/theia-sticky-sidebar/ResizeSensor.js') }}"></script>
	<script src="{{ asset('assets/plugins/theia-sticky-sidebar/theia-sticky-sidebar.js') }}"></script>
	<script src="{{ asset('assets/plugins/select2/js/select2.min.js') }}"></script>
	<script src="{{ asset('assets/js/script.js') }}"></script>
	<script>
		// CSRF for all AJAX
		if (window.jQuery) {
			$.ajaxSetup({ headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') } });
		}
	</script>
	@stack('scripts')
</body>
</html>
