@props(['person', 'levels', 'defaults', 'canEdit'])
@php use App\Support\Access; @endphp
<form method="post" action="{{ $canEdit ? route('team.access', $person) : '#' }}" class="panel" data-access-form data-defaults='@json(array_map(fn ($d) => array_diff_key($d, array_flip(Access::BY_HAND)), $defaults))'>
  @csrf
  <input type="hidden" name="role" value="{{ $person->role }}">
  <div>
    <h2 style="margin:0">Access level</h2>
    <p class="muted" style="margin:4px 0 0">{{ $canEdit ? 'Pick a role to fill in its defaults (Settings > Access level), then adjust any module. HR Admin is not part of a role: set it yourself for each person.' : 'Only admins can change this.' }}</p>
  </div>
  @if (session('saved'))<p class="notice">Access saved.</p>@endif
  @if (session('notInHr'))<p class="notice warn">{{ $person->name }} is not in HR, so HR Admin does not show for them yet. An HR admin can tick "In HR" for them in HR Admin &gt; Staff.</p>@endif
  @if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
  <div class="pills" role="radiogroup" aria-label="Role">
    @foreach (Access::ROLES as $role => $label)
      <button type="button" role="radio" data-role="{{ $role }}" aria-checked="{{ $role === $person->role ? 'true' : 'false' }}"
        @class(['pill', 'on' => $role === $person->role]) @disabled(! $canEdit)>{{ $label }}</button>
    @endforeach
  </div>
  <div>
    @foreach (Access::MODULES as $key => $m)
      <div class="row">
        <div><strong style="font-size:14px">{{ $m['name'] }}</strong><small>{{ $m['hint'] }}</small></div>
        <div class="seg" role="radiogroup" aria-label="{{ $m['name'] }}">
          @foreach (Access::LEVELS as $level => $levelLabel)
            <label><input type="radio" name="m[{{ $key }}]" value="{{ $level }}" @checked(($levels[$key] ?? 'none') === $level) @disabled(! $canEdit)><span>{{ $levelLabel }}</span></label>
          @endforeach
        </div>
      </div>
    @endforeach
  </div>
  @if ($canEdit)
    <button class="btn" type="submit">Save access</button>
  @endif
</form>
@if ($canEdit)
<script>
  // Picking a role fills in that role's default levels; the person can then adjust single modules.
  document.querySelectorAll('[data-access-form]').forEach(function (form) {
    var defaults = JSON.parse(form.dataset.defaults);
    form.querySelectorAll('[data-role]').forEach(function (pill) {
      pill.addEventListener('click', function () {
        var role = pill.dataset.role;
        form.querySelector('input[name=role]').value = role;
        form.querySelectorAll('[data-role]').forEach(function (p) {
          p.classList.toggle('on', p === pill);
          p.setAttribute('aria-checked', p === pill ? 'true' : 'false');
        });
        Object.keys(defaults[role]).forEach(function (mod) {
          var input = form.querySelector('input[name="m[' + mod + ']"][value="' + defaults[role][mod] + '"]');
          if (input) input.checked = true;
        });
      });
    });
  });
</script>
@endif
