{{-- Fields of one visit to a service call or one attendance to a workshop task. $visit = null for a new one; $old = whether this form's input came back with errors. --}}
@php $f = fn ($k, $d) => $old ? old($k, $d) : $d; @endphp
<div class="field-grid">
  <label class="field">Date and time<input type="datetime-local" name="visited_at" value="{{ $f('visited_at', ($visit->visited_at ?? now())->format('Y-m-d\TH:i')) }}" required></label>
  <label class="field">Attended by<input name="attended_by" list="staff" value="{{ $f('attended_by', $visit ? $visit->attended_by : auth()->user()->name) }}" required></label>
</div>
<label class="field">What was done<textarea name="work_done" rows="3" placeholder="What was found and done. You can also add this later.">{{ $f('work_done', \App\Support\Money::text($visit?->work_done)) }}</textarea></label>
@if ($visit?->isImported())
  <x-helpers-pick :team="$team" :picked="$old ? old('helpers', []) : ($visit->helpers ?? [])">This visit is from before timesheets were linked, so nothing is added to them.</x-helpers-pick>
@else
  <x-helpers-pick :team="$team" :picked="$old ? old('helpers', []) : ($visit?->helpers ?? [])" />
@endif
