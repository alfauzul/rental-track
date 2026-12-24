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
        <p class="notice">Connected to <strong>{{ $account ?: 'Google Drive' }}</strong>. Uploaded documents go to
          <strong>Rental Track / Machines / &lt;machine ID&gt;</strong> in that Drive.</p>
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
  </div>
@endsection
