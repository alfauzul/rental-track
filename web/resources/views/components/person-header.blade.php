@props(['person', 'back', 'title'])
<header class="header" style="padding-bottom:64px">
  <div class="header-row" style="justify-content:flex-start">
    <a href="{{ $back }}" aria-label="Back" class="icon-btn"><x-icon name="back_arrow" :size="22" color="#fff" /></a>
    <strong style="font-size:20px">{{ $title }}</strong>
  </div>
  <div class="header-row" style="justify-content:flex-start;gap:14px;padding:0 8px">
    <span class="avatar avatar-lg">{{ $person->initials() }}</span>
    <div>
      <strong style="font-size:18px">{{ $person->name }}</strong>
      <div style="font-size:13px;color:var(--header-sub)">{{ $person->email }}</div>
    </div>
  </div>
</header>
