@extends('layouts.app', ['title' => 'Settings'])

@section('content')
  <x-settings-head />
  <div class="section">
    <div class="panel form">
      <x-flash />
      <div><h2 style="margin:0">Google Drive</h2><p class="muted" style="margin:4px 0 0">Where uploaded documents and photos are kept.</p></div>
      @if (! $configured)
        <p class="notice warn">Google Drive is not set up on the server yet. Add GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET to the app's .env file
          (from the company Google Cloud project), with this redirect address on the OAuth client:</p>
        <code class="copy-line">{{ $redirect }}</code>
      @elseif ($connected)
        <p class="notice">Connected to <strong>{{ $account ?: 'Google Drive' }}</strong>. Everything uploaded or made in the app goes to the
          <strong>Rental Track</strong> folder in that Drive: Machines (documents, photos, report PDFs), Client machines, Vehicles, HR (leave attachments, selfies) and Home cards.</p>
        <p class="muted" style="margin:0">Staff open the files through the app; they don't need access to the Drive themselves.</p>
        <form method="post" action="{{ route('settings.drive.disconnect') }}" onsubmit="return confirm('Disconnect Google Drive? Uploads stop until it is connected again. Files already in Drive stay there.')">
          @csrf
          <div class="form-actions"><button class="btn ghost danger" type="submit">Disconnect</button></div>
        </form>
      @else
        <p>Connect the company Google account once. The app can only see and change the files it uploads itself.</p>
        <form method="post" action="{{ route('settings.drive.connect') }}">
          @csrf
          <div class="form-actions"><button class="btn" type="submit">Connect Google Drive</button></div>
        </form>
      @endif
    </div>
    @if ($connected)
      <div class="panel form" style="margin-top:16px">
        <div><h2 style="margin:0">Files still on the server</h2>
          <p class="muted" style="margin:4px 0 0">A new file goes to Google Drive right away. If Google does not take it, it waits here and the daily backup task tries again.</p></div>
        @if ($waiting)
          <ul style="margin:0">@foreach ($waiting as $kind => $n)<li>{{ \App\Support\ServerFiles::LABELS[$kind] }}: {{ number_format($n) }}</li>@endforeach</ul>
          <form method="post" action="{{ route('settings.drive.server') }}" onsubmit="this.querySelector('button').disabled = true">@csrf
            <div class="form-actions plain"><button class="btn" type="submit">Move to Google Drive now</button></div></form>
        @else
          <p class="notice">Nothing is waiting on the server.</p>
        @endif
      </div>
    @endif
    @if ($glide && $glide['total'])
      @php $all = $glide['moved'] === $glide['total']; @endphp
      <div class="panel form" style="margin-top:16px" data-glide-move data-url="{{ route('settings.drive.glide') }}" @if (request('go')) data-go @endif>
        <div><h2 style="margin:0">Documents still in Glide</h2>
          <p class="muted" style="margin:4px 0 0">Copies certificates, manuals, signatures, service call photos and videos, and vehicle photos from Glide's storage to this Drive.
            Each record switches to the new copy once it is checked. Nothing is deleted in Glide.</p></div>
        <progress data-bar max="{{ $glide['total'] }}" value="{{ $glide['moved'] }}" style="width:100%;height:14px;accent-color:var(--brand)" aria-label="Files moved"></progress>
        <p style="margin:0" data-count>{{ number_format($glide['moved']) }} of {{ number_format($glide['total']) }} files moved ({{ number_format($glide['mb']) }} MB)@if ($glide['failed']), {{ $glide['failed'] }} with a problem @endif</p>
        @if ($all)
          <p class="notice">All documents are on Google Drive. The app no longer uses Glide's storage.</p>
        @else
          <p class="notice" data-msg role="status" @if (! $glide['waiting']) hidden @endif>Press Start and keep this page open. You can stop at any time and go on later, and others can keep using the app.</p>
          <div class="form-actions plain">
            @if ($glide['waiting'])<button type="button" class="btn" data-start>{{ $glide['moved'] ? 'Continue' : 'Start' }}</button>@endif
          </div>
        @endif
        @if ($glide['failed'])
          <div class="notice warn">Could not be moved:
            <ul>@foreach ($glide['problems'] as $p)<li><a class="link-inline" href="{{ $p->url }}" target="_blank" rel="noopener">{{ $p->name }}</a>: {{ $p->error }}</li>@endforeach</ul>
          </div>
          <form method="post" action="{{ route('settings.drive.glide.retry') }}">@csrf<div class="form-actions plain"><button class="btn ghost" type="submit">Try these again</button></div></form>
        @endif
      </div>
      <script src="{{ asset('js/glide-move.js') }}?v=93" defer></script>
    @endif
  </div>
@endsection
