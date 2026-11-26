@extends('platform.layout')
@section('title', 'Security')
@section('content')
<h3 class="mb-1">Platform security</h3>
<p class="text-muted">Sign-in attempts and lockouts against addresses that match no account, and app crashes from before anybody signed in. No single company owns these, so they appear only here.</p>

<div class="card mb-4">
	<div class="card-header"><h6 class="mb-0">Unattributed sign-in failures and lockouts</h6></div>
	<div class="table-responsive">
		<table class="table table-sm mb-0 small">
			<thead><tr><th>When</th><th>Event</th><th>Address tried</th><th>IP</th></tr></thead>
			<tbody>
			@forelse($events as $e)
				<tr>
					<td class="text-nowrap">{{ $e->created_at->format('M j, Y H:i') }}</td>
					<td><span class="badge bg-{{ $e->event_class }}">{{ $e->event_label }}</span></td>
					<td>{{ $e->actor_label }}</td>
					<td>{{ $e->ip_address }}</td>
				</tr>
			@empty
				<tr><td colspan="4" class="text-muted text-center py-3">Nothing recorded.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div>
</div>
<div class="mb-4">{{ $events->links() }}</div>

<div class="card">
	<div class="card-header"><h6 class="mb-0">Recent crashes before sign-in</h6></div>
	<div class="table-responsive">
		<table class="table table-sm mb-0 small">
			<thead><tr><th>When</th><th>Platform</th><th>Version</th><th>Exception</th><th>Message</th></tr></thead>
			<tbody>
			@forelse($crashes as $c)
				<tr>
					<td class="text-nowrap">{{ $c->occurred_at?->format('M j, Y H:i') }}</td>
					<td>{{ $c->platform }}</td>
					<td>{{ $c->app_version }}</td>
					<td>{{ $c->exception }}</td>
					<td>{{ \Illuminate\Support\Str::limit($c->message, 120) }}</td>
				</tr>
			@empty
				<tr><td colspan="5" class="text-muted text-center py-3">None.</td></tr>
			@endforelse
			</tbody>
		</table>
	</div>
</div>
@endsection
