{{--
	SaaS onboarding: the first steps for a company that has just paid. Shown to
	whoever pays (manage-billing) until every step is done. Steps are worked out
	from what the company has done (App\Services\SetupChecklist), never ticked.
--}}
@php
	$setupCompany = auth()->user()?->company;
	$setupSteps = ($setupCompany && auth()->user()->can('manage-billing') && $setupCompany->allowsAccess())
		? app(\App\Services\SetupChecklist::class)->for($setupCompany)
		: [];
	$setupLeft = collect($setupSteps)->where('done', false)->count();
@endphp
@if($setupSteps && $setupLeft > 0)
<div class="card border-primary mb-3">
	<div class="card-body">
		<div class="d-flex align-items-center justify-content-between mb-2">
			<h5 class="mb-0"><i class="ti ti-rocket me-1"></i>Get {{ $setupCompany->name }} started</h5>
			<span class="badge bg-primary">{{ count($setupSteps) - $setupLeft }} of {{ count($setupSteps) }} done</span>
		</div>
		<ul class="list-unstyled mb-0">
			@foreach($setupSteps as $step)
				<li class="py-1">
					<i class="ti {{ $step['done'] ? 'ti-circle-check text-success' : 'ti-circle text-muted' }} me-2"></i>
					@if(! $step['done'] && $step['url'])
						<a href="{{ $step['url'] }}">{{ $step['label'] }}</a>
					@else
						<span class="{{ $step['done'] ? 'text-muted text-decoration-line-through' : '' }}">{{ $step['label'] }}</span>
					@endif
					@if($step['key'] === 'app' && ! $step['done'])
						<span class="small text-muted d-block ms-4">Staff install <strong>{{ config('app.name') }}</strong> from the App Store or Google Play and sign in with the email you add for them.</span>
					@endif
				</li>
			@endforeach
		</ul>
	</div>
</div>
@endif
