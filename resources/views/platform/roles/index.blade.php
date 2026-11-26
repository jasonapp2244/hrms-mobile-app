@extends('platform.layout')
@section('title', 'Built-in roles')
@section('content')
<h3 class="mb-1">Built-in roles</h3>
<p class="text-muted">These four roles exist in every company. A change here applies to all customers at once. Companies build their own extra roles on their Roles &amp; Permissions screen, inside the modules you allow them.</p>

@foreach($roles as $role)
<div class="card mb-3">
	<div class="card-header"><h5 class="mb-0">{{ \App\Http\Controllers\EmployeeAccountController::roleLabel($role->name) }}</h5></div>
	<div class="card-body">
		<form method="POST" action="{{ route('platform.roles.update', $role) }}">
			@csrf
			@method('PUT')
			<div class="row">
				@foreach($permissions as $permission)
					<div class="col-md-4 col-sm-6 mb-2">
						<div class="form-check">
							<input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $permission->name }}"
								id="p-{{ $role->id }}-{{ $permission->id }}"
								@checked($role->permissions->contains('name', $permission->name))
								@disabled($role->name === 'admin')>
							<label class="form-check-label" for="p-{{ $role->id }}-{{ $permission->id }}">{{ ucwords(str_replace('-', ' ', $permission->name)) }}</label>
						</div>
					</div>
				@endforeach
			</div>
			@if($role->name === 'admin')
				<span class="text-muted small"><i class="ti ti-shield-lock me-1"></i>The admin role always has every permission.</span>
			@else
				<button class="btn btn-sm btn-primary mt-2">Save for every company</button>
			@endif
		</form>
	</div>
</div>
@endforeach
@endsection
