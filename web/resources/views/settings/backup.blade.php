@extends('layouts.app', ['title' => 'Settings'])
@php
  use App\Support\GoogleDrive;
  use Illuminate\Support\Carbon;
  use Illuminate\Support\Number;
  $ok = $status['ok'] ?? null;
  // Just started: the backup may not have reported yet when this page opens.
  $busy = $running || (request('started') && ! $problem && (! $ok || Carbon::parse($ok['at'])->diffInSeconds(now()) > 60) && (int) request('n') < 3);
@endphp

@section('content')
  <x-settings-head />
  <div class="section">
    <div class="panel form">
      <x-flash />
      <div>
        <h2 style="margin:0">Backup</h2>
        <p class="muted" style="margin:4px 0 0">Every night at 12 midnight, the app saves all its records to Google Drive, in the folder <strong>Rental Track / Backups</strong>.
          The {{ \App\Backup\Backup::KEEP }} newest days stay; older ones go to the Drive bin. If the midnight backup fails, it is tried again at 8 AM.</p>
      </div>
      @if (! $connected)
        <p class="notice warn">Google Drive is not connected, so no backup is made. <a class="link-inline" href="{{ route('settings.drive') }}">Connect Google Drive</a></p>
      @else
        @if ($busy)
          <p class="notice" role="status">Backup is running. This usually takes a minute or two; you can leave this page.</p>
        @elseif ($problem)
          <p class="notice error">The last backup did not finish: {{ $problem }}</p>
        @endif
        @if ($ok)
          <p style="margin:0">Last good backup: <strong>{{ Carbon::parse($ok['at'])->format('j M Y, g:i A') }}</strong>, {{ number_format($ok['rows']) }} records.</p>
          <ul style="margin:0;padding-left:20px">
            @foreach ($ok['files'] as $name => $size)<li>{{ $name }} <span class="muted">({{ Number::fileSize($size, 1) }})</span></li>@endforeach
          </ul>
          <p style="margin:0">Days kept: {{ collect($status['days'] ?? [])->map(fn ($d) => Carbon::parse($d)->format('j M Y'))->join(', ') }}</p>
        @elseif (! $busy)
          <p class="notice warn">No backup has been made yet.</p>
        @endif
        <form method="post" action="{{ route('settings.backup.run') }}">
          @csrf
          <div class="form-actions plain">
            <button class="btn" type="submit" @disabled($busy)>Back up now</button>
            @if ($ok)<a class="btn ghost" href="{{ GoogleDrive::folderLink($ok['folder']) }}" target="_blank" rel="noopener">Open in Drive</a>@endif
          </div>
        </form>
        <p class="muted" style="margin:0">The files include HR, medical leave and staff details. Only people who can sign in to {{ $account ?: 'the connected Google account' }} can open them, unless someone shares the folder.</p>
      @endif
    </div>
    <div class="panel form" style="margin-top:16px">
      <h2 style="margin:0">If the website is down</h2>
      <p style="margin:0"><strong>To look something up:</strong> open the Excel files on Google Drive: Rental, Accounts, Fleet and contacts, Service, HR.</p>
      <p style="margin:0"><strong>To bring the app back:</strong> import the file "Database &lt;date&gt;.sql.gz" in phpMyAdmin. It replaces every record in the app with the ones from that day.</p>
      <p class="muted" style="margin:0">Not in the daily backup: the app itself, and files kept only on the server (leave attachments, report PDFs, Home card pictures).</p>
    </div>
  </div>
  @if ($busy)
    <script>setTimeout(function () { location.replace(@json(route('settings.backup', $running ? [] : ['started' => 1, 'n' => (int) request('n') + 1]))); }, 5000);</script>
  @endif
@endsection
