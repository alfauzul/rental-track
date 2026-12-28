@extends('layouts.app', ['title' => 'MMHE '.($job->machine->unit_id ?? $job->number())])
@php
  use App\Models\MmhePaperwork;
  $done = $steps->complete();
@endphp

@section('content')
  <x-page-header :title="$job->machine->unit_id ?? $job->number()" :sub="'MMHE procedure · '.$job->number()" :back="route('mmhe')" />
  <div class="section lift">
    <x-flash />
    <div class="panel mmhe-top">
      <div class="mmhe-main">
        <span class="chip {{ $done ? 'green' : 'orange' }}">{{ $done ? 'Completed' : 'Not completed' }}</span>
        <h2>{{ $job->mmhe_project ?: 'No project name' }}</h2>
        <small>{{ $job->client->name ?? '–' }} · {{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }}</small>
        @can('module', ['rental'])<small><a class="link-inline" href="{{ route('rental.show', $job) }}">Open rental job ›</a></small>@endcan
      </div>
      @if ($done && $canInvoice)
        <a class="btn {{ $toInvoice ? '' : 'ghost' }} mmhe-invoice" href="{{ route('accounts', ['jobs' => 'mmhe', 'job' => $job->id]) }}"><x-icon name="invoice" :size="18" color="currentColor" />{{ $toInvoice ? 'To issue invoice' : 'View invoice' }}</a>
      @elseif ($done && $toInvoice)
        <p class="notice mmhe-invoice">All steps are done. Accounts can issue the invoice.</p>
      @endif
      <x-step-bar :steps="$steps" :waiting="$toInvoice" />
    </div>

    <form method="post" @if ($canEdit) action="{{ route('mmhe.update', $job) }}" @endif class="panel form" id="mmhe-form">
      @csrf @method('PUT')
      <input type="hidden" name="seen" value="{{ $steps->updated_at?->format('Y-m-d H:i:s') }}">
      <h2>Steps</h2>
      <ol class="mmhe-steps">
        @php $open = true; @endphp
        @foreach (MmhePaperwork::STEPS as $key => [$name, $noField, $noLabel])
          @php
            $on = (bool) (session()->hasOldInput() ? old($key) : $steps->{$key}); // An unticked box sends nothing.
            $locked = ! $on && ! $open;
            $open = $on;
          @endphp
          <li @class(['on' => $on, 'locked' => $locked])>
            <label class="check"><input type="checkbox" name="{{ $key }}" value="1" @checked($on) @disabled($locked || ! $canEdit)> <span>{{ $loop->iteration }}. {{ $name }}</span></label>
            @error($key)<small class="err">{{ $message }}</small>@enderror
            @if ($noField)
              <label class="field" @if (! $on) hidden @endif>{{ $noLabel }}
                <input name="{{ $noField }}" value="{{ old($noField, $steps->{$noField}) }}" maxlength="255" autocomplete="off" @readonly(! $canEdit)>
              </label>
            @endif
          </li>
        @endforeach
      </ol>
      @if ($steps->updated_by)<p class="muted" style="margin:0">Last updated by {{ $steps->updated_by }} on {{ $steps->updated_at?->format('j M Y, g:i a') }}</p>@endif
      @if ($canEdit)<div class="form-actions"><a class="btn ghost" href="{{ route('mmhe') }}">Back</a><button class="btn" type="submit">Save</button></div>@endif
    </form>
  </div>
  @if ($canEdit)
    <script>
      (() => {
        // Steps go in order: a step opens once the one before is ticked; unticking one unticks those after it.
        const items = [...document.querySelectorAll('.mmhe-steps li')];
        const box = (li) => li.querySelector('input[type=checkbox]');
        const refresh = () => {
          let open = true;
          items.forEach((li) => {
            const b = box(li), no = li.querySelector('.field');
            if (!open) b.checked = false;
            b.disabled = !open;
            li.classList.toggle('locked', !open);
            li.classList.toggle('on', b.checked);
            if (no) no.hidden = !b.checked;
            open = b.checked;
          });
        };
        items.forEach((li) => box(li).addEventListener('change', (e) => {
          refresh();
          if (e.target.checked) li.querySelector('.field input')?.focus();
        }));
        refresh();
      })();
    </script>
  @endif
@endsection
