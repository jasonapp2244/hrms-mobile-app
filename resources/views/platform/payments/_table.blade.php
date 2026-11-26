{{-- Payments table, shared by the Payments page and a company's page. --}}
<div class="card"><div class="table-responsive">
	<table class="table table-hover mb-0 align-middle small">
		<thead><tr>
			<th>Date</th>
			@if($showCompany)<th>Company</th>@endif
			<th>Type</th><th>Amount</th><th>Status</th><th>Plan</th><th>Employees</th><th>Invoice / note</th>
		</tr></thead>
		<tbody>
		@forelse($rows as $p)
			<tr>
				<td class="text-nowrap">{{ $p->occurred_at?->format('M j, Y H:i') }}</td>
				@if($showCompany)
					<td>@if($p->company_id)<a href="{{ route('platform.companies.show', $p->company_id) }}">{{ $p->company_name }}</a>@else{{ $p->company_name }} <span class="text-muted">(deleted)</span>@endif</td>
				@endif
				<td>{{ $p->typeLabel() }}</td>
				<td class="fw-semibold text-nowrap">{{ $p->amountLabel() }}@if($p->refunded_cents > 0 && $p->status !== 'refunded')<div class="text-muted fw-normal">{{ \App\Models\Plan::money($p->refunded_cents, $p->currency) }} refunded</div>@endif</td>
				<td>
					@switch($p->status)
						@case('paid')<span class="badge bg-success">Paid</span>@break
						@case('failed')<span class="badge bg-danger">Failed</span>@if($p->failure_reason)<div class="text-muted">{{ $p->failure_reason }}</div>@endif @break
						@case('action_required')<span class="badge bg-warning text-dark">Needs confirmation</span>@if($p->failure_reason)<div class="text-muted">{{ $p->failure_reason }}</div>@endif @break
						@case('void')<span class="badge bg-light text-dark border">Cancelled</span>@if($p->failure_reason)<div class="text-muted">{{ $p->failure_reason }}</div>@endif @break
						@default<span class="badge bg-secondary">Refunded</span>
					@endswitch
				</td>
				<td>{{ $p->plan_name ?? '—' }}</td>
				<td class="text-nowrap">@if($p->seats_before !== null && $p->seats_before !== $p->seats_after){{ $p->seats_before }} → @endif{{ $p->seats_after ?? '—' }}</td>
				<td>
					@if($p->invoice_url)<a href="{{ $p->invoice_url }}" target="_blank" rel="noopener">Invoice</a>@endif
					@if($p->invoice_pdf) · <a href="{{ $p->invoice_pdf }}" target="_blank" rel="noopener">PDF</a>@endif
					@if($p->type === 'manual')
						{{ $p->method }}@if($p->note) — {{ $p->note }}@endif
						<div class="text-muted">by {{ $p->recorder?->email ?? 'a platform admin' }}</div>
					@endif
				</td>
			</tr>
		@empty
			<tr><td colspan="{{ $showCompany ? 8 : 7 }}" class="text-center text-muted py-4">No payments.</td></tr>
		@endforelse
		</tbody>
	</table>
</div></div>
