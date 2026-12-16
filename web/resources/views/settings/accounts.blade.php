@extends('layouts.app', ['title' => 'Account settings'])

@section('content')
  <x-page-header title="Account settings" sub="Invoice emails" :back="route('profile')" />
  <div class="section lift">
    <form method="post" action="{{ route('settings.accounts.update') }}" class="panel form" novalidate>
      @csrf
      <x-flash />

      <h2>Daily invoice notification</h2>
      <label class="check"><input type="checkbox" name="daily_on" value="1" @checked(old('daily_on', $dailyOn))>
        <span><strong>Send "Invoice Summary for Today"</strong><br><small class="muted">Every morning at 8 AM: the billing lines due to invoice that day, with a link to each.</small></span></label>
      <label class="field">Recipients
        <textarea name="daily_to" rows="3" placeholder="accounts@equip-inc.com; finance@equip-inc.com">{{ old('daily_to', $dailyTo) }}</textarea>
        <small class="hint">Separate several addresses with ";".</small>
      </label>
      <div><button class="btn ghost small" type="submit" formaction="{{ route('settings.accounts.test', 'daily') }}">Send a test now</button></div>

      <h2 style="margin-top:8px">Monthly invoice summary</h2>
      <label class="check"><input type="checkbox" name="monthly_on" value="1" @checked(old('monthly_on', $monthlyOn))>
        <span><strong>Send the monthly summary</strong><br><small class="muted">On the 1st of each month at 8 AM, for the month just ended: invoiced, paid and credit notes, what is still open, and the largest overdue clients.</small></span></label>
      <label class="field">Recipients
        <textarea name="monthly_to" rows="3" placeholder="boss@equip-inc.com; accounts@equip-inc.com">{{ old('monthly_to', $monthlyTo) }}</textarea>
        <small class="hint">Separate several addresses with ";".</small>
      </label>
      <div><button class="btn ghost small" type="submit" formaction="{{ route('settings.accounts.test', 'monthly') }}">Send a test now</button></div>

      <p class="muted" style="margin:0;font-size:13px">Test emails go to the addresses already saved, so save first. The 8 AM emails need the scheduled task on the server.</p>
      <div class="form-actions">
        <button class="btn" type="submit">Save settings</button>
      </div>
    </form>
  </div>
@endsection
