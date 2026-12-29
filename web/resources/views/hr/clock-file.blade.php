{{-- Upload of the attendance clock's Excel report (update-152). --}}
@extends('layouts.app', ['title' => 'Upload attendance'])

@section('content')
  @php
    $day = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M Y');
    $why = ['unknown' => 'No staff member with this full name', 'twice' => 'More than one staff member has this full name', 'no_timesheet' => 'Does not submit timesheets'];
  @endphp
  <x-page-header title="Upload attendance" :back="$back" />
  <div class="section">
    <div class="panel form">
      <x-flash />
      <div>
        <h2 style="margin:0">Attendance clock file</h2>
        <p class="muted" style="margin:4px 0 0">Export the Timecard Report from the attendance clock as Excel and upload it here. Clock in, clock out and duration then show in each person's timesheet.
          You can upload the same days again: the newest file replaces them.</p>
      </div>
      <form method="post" action="{{ route('clock-file.store') }}" enctype="multipart/form-data" class="form" style="padding:0">
        @csrf
        <label class="field">Excel file (.xlsx)
          <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required style="padding:11px 14px"></label>
        <div style="margin-top:12px"><button class="btn" type="submit">Upload</button></div>
      </form>
    </div>

    @if ($last)
      <div class="panel form" style="margin-top:16px">
        <div>
          <h2 style="margin:0">Last upload</h2>
          <p class="muted" style="margin:4px 0 0">{{ $day($last->from_date) }} to {{ $day($last->to_date) }}, uploaded by {{ $last->uploaded_by }} on {{ \Illuminate\Support\Carbon::parse($last->uploaded_at)->format('j M Y, g:i A') }}</p>
        </div>
        <div>
          <strong>Matched to a timesheet ({{ count($result['matched']) }})</strong>
          @forelse ($result['matched'] as $m)
            <div class="depot-row"><div>{{ $m['name'] }}<small>{{ $m['days'] }} {{ Str::plural('day', $m['days']) }} with attendance{{ $m['none'] ? ', '.$m['none'].' without' : '' }}</small></div></div>
          @empty
            <p class="notice warn" style="margin-top:8px">No name in the file is the same as the full name of someone who submits timesheets.</p>
          @endforelse
        </div>
        @if ($result['missing'])
          <div>
            <strong>Submit timesheets, but not in the file ({{ count($result['missing']) }})</strong>
            <p class="muted" style="margin:4px 0 0">Their timesheets show "No attendance record". If the clock spells a name differently, an admin can change the full name in the staff list to the one on the clock. Then upload the file again.</p>
            @foreach ($result['missing'] as $n)<div class="depot-row"><div>{{ $n }}</div></div>@endforeach
          </div>
        @endif
        @if ($result['other'])
          <div>
            <strong>In the file, but not used ({{ count($result['other']) }})</strong>
            @foreach ($result['other'] as $o)<div class="depot-row"><div>{{ $o['name'] }}<small>{{ $why[$o['why']] ?? '' }}</small></div></div>@endforeach
          </div>
        @endif
      </div>
      @if ($uploads->count() > 1)
        <div class="panel form" style="margin-top:16px">
          <div>
            <h2 style="margin:0">Earlier uploads</h2>
            @foreach ($uploads->skip(1) as $u)
              <div class="depot-row"><div>{{ $day($u->from_date) }} to {{ $day($u->to_date) }}<small>{{ $u->uploaded_by }}, {{ \Illuminate\Support\Carbon::parse($u->uploaded_at)->format('j M Y, g:i A') }}</small></div></div>
            @endforeach
          </div>
        </div>
      @endif
    @endif
  </div>
@endsection
