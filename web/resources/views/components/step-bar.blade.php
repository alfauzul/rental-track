@props(['steps', 'waiting' => false])
{{-- MMHE steps: "4 of 5 steps" over a straight bar (zul 23 Dec, update-76). All done: orange while the invoice is still
     to issue ($waiting), green once it is issued. --}}
@php $total = count($steps::STEPS); $done = $steps->doneCount(); $full = $done === $total; @endphp
<div class="step-bar">
  <span>{{ $done }} of {{ $total }} steps</span>
  <div @class(['bar', 'waiting' => $full && $waiting, 'full' => $full && ! $waiting]) role="img" aria-label="{{ $done }} of {{ $total }} steps done{{ $full ? ($waiting ? ', invoice to issue' : ', nothing left to invoice') : ', next: '.$steps->nextStep() }}" title="{{ $full ? ($waiting ? 'To issue invoice' : 'Completed') : 'Next: '.$steps->nextStep() }}"><i style="width: {{ $steps->percent() }}%"></i></div>
</div>
