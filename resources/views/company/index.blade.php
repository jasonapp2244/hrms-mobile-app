@extends('layouts.app')
@section('title','Company Profile')
@section('content')
<div class="d-md-flex d-block align-items-center justify-content-between page-breadcrumb mb-3">
  <div class="my-auto mb-2"><h2 class="mb-1">Company Profile</h2>
    <nav><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="{{ route('dashboard') }}"><i class="ti ti-smart-home"></i></a></li>
      <li class="breadcrumb-item active">Company Profile</li>
    </ol></nav></div>
  <div class="d-flex align-items-center flex-wrap"></div>
</div>

@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
@if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

<div class="card">
  <div class="card-header">
    <h5 class="mb-0">Company Details</h5>
  </div>
  <div class="card-body">
    <form action="{{ route('company.update') }}" method="POST" enctype="multipart/form-data">
      @csrf
      @method('PUT')
      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label">Name <span class="text-danger">*</span></label>
          <input type="text" name="name" class="form-control" value="{{ old('name', $company->name) }}" required>
        </div>
        <div class="col-md-6">
          <label class="form-label">Email</label>
          <input type="email" name="email" class="form-control" value="{{ old('email', $company->email) }}">
        </div>
        <div class="col-md-6">
          <label class="form-label">Phone</label>
          <input type="text" name="phone" class="form-control" value="{{ old('phone', $company->phone) }}">
        </div>
        <div class="col-md-6">
          <label class="form-label">Website</label>
          <input type="text" name="website" class="form-control" value="{{ old('website', $company->website) }}">
        </div>
        <div class="col-md-6">
          <label class="form-label" for="logo_file">Company logo</label>
          @if($company->logo)
            <div class="mb-2 d-flex align-items-center gap-3">
              <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($company->logo) }}" alt="{{ $company->name }} logo" style="max-height:40px;max-width:160px">
              <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="remove_logo" value="1" id="remove_logo"><label class="form-check-label small" for="remove_logo">Remove</label></div>
            </div>
          @endif
          <input type="file" name="logo_file" id="logo_file" class="form-control" accept="image/png,image/jpeg,image/webp">
          <div class="form-text">Shown in the panel, on PDFs and emails, and in the app. PNG, JPG or WebP, up to 1&nbsp;MB.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label">City</label>
          <input type="text" name="city" class="form-control" value="{{ old('city', $company->city) }}">
        </div>
        <div class="col-md-6">
          <label class="form-label">Country</label>
          <input type="text" name="country" class="form-control" value="{{ old('country', $company->country) }}">
        </div>
        <div class="col-12">
          <label class="form-label">Address</label>
          <textarea name="address" class="form-control" rows="3">{{ old('address', $company->address) }}</textarea>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="company-timezone">Timezone <span class="text-danger">*</span></label>
          {{-- US zones only, by name (a non-US zone already saved stays listed). This decides
               what "09:00" means for every shift, what "today" is for every
               report, and the time printed on every punch, web and phone. --}}
          @php $selectedTz = old('timezone', $company->timezone ?: \App\Support\Timezones::DEFAULT); @endphp
          <select name="timezone" id="company-timezone" class="form-select" required>
            @foreach(\App\Support\Timezones::grouped(current: $company->timezone) as $group => $zones)
              <optgroup label="{{ $group }}">
                @foreach($zones as $id => $label)
                  <option value="{{ $id }}" @selected($selectedTz === $id)>{{ $label }}</option>
                @endforeach
              </optgroup>
            @endforeach
          </select>
          <div class="form-text">
            Local time there now: <strong id="company-timezone-now">{{ now($company->tz())->format('D j M, h:i A') }}</strong>.
            Shifts, "today", reports and the phone all follow this.
          </div>
        </div>
        <div class="col-md-6">
          <label class="form-label">Currency <span class="text-danger">*</span></label>
          @php $selectedCurrency = old('currency', $company->currency ?? 'USD'); @endphp
          <select name="currency" class="form-select" required>
            @foreach(\App\Http\Controllers\CompanyController::currencies($company->currency) as $code => $label)
              <option value="{{ $code }}" @selected($selectedCurrency === $code)>{{ $label }}</option>
            @endforeach
          </select>
        </div>
      </div>
      <div class="mt-4">
        <button type="submit" class="btn btn-primary">Save Company</button>
      </div>
    </form>
  </div>
</div>
@endsection

@push('scripts')
<script>
  // Shows the clock in the zone being picked, before anything is saved, so
  // "is this the right one?" has an answer on the form itself.
  (function () {
    var select = document.getElementById('company-timezone');
    var out = document.getElementById('company-timezone-now');
    if (!select || !out || !window.Intl) return;

    function show() {
      try {
        out.textContent = new Intl.DateTimeFormat('en-US', {
          timeZone: select.value, weekday: 'short', day: 'numeric', month: 'short',
          hour: '2-digit', minute: '2-digit', hour12: true
        }).format(new Date());
      } catch (e) {
        // An old browser that does not know the zone keeps the server's line.
      }
    }

    select.addEventListener('change', show);
  })();
</script>
@endpush
