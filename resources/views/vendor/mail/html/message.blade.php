{{--
	Laravel's message layout, published for one change (SaaS branding): the
	header shows the sending company's logo and name when the mail carries a
	`brand` (App\Support\MailBrand), and KEMP's name otherwise.
--}}
@props(['brand' => null])
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
@if (! empty($brand['logo']))
<img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}" style="max-height: 48px; max-width: 220px; height: auto; border: 0;"><br>
@endif
{{ $brand['name'] ?? config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $brand['footer'] ?? $brand['name'] ?? config('app.name') }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
