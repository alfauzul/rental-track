@props(['job' => null, 'jobs' => []])
@if ($job)
  <div class="ro-one"><span class="lbl">Rental job</span>
    <div class="ro-val"><a href="{{ route('rental.show', $job) }}">{{ $job->number() }}</a> · {{ $job->client?->name }} · {{ $job->machine?->unit_id }}</div>
    <input type="hidden" name="job" value="{{ $job->number() }}">
  </div>
@else
  <label class="field"><span><i class="req">*</i> Rental job</span>
    <input name="job" value="{{ old('job') }}" list="job-list" required autocomplete="off" placeholder="Type the job no., client or unit, e.g. RJ-03358">
    <datalist id="job-list">@foreach ($jobs as $j)<option value="{{ $j->number() }}">{{ $j->client?->name }} · {{ $j->machine?->unit_id }} · {{ \App\Models\RentalJob::day($j->start_date) }} – {{ $j->end_date ? \App\Models\RentalJob::day($j->end_date) : '' }}</option>@endforeach</datalist>
    @error('job')<small class="err">{{ $message }}</small>@enderror
  </label>
@endif
