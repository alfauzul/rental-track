@extends('layouts.app', ['title' => 'Billing line'])
@php
  use App\Models\InvoiceLine;
  $job = $l->job;
  $canEdit = Gate::allows('module', ['accounts', 'edit']);
  $d = fn ($v) => $v?->format('j M Y') ?? '–';
  $rm = fn ($v) => $v === null ? '–' : 'RM '.number_format((float) $v, 2);
@endphp

@section('content')
  <x-page-header :title="$l->machine_unit_id ?: 'Billing line'" :sub="($l->client_name ?: '').' · '.($l->credit_for_id ? ($l->cn_no ? 'Credit note issued' : 'Credit note to issue') : (InvoiceLine::STAGES[$l->stage] ?? $l->stage))" :back="$l->credit_for_id ? route('credit-notes') : route('accounts', ['tab' => $l->stage])" />
  <div class="section lift">
    <x-flash />
    @if ($l->flag_note)
      @if ($l->needsAttention())
        <div class="notice flag-banner flag-row">
          <span><strong>Check this {{ $l->invoiced ? 'invoice' : 'line' }}.</strong> {{ $l->flag_note }}@if ($l->invoiced) It may need amending.@endif</span>
          @can('module', ['accounts', 'edit'])
            <form method="post" action="{{ route('accounts.ack', $l->id) }}" class="inline">@csrf<button class="btn small" type="submit">Acknowledge</button></form>
          @endcan
        </div>
      @else
        <p class="notice">{{ $l->flag_note }} Acknowledged by {{ $l->flag_ack_by }} on {{ $l->flag_ack_at->format('j M Y') }}.</p>
      @endif
    @endif
    @foreach ($credits as $c)
      <a class="notice flag-row cn-link" href="{{ route('accounts.show', $c->id) }}">
        <span><strong>Credit note {{ $c->cn_no ? $c->cn_no : 'to issue' }}:</strong> RM {{ number_format(abs((float) $c->amount_to_invoice), 2) }} for {{ $d($c->period_start) }} – {{ $d($c->period_end) }}</span>
        <span>Open ›</span>
      </a>
    @endforeach
    <div class="grid-2">
      <div class="panel">
        <h2>Billing</h2>
        <dl class="facts">
          <dt>Period</dt><dd>{{ $d($l->period_start) }} – {{ $d($l->period_end) }}</dd>
          <dt>Due to invoice</dt><dd>{{ $d($l->due_date) }}</dd>
          <dt>Rate</dt><dd>{{ $rm($l->rate) }} / {{ \App\Models\RentalJob::PER[$l->rental_type] ?? '–' }}</dd>
          <dt>To invoice</dt><dd><strong>{{ $rm($l->amount_to_invoice) }}</strong></dd>
          <dt>Stage</dt><dd><span class="chip {{ $l->stageClass() }}">{{ InvoiceLine::STAGES[$l->stage] ?? $l->stage }}</span></dd>
          @if ($l->cn_issued)<dt>Net</dt><dd>{{ $rm($l->net_amount) }}</dd>@endif
          @if ($l->remarks)<dt>Remarks</dt><dd>{{ $l->remarks }}</dd>@endif
          @if ($job)<dt>Job</dt><dd><a href="{{ route('rental.show', $job) }}" class="link">{{ $job->number() }}</a> · {{ \App\Models\RentalJob::day($job->start_date) }} – {{ $d($job->end_date) }}</dd>@endif
        </dl>
        @if (! $l->invoiced && $canEdit)
          <form method="post" action="{{ route('accounts.destroy', $l->id) }}" onsubmit="return confirm('Delete this billing line? It will not be made again.')">
            @csrf @method('DELETE')
            <button class="btn danger small" type="submit">Delete this line</button>
          </form>
        @endif
        @unless ($l->glide_row_id)<p class="muted" style="margin:0;font-size:13px">Made by the app's billing rules. Until it is invoiced it follows changes to the job.</p>@endunless
      </div>

      @if ($l->credit_for_id)
        @php $invoice = \App\Models\InvoiceLine::find($l->credit_for_id); @endphp
        <div class="panel">
          <h2>Credit note to issue</h2>
          <dl class="facts">
            <dt>For invoice</dt><dd>@if ($invoice)<a class="link" href="{{ route('accounts.show', $invoice->id) }}">{{ $invoice->invoice_no ?: '#'.$invoice->id }}</a> · RM {{ number_format((float) $invoice->invoiced_amount, 2) }}@else – @endif</dd>
            <dt>Days not used</dt><dd>{{ $d($l->period_start) }} – {{ $d($l->period_end) }}</dd>
            <dt>Refund</dt><dd><strong>{{ $rm(-$l->amount_to_invoice) }}</strong></dd>
            @if ($l->cn_issued)<dt>CN</dt><dd><strong>{{ $l->cn_no }}</strong> · {{ $d($l->cn_date) }} · {{ $rm($l->cn_amount) }}</dd>@endif
          </dl>
          @if ($canEdit)
            <form method="post" action="{{ route('accounts.cn', $l->id) }}" class="form" novalidate>
              @csrf
              <div class="field-grid">
                <label class="field">CN no.<input name="cn_no" value="{{ old('cn_no', $l->cn_no) }}" required autocomplete="off"></label>
                <label class="field">CN date<input type="date" name="cn_date" value="{{ old('cn_date', ($l->cn_date ?? today())->format('Y-m-d')) }}" required></label>
                <label class="field">Amount (RM)<input type="number" step="0.01" min="0" name="cn_amount" value="{{ old('cn_amount', $l->cn_amount ?? -$l->amount_to_invoice) }}" required></label>
              </div>
              <p class="muted" style="margin:0;font-size:13px">Saved on the invoice above too, so its net amount drops by the credit.</p>
              <div class="form-actions plain">
                @unless ($l->cn_issued)<button class="btn danger" type="submit" formaction="{{ route('accounts.destroy', $l->id) }}" formmethod="post" name="_method" value="DELETE" onclick="return confirm('No credit note needed? This line is deleted.')">No CN needed</button>@endunless
                <button class="btn" type="submit">{{ $l->cn_issued ? 'Save credit note' : 'Record credit note' }}</button>
              </div>
            </form>
          @endif
        </div>
      @else
      <div class="panel">
        <h2>Invoice</h2>
        @if ($l->invoiced || $l->invoice_no)
          @unless ($l->invoiced)<p class="notice warn">Invoice made but not issued to the customer yet.</p>@endunless
          <dl class="facts">
            <dt>Invoice no.</dt><dd><strong>{{ $l->invoice_no ?: '–' }}</strong></dd>
            <dt>Date</dt><dd>{{ $d($l->invoice_date) }}</dd>
            <dt>Amount</dt><dd>{{ $rm($l->invoiced_amount) }}</dd>
            <dt>Payment term</dt><dd>{{ $l->payment_term_days !== null ? $l->payment_term_days.' days' : '–' }}</dd>
            @if ($l->invoiced)<dt>Pay by</dt><dd>{{ $d($l->payment_due_date) }}</dd>@endif
            <dt>By</dt><dd>{{ $l->invoiced_by ?: '–' }}</dd>
          </dl>
        @endif
        @if ($canEdit)
          @php $issued = old('invoiced', $l->invoiced ? '1' : ($l->invoice_no ? '0' : '1')); @endphp
          <form method="post" action="{{ route('accounts.invoice', $l->id) }}" class="form" novalidate>
            @csrf
            <div class="field">Invoiced?
              <div class="seg yes-no" role="radiogroup" aria-label="Invoiced?">
                <label><input type="radio" name="invoiced" value="1" @checked($issued === '1')><span>Yes, issued</span></label>
                <label><input type="radio" name="invoiced" value="0" @checked($issued === '0')><span>No, not yet</span></label>
              </div>
              <small class="hint">Choose No if the invoice is made but not yet sent to the customer. It stays in To invoice.</small>
            </div>
            <div class="field-grid">
              <label class="field">Invoice no.<input name="invoice_no" value="{{ old('invoice_no', $l->invoice_no) }}" autocomplete="off" placeholder="e.g. TIV1226/001"></label>
              <label class="field">Invoice date<input type="date" name="invoice_date" value="{{ old('invoice_date', ($l->invoice_date ?? today())->format('Y-m-d')) }}"></label>
              <label class="field">Amount (RM)<input type="number" step="0.01" min="0" name="invoiced_amount" value="{{ old('invoiced_amount', $l->invoiced_amount ?? $l->amount_to_invoice) }}"></label>
              <label class="field">Payment term (days)<input type="number" min="0" max="365" name="payment_term_days" value="{{ old('payment_term_days', $l->payment_term_days ?? $job?->client?->payment_term_days ?? 30) }}"></label>
            </div>
            <label class="field">Remarks<textarea name="remarks" rows="2" maxlength="2000" placeholder="e.g. RENTAL PERIOD: 16/12/2026 TO 15/01/2027 (1 MONTH)">{{ old('remarks', $l->remarks) }}</textarea></label>
            <div class="form-actions plain">
              <button class="btn" type="submit">Save invoice</button>
            </div>
          </form>
        @elseif (! $l->invoiced)
          <p class="muted">Not invoiced yet.</p>
        @endif
      </div>

      @endif

      @if ($l->invoiced)
        <div class="panel">
          <h2>Payment</h2>
          @if ($l->payment_received)
            <dl class="facts">
              <dt>Received</dt><dd><strong>{{ $d($l->payment_date) }}</strong></dd>
              <dt>By</dt><dd>{{ $l->payment_received_by ?: '–' }}</dd>
              @if ($l->payment_remarks)<dt>Remarks</dt><dd>{{ $l->payment_remarks }}</dd>@endif
            </dl>
          @endif
          @if ($canEdit)
            <form method="post" action="{{ route('accounts.payment', $l->id) }}" class="form" novalidate>
              @csrf
              <div class="field-grid">
                <label class="field">Payment date<input type="date" name="payment_date" value="{{ old('payment_date', ($l->payment_date ?? today())->format('Y-m-d')) }}" required></label>
                <label class="field">Remarks<input name="payment_remarks" value="{{ old('payment_remarks', $l->payment_remarks) }}" autocomplete="off" placeholder="Optional"></label>
              </div>
              <div class="form-actions plain">
                @if ($l->payment_received)<button class="btn ghost" formaction="{{ route('accounts.clear', [$l->id, 'payment']) }}" onclick="return confirm('Clear this payment?')">Clear payment</button>@endif
                <button class="btn" type="submit">{{ $l->payment_received ? 'Save payment' : 'Record payment' }}</button>
              </div>
            </form>
          @elseif (! $l->payment_received)
            <p class="muted">No payment recorded.</p>
          @endif
        </div>

        <div class="panel">
          <h2>Credit note</h2>
          @if ($l->cn_issued)
            <dl class="facts">
              <dt>CN no.</dt><dd><strong>{{ $l->cn_no ?: '–' }}</strong></dd>
              <dt>Date</dt><dd>{{ $d($l->cn_date) }}</dd>
              <dt>Amount</dt><dd>{{ $rm($l->cn_amount) }}</dd>
            </dl>
          @endif
          @if ($canEdit)
            <form method="post" action="{{ route('accounts.cn', $l->id) }}" class="form" novalidate>
              @csrf
              <div class="field-grid">
                <label class="field">CN no.<input name="cn_no" value="{{ old('cn_no', $l->cn_no) }}" required autocomplete="off"></label>
                <label class="field">CN date<input type="date" name="cn_date" value="{{ old('cn_date', ($l->cn_date ?? today())->format('Y-m-d')) }}" required></label>
                <label class="field">Amount (RM)<input type="number" step="0.01" min="0" name="cn_amount" value="{{ old('cn_amount', $l->cn_amount) }}" required></label>
              </div>
              <div class="form-actions plain">
                @if ($l->cn_issued)<button class="btn ghost" formaction="{{ route('accounts.clear', [$l->id, 'cn']) }}" onclick="return confirm('Clear this credit note?')">Clear CN</button>@endif
                <button class="btn" type="submit">{{ $l->cn_issued ? 'Save credit note' : 'Record credit note' }}</button>
              </div>
            </form>
          @elseif (! $l->cn_issued)
            <p class="muted">No credit note.</p>
          @endif
        </div>
      @endif
    </div>
  </div>
@endsection
