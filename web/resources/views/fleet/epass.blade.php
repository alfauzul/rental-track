@extends('layouts.app', ['title' => 'MMHE e-Pass'])

@section('content')
  <x-page-header title="MMHE e-Pass" :sub="$active->count().' active · '.$expired->count().' expired'" :back="route('services')" />
  <div class="section lift">
    <x-flash />
    <div class="epass-two">
      @foreach (['Active' => $active, 'Expired' => $expired] as $label => $machines)
        <section class="panel epass-list" aria-label="{{ $label }}">
          <div class="an-head"><h2>{{ $label }}</h2><span class="chip {{ $label === 'Active' ? 'green' : 'red' }}">{{ $machines->count() }}</span></div>
          <div class="table-wrap flat">
            <table class="jobs">
              <thead><tr>
                <th>Machine</th><th class="wide">Expiry date</th>
                <th class="sorted" aria-sort="ascending"><button type="button" class="sort-h">{{ $label === 'Active' ? 'Days to expiry' : 'Days expired' }}<span class="sort-arrows" aria-hidden="true"><i class="up on"></i><i class="down"></i></span></button></th>
              </tr></thead>
              <tbody>
                @forelse ($machines as $m)
                  <tr data-href="{{ route('fleet.show', $m) }}" data-days="{{ abs($m->epassDays()) }}">
                    <td class="nowrap"><a href="{{ route('fleet.show', $m) }}"><strong>{{ $m->unit_id }}</strong></a>@if ($m->hidden) <span class="chip grey">Inactive</span>@endif<small>{{ $m->model }}</small></td>
                    <td class="wide nowrap">{{ $m->mmhe_epass_expiry->format('j M Y') }}</td>
                    <td class="nowrap"><span class="chip {{ $label === 'Active' ? 'green' : 'red' }}">{{ $m->epassText() }}</span><small class="narrow-only">{{ $m->mmhe_epass_expiry->format('j M Y') }}</small></td>
                  </tr>
                @empty
                  <tr><td colspan="3" class="muted empty">No {{ strtolower($label) }} e-Pass.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </section>
      @endforeach
    </div>
    <p class="muted">To add a machine here or renew its e-Pass, open the machine in <a class="link-inline" href="{{ route('fleet') }}">Fleet</a>, tap Edit, tick "Track MMHE e-Pass" and set the expiry date.</p>
  </div>
  <script>
    document.addEventListener('click', (e) => {
      // Each list sorts by its own day count: click for high to low, click again for low to high.
      const th = e.target.closest('.sort-h')?.closest('th');
      if (th) {
        const dir = th.getAttribute('aria-sort') === 'ascending' ? -1 : 1;
        th.setAttribute('aria-sort', dir > 0 ? 'ascending' : 'descending');
        th.querySelector('.up').classList.toggle('on', dir > 0);
        th.querySelector('.down').classList.toggle('on', dir < 0);
        const body = th.closest('table').tBodies[0];
        body.append(...[...body.rows].sort((x, y) => dir * (x.dataset.days - y.dataset.days)));
        return;
      }
      const row = e.target.closest('tr[data-href]');
      if (row && !e.target.closest('a')) window.location = row.dataset.href;
    });
  </script>
@endsection
