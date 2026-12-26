@php $rm = fn ($v) => 'RM '.number_format((float) $v, 2); @endphp
<!DOCTYPE html>
<html><body style="font-family:Arial,Helvetica,sans-serif;color:#1d2433;font-size:14px;line-height:1.45">
  <h2 style="margin:0 0 4px;color:#1f5bc8">Monthly Invoice Summary</h2>
  <p style="margin:0 0 16px;color:#5b6475">{{ $month->format('F Y') }} · the full list of lines due this month is attached ({{ \App\Billing\MonthlyReport::fileName($month) }}).</p>
  <table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:560px">
    <tr style="background:#eef3fd;text-align:left"><th>In {{ $month->format('F') }}</th><th style="text-align:right">Lines</th><th style="text-align:right">Amount</th></tr>
    <tr style="border-bottom:1px solid #e3e7ef"><td>Invoiced</td><td style="text-align:right">{{ $invoiced['n'] }}</td><td style="text-align:right">{{ $rm($invoiced['total']) }}</td></tr>
    <tr style="border-bottom:1px solid #e3e7ef"><td>Payments received</td><td style="text-align:right">{{ $paid['n'] }}</td><td style="text-align:right">{{ $rm($paid['total']) }}</td></tr>
    <tr style="border-bottom:1px solid #e3e7ef"><td>Credit notes</td><td style="text-align:right">{{ $credited['n'] }}</td><td style="text-align:right">{{ $rm($credited['total']) }}</td></tr>
  </table>
  <table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:560px;margin-top:16px">
    <tr style="background:#eef3fd;text-align:left"><th>Still open today</th><th style="text-align:right">Lines</th><th style="text-align:right">Amount</th></tr>
    <tr style="border-bottom:1px solid #e3e7ef"><td>To invoice</td><td style="text-align:right">{{ $open['to_be_invoiced']['n'] }}</td><td style="text-align:right">{{ $rm($open['to_be_invoiced']['total']) }}</td></tr>
    <tr style="border-bottom:1px solid #e3e7ef"><td>Awaiting payment</td><td style="text-align:right">{{ $open['pending_payment']['n'] }}</td><td style="text-align:right">{{ $rm($open['pending_payment']['total']) }}</td></tr>
    <tr style="border-bottom:1px solid #e3e7ef;color:#a14d00"><td><strong>Payment overdue</strong></td><td style="text-align:right">{{ $open['payment_overdue']['n'] }}</td><td style="text-align:right"><strong>{{ $rm($open['payment_overdue']['total']) }}</strong></td></tr>
  </table>
  @if ($overdueByClient->isNotEmpty())
    <h3 style="margin:20px 0 6px;font-size:15px">Largest overdue by client</h3>
    <table cellpadding="6" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:560px">
      @foreach ($overdueByClient as $c)
        <tr style="border-bottom:1px solid #e3e7ef"><td>{{ $c->client_name ?: '–' }}</td><td style="text-align:right">{{ $c->n }}</td><td style="text-align:right">{{ $rm($c->total) }}</td></tr>
      @endforeach
    </table>
  @endif
  <p style="margin:20px 0 0"><a href="{{ route('accounts', ['tab' => 'payment_overdue', 'jobs' => 'all']) }}" style="color:#1f5bc8">Open Invoices in Rental Track</a></p>
  <p style="margin:24px 0 0;color:#8a93a3;font-size:12px">Sent by Rental Track on the 1st of each month. Change who gets it under Settings &gt; Email notifications.</p>
</body></html>
