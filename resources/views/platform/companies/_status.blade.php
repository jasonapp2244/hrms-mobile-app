@php($badge = [
	'active' => 'success', 'past_due' => 'warning', 'pending_payment' => 'info',
	'suspended' => 'danger', 'cancelled' => 'secondary',
][$status] ?? 'secondary')
<span class="badge bg-{{ $badge }}">{{ str_replace('_', ' ', $status) }}</span>
