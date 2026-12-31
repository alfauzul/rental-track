@extends('layouts.app', ['title' => 'Settings'])
@php
  use App\Support\EmailNotices;
  $sent = is_array(old('e'));
  $who = fn (string $g) => match (true) {
      in_array($g, ['approver', 'requester', 'none'], true) => '',
      $names[$g] === [] => 'Nobody right now.',
      count($names[$g]) > 6 => 'Now: '.implode(', ', array_slice($names[$g], 0, 5)).' and '.(count($names[$g]) - 5).' more.',
      default => 'Now: '.implode(', ', $names[$g]).'.',
  };
@endphp

@section('content')
  <x-settings-head />
  <div class="section">
    <form method="post" action="{{ route('settings.emails.update') }}" class="panel form" id="emails" novalidate>
      @csrf
      {{-- First submit button in the form, so Enter saves instead of sending a test. --}}
      <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
      <x-flash />
      <div>
        <h2>Email notifications</h2>
        <p class="muted" style="margin:4px 0 0">Tick the emails the app should send. Tap one to choose who gets it. Alerts in the app and on phones are not changed here.</p>
      </div>
      @foreach ($kinds as $heading => $list)
        <section class="mail-group">
          <h3>{{ $heading }}</h3>
          @foreach ($list as $kind => [, $name, $when, $groups])
            @php
              $on = $sent ? (bool) old("e.$kind.on") : EmailNotices::enabled($kind);
              $group = old("e.$kind.default", EmailNotices::defaultGroup($kind));
              $to = $sent ? (string) old("e.$kind.to") : implode('; ', EmailNotices::extras($kind));
              $bad = $errors->has("e.$kind.to");
            @endphp
            <div class="mail-row" data-mail>
              <input type="checkbox" name="e[{{ $kind }}][on]" value="1" @checked($on) aria-label="Send: {{ $name }}">
              <details @if ($bad) open @endif>
                <summary><span><strong>{{ $name }}</strong><small data-mail-sum>{{ EmailNotices::GROUPS[$group] ?? '' }}</small></span><span class="chev"><x-icon name="chev" :size="18" /></span></summary>
                <div class="mail-body">
                  <p class="muted">{{ $when }}</p>
                  <label class="field">Default recipient
                    <select name="e[{{ $kind }}][default]" data-mail-group>
                      @foreach ($groups as $g)
                        <option value="{{ $g }}" data-who="{{ $who($g) }}" @selected($g === $group)>{{ EmailNotices::GROUPS[$g] }}</option>
                      @endforeach
                    </select>
                    <small class="hint" data-mail-who>{{ $who($group) }}</small>
                  </label>
                  <label class="field">More recipients
                    <textarea name="e[{{ $kind }}][to]" rows="2" data-mail-to placeholder="name@equip-inc.com; other@equip-inc.com">{{ $to }}</textarea>
                    <small class="hint" data-mail-hint>Separate several addresses with ";".</small>
                  </label>
                  @if (EmailNotices::needsAccounts($kind))<p class="muted">Colleagues without Accounts access do not get this email, even if they are added here.</p>@endif
                  @if ($heading === 'HR')<p class="muted">Added people get a copy without the link. For private leave such as medical, the copy says only "leave".</p>@endif
                  <div><button class="btn ghost small" type="submit" formaction="{{ route('settings.emails.test', $kind) }}">Send a test to me</button></div>
                </div>
              </details>
            </div>
          @endforeach
        </section>
      @endforeach
      <section class="mail-group">
        <h3>Sign-in</h3>
        <div class="mail-row"><input type="checkbox" checked disabled aria-label="Set or reset password, always on">
          <div class="mail-fixed"><strong>Set or reset password</strong><small>Always on, to the person who asks for it. Without it nobody could get back in.</small></div></div>
      </section>
      <p class="muted" style="margin:0;font-size:13px">People reached by a default recipient can switch a kind off for themselves in Profile › Notifications, except To invoice and the monthly invoice summary. The 8 AM emails need the scheduled task on the server.</p>
      <div class="form-actions"><button class="btn" type="submit">Save</button></div>
    </form>
    <datalist id="mail-staff">
      @foreach ($staff as $email => $name)<option value="{{ $email }}">{{ $name }}</option>@endforeach
    </datalist>
  </div>
  <script>
    // Each "More recipients" box becomes a list of names with a remove button. The box itself stays as what is sent.
    (function () {
      var names = @json($staff);
      function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; }
      document.querySelectorAll('[data-mail]').forEach(function (row) {
        var box = row.querySelector('[data-mail-to]'), group = row.querySelector('[data-mail-group]'), field = box.closest('label');
        var div = el('div', 'field'), chips = el('div', 'chips'), add = el('div', 'mail-add'), input = el('input'), btn = el('button', 'btn ghost small', 'Add');
        var hint = row.querySelector('[data-mail-hint]');
        hint.textContent = 'Pick a colleague from the list, or type any email address.';
        input.type = 'email'; input.setAttribute('list', 'mail-staff'); input.placeholder = 'Name or email'; input.autocomplete = 'off';
        input.setAttribute('aria-label', 'Add a recipient'); btn.type = 'button';
        add.append(input, btn);
        div.append(el('span', '', 'More recipients'), chips, add, hint);
        box.hidden = true; field.replaceWith(div); div.append(box);
        function list() { return box.value.split(/[;,]/).map(function (s) { return s.trim().toLowerCase(); }).filter(function (s, i, a) { return s && a.indexOf(s) === i; }); }
        function draw() {
          var all = list(), n = all.length;
          chips.replaceChildren.apply(chips, all.map(function (mail) {
            var c = el('span', 'chip', names[mail] || mail), x = el('button', '', '×');
            c.title = mail; x.type = 'button'; x.setAttribute('aria-label', 'Remove ' + (names[mail] || mail));
            x.addEventListener('click', function () { box.value = list().filter(function (m) { return m !== mail; }).join('; '); draw(); input.focus(); });
            c.append(x); return c;
          }));
          var o = group.selectedOptions[0];
          row.querySelector('[data-mail-who]').textContent = o.dataset.who;
          var added = n > 2 ? n + ' added people' : all.map(function (m) { return names[m] || m; }).join(' and ');
          row.querySelector('[data-mail-sum]').textContent = o.value === 'none' ? (added || 'No recipients yet') : o.text + (added ? ', and ' + added : '');
        }
        function take() {
          var v = input.value.trim().toLowerCase();
          if (!v) return true;
          // A name typed in full, or the only one that matches, works too.
          if (v.indexOf('@') < 0) {
            var hit = Object.keys(names).filter(function (m) { return names[m].toLowerCase() === v; });
            if (!hit.length) hit = Object.keys(names).filter(function (m) { return names[m].toLowerCase().indexOf(v) >= 0; });
            v = hit.length === 1 ? hit[0] : '';
          }
          if (!/^[^\s@;,]+@[^\s@;,]+\.[^\s@;,]+$/.test(v)) { hint.textContent = 'Not found. Pick a name from the list, or type a full email address.'; return false; }
          hint.textContent = ''; box.value = list().concat(v).join('; '); input.value = ''; draw(); return true;
        }
        btn.addEventListener('click', function () { take(); input.focus(); });
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); take(); } });
        input.addEventListener('input', function () { if (names[input.value.trim().toLowerCase()]) take(); });
        group.addEventListener('change', draw);
        row.mailTake = function () { if (take()) return true; row.querySelector('details').open = true; input.focus(); return false; };
        draw();
      });
      // An address typed but not added yet is added before saving.
      document.getElementById('emails').addEventListener('submit', function (e) {
        var bad = Array.prototype.filter.call(document.querySelectorAll('[data-mail]'), function (r) { return !r.mailTake(); });
        if (bad.length) e.preventDefault();
      });
    })();
  </script>
@endsection
