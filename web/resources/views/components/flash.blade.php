@if (session('status'))
  <p class="notice flash-row"><span>{{ session('status') }}</span>
    @if (session('undo'))<form method="post" action="{{ route('moves.undo', session('undo')) }}" class="inline">@csrf<button class="btn ghost small" type="submit">Undo</button></form>@endif
  </p>
@endif
@if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
@if ($errors->any())
  <div class="notice error" role="alert">
    @if ($errors->count() === 1){{ $errors->first() }}@else<strong>Please fix these:</strong><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
  </div>
@endif
