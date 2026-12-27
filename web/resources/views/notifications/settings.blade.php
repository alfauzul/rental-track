@extends('layouts.app', ['title' => 'Notification settings'])

@section('content')
  <x-page-header title="Notification settings" sub="What you hear about, and where" :back="route('notifications')" />
  <div class="section lift">
    <form method="post" action="{{ route('notifications.save') }}" class="panel form" novalidate>
      @csrf
      <x-flash />
      <label class="check switch-row"><input type="checkbox" name="enabled" value="1" data-notify-master @checked(old('enabled', $me->notify_enabled))>
        <span><strong>Notifications</strong><br><small class="muted">On: what you tick below goes to your bell list, and as an alert to the devices you turn on further down. You are not told about things you did yourself, except for Account status and deletions.</small></span></label>

      <div data-notify-types @class(['notify-types', 'off' => ! $me->notify_enabled])>
        @foreach ($groups as $group => $types)
          <h2>{{ $group }}</h2>
          @foreach ($types as $key => [$g, $label, $module])
            <label class="check"><input type="checkbox" name="types[]" value="{{ $key }}" @checked(! in_array($key, $off, true))><span>{{ $label }}</span></label>
          @endforeach
        @endforeach
      </div>
      <div class="form-actions"><button class="btn" type="submit">Save choices</button></div>
    </form>

    <div class="panel" id="device" data-push data-vapid="{{ $vapid }}" data-subscribe="{{ route('notifications.subscribe') }}"
         data-unsubscribe="{{ route('notifications.unsubscribe') }}" data-test="{{ route('notifications.test') }}">
      <h2 style="margin:0">Alerts on this device</h2>
      <p class="muted" data-push-status style="margin:0">Checking this device…</p>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button type="button" class="btn small" data-push-on hidden>Turn on alerts here</button>
        <button type="button" class="btn ghost small" data-push-off hidden>Turn off alerts here</button>
        <button type="button" class="btn ghost small" data-push-test>Send me a test</button>
      </div>
      <p class="notice" data-push-ios hidden>On iPhone and iPad, alerts work only from the installed app: in Safari tap <strong>Share</strong>, then <strong>Add to Home Screen</strong>. Open Rental Track from the new icon, sign in, and come back here.</p>
      @if ($devices->isNotEmpty())
        <h2 style="margin:8px 0 0;font-size:15px">Your devices with alerts on</h2>
        <div class="list">
          @foreach ($devices as $d)
            <div class="device-row">
              <span>{{ $d->device ?: 'Device' }}<br><small class="muted">Added {{ \Illuminate\Support\Carbon::parse($d->created_at)->format('j M Y') }}</small></span>
              <form method="post" action="{{ route('notifications.unsubscribe') }}">@csrf<input type="hidden" name="id" value="{{ $d->id }}"><button class="btn ghost small" type="submit">Remove</button></form>
            </div>
          @endforeach
        </div>
      @endif
    </div>
  </div>
  <script src="{{ asset('js/push.js') }}?v=50" defer></script>
@endsection
