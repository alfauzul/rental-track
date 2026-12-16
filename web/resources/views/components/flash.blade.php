@if (session('status'))<p class="notice">{{ session('status') }}</p>@endif
@if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
@if ($errors->any())
  <div class="notice error" role="alert">
    @if ($errors->count() === 1){{ $errors->first() }}@else<strong>Please fix these:</strong><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
  </div>
@endif
