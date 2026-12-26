<!DOCTYPE html>
<html><body style="font-family:Arial,Helvetica,sans-serif;color:#1d2433;font-size:14px;line-height:1.45">
  <h2 style="margin:0 0 4px;color:#1f5bc8">Invoice Summary for Today</h2>
  <p style="margin:0 0 16px;color:#5b6475">{{ today()->format('l, j F Y') }} · {{ $lines->count() }} {{ Str::plural('line', $lines->count()) }} due to invoice</p>
  @if ($lines->isNotEmpty())
    <table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:720px">
      <tr style="background:#eef3fd;text-align:left">
        <th>Unit</th><th>Client</th><th>Period</th><th style="text-align:right">Amount (RM)</th><th></th>
      </tr>
      @foreach ($lines as $l)
        <tr style="border-bottom:1px solid #e3e7ef">
          <td><strong>{{ $l->machine_unit_id }}</strong></td>
          <td>{{ $l->client_name }}</td>
          <td>{{ $l->period_start?->format('j M') }} – {{ $l->period_end?->format('j M Y') }}</td>
          <td style="text-align:right">{{ number_format((float) $l->amount_to_invoice, 2) }}</td>
          <td><a href="{{ route('accounts.show', $l->id) }}" style="color:#1f5bc8">Open</a></td>
        </tr>
      @endforeach
      <tr><td colspan="3" style="text-align:right"><strong>Total</strong></td><td style="text-align:right"><strong>{{ number_format((float) $lines->sum('amount_to_invoice'), 2) }}</strong></td><td></td></tr>
    </table>
  @endif
  @if ($earlier > 0)
    <p style="margin:16px 0 0">Also <strong>{{ $earlier }}</strong> earlier {{ Str::plural('line', $earlier) }} not invoiced yet. <a href="{{ route('accounts', ['jobs' => 'all']) }}" style="color:#1f5bc8">See all in Rental Track</a></p>
  @endif
  <p style="margin:24px 0 0;color:#8a93a3;font-size:12px">Sent by Rental Track every morning. Amounts follow the billing rules; enter the actual invoice amount in the app.</p>
</body></html>
