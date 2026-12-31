@php
  $item = fn ($l) => 'Client: '.($l->client_name ?: '–').', Machine: '.($l->machine_unit_id ?: '–').', Amount: '
      .($l->amount_to_invoice === null ? 'not set' : 'RM '.number_format((float) $l->amount_to_invoice, 2));
  // "New" is shown only when some of the entries were emailed before.
  $tag = $new->count() < $today->count() + $late->count() ? $new->pluck('id')->all() : [];
  $list = route('accounts', ['jobs' => 'non_mmhe', 'tab' => 'to_be_invoiced']);
@endphp
<!DOCTYPE html>
<html><body style="font-family:Arial,Helvetica,sans-serif;color:#1d2433;font-size:14px;line-height:1.45">
  <h2 style="margin:0 0 4px;color:#1f5bc8">To invoice</h2>
  <p style="margin:0 0 16px;color:#5b6475">{{ today()->format('l, j F Y') }}</p>

  <p style="margin:0 0 4px"><strong>To invoice today ({{ $today->count() }})</strong></p>
  @if ($today->isEmpty())
    <p style="margin:0 0 16px">No invoices are due today.</p>
  @else
    <ul style="margin:0 0 16px;padding-left:20px">
      @foreach ($today as $l)
        <li style="margin:0 0 6px">@if (in_array($l->id, $tag, true))<strong style="color:#1f5bc8">New</strong> – @endif{{ $item($l) }}</li>
      @endforeach
    </ul>
  @endif

  @if ($late->isNotEmpty())
    <p style="margin:0 0 4px"><strong>Late, not invoiced yet ({{ $late->count() }})</strong></p>
    <ul style="margin:0 0 16px;padding-left:20px">
      @foreach ($late as $l)
        <li style="margin:0 0 6px">@if (in_array($l->id, $tag, true))<strong style="color:#1f5bc8">New</strong> – @endif{{ $item($l) }} (due {{ $l->due_date->format('j M Y') }})</li>
      @endforeach
    </ul>
  @endif

  <p style="margin:0 0 16px">For MMHE jobs, there {{ $mmhe === 1 ? 'is' : 'are' }} <strong>{{ $mmhe ?: 'no' }}</strong> {{ Str::plural('invoice', $mmhe) }} to be issued as of today.</p>

  <p style="margin:0">Open the To invoice list (Non-MMHE):<br><a href="{{ $list }}" style="color:#1f5bc8">{{ $list }}</a></p>
  <p style="margin:24px 0 0;color:#8a93a3;font-size:12px">Sent by Rental Track when a new entry appears in To invoice (Non-MMHE). Amounts follow the billing rules; enter the actual invoice amount in the app.</p>
</body></html>
