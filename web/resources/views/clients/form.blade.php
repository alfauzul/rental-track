@extends('layouts.app', ['title' => $c->exists ? 'Edit '.$c->name : 'Add client'])
@php
  $v = fn ($f) => old($f, $c->{$f});
  $err = fn ($f) => $errors->first($f);
  $states = ['Johor', 'Kedah', 'Kelantan', 'Kuala Lumpur', 'Labuan', 'Melaka', 'Negeri Sembilan', 'Pahang', 'Penang', 'Perak', 'Perlis', 'Putrajaya', 'Sabah', 'Sarawak', 'Selangor', 'Terengganu'];
@endphp

@section('content')
  <x-page-header :title="$c->exists ? 'Edit client' : 'Add client'" :sub="$c->exists ? $c->name : null" :back="$c->exists ? route('clients.show', $c) : route('clients')" />
  <div class="section lift">
    <form method="post" action="{{ $c->exists ? route('clients.update', $c) : route('clients.store') }}" class="panel form" novalidate>
      @csrf @if ($c->exists) @method('PUT') @endif
      <x-flash />

      <h2>Company</h2>
      <div class="field-grid">
        <label class="field span-2">Client name<input name="name" value="{{ $v('name') }}" required autocomplete="off" placeholder="e.g. ABC CONSTRUCTION SDN BHD">@if ($err('name'))<small class="err">{{ $err('name') }}</small>@endif</label>
        <label class="field">Customer type<input name="customer_type" list="types" value="{{ $v('customer_type') }}" autocomplete="off" placeholder="e.g. End User"><datalist id="types">@foreach ($types as $t)<option value="{{ $t }}">@endforeach</datalist></label>
        <label class="field">Sales PIC<input name="sales_pic" list="sales" value="{{ $v('sales_pic') }}" autocomplete="off"><datalist id="sales">@foreach ($salesPics as $s)<option value="{{ $s }}">@endforeach</datalist></label>
        <label class="field">Payment term (days)<input type="number" name="payment_term_days" value="{{ $v('payment_term_days') }}" min="0" max="365" inputmode="numeric" placeholder="e.g. 30">@if ($err('payment_term_days'))<small class="err">{{ $err('payment_term_days') }}</small>@endif</label>
      </div>

      <h2>Contact person</h2>
      <div class="field-grid">
        <label class="field">Name<input name="pic_name" value="{{ $v('pic_name') }}" autocomplete="off"></label>
        <label class="field">Phone<input type="tel" name="phone" value="{{ $v('phone') }}" autocomplete="off" placeholder="e.g. 012-345 6789"></label>
        <label class="field">Email<input type="email" name="email" value="{{ $v('email') }}" autocomplete="off" inputmode="email">@if ($err('email'))<small class="err">{{ $err('email') }}</small>@endif</label>
      </div>

      <h2>Address</h2>
      @if ($c->exists && $c->full_address && ! $c->address_line1)
        <p class="muted" style="margin:0">Address from Glide: {{ $c->full_address }}. Fill in the lines below to replace it.</p>
      @endif
      <div class="field-grid">
        <label class="field span-2">Address line 1<input name="address_line1" value="{{ $v('address_line1') }}" autocomplete="off"></label>
        <label class="field span-2">Address line 2<input name="address_line2" value="{{ $v('address_line2') }}" autocomplete="off"></label>
        <label class="field">Postcode<input name="postcode" value="{{ $v('postcode') }}" inputmode="numeric" autocomplete="off"></label>
        <label class="field">City<input name="city" value="{{ $v('city') }}" autocomplete="off"></label>
        <label class="field">State<input name="state" list="states" value="{{ $v('state') }}" autocomplete="off"><datalist id="states">@foreach ($states as $s)<option value="{{ $s }}">@endforeach</datalist></label>
      </div>

      <h2>Notes</h2>
      <label class="field"><textarea name="notes" rows="3" placeholder="Anything the team should know: site rules, billing contact, etc.">{{ $v('notes') }}</textarea></label>

      <div class="form-actions">
        <a class="btn ghost" href="{{ $c->exists ? route('clients.show', $c) : route('clients') }}">Cancel</a>
        <button class="btn" type="submit">{{ $c->exists ? 'Save changes' : 'Add client' }}</button>
      </div>
    </form>
    @if ($c->exists)
      <form method="post" action="{{ route('clients.destroy', $c) }}" class="panel danger-zone" onsubmit="return confirm('Delete {{ addslashes($c->name) }}?')">
        @csrf @method('DELETE')
        <div><strong>Delete client</strong><p class="muted" style="margin:2px 0 0">Only a client with no rental jobs can be deleted.</p></div>
        <button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Delete</button>
      </form>
    @endif
  </div>
@endsection
