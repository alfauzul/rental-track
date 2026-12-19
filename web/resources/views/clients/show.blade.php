@extends('layouts.app', ['title' => $client->name])
@php
  $address = $client->full_address ?: collect([$client->address_line1, $client->address_line2, trim($client->postcode.' '.$client->city), $client->state])->filter()->implode(', ');
@endphp

@section('content')
  <x-page-header :title="$client->name" :sub="trim(($client->customer_type ? $client->customer_type.' · ' : '').($stats->n ?? 0).' rental jobs'.(($stats->first_start ?? null) ? ' since '.\Carbon\Carbon::parse($stats->first_start)->format('M Y') : ''))" :back="route('clients')">
    @can('module', ['rental', 'edit'])<a href="{{ route('rental.create', ['client' => $client->name]) }}" class="btn white ghostish">+ New job</a>@endcan
    @can('module', ['master|rental', 'edit'])<a href="{{ route('clients.edit', $client) }}" class="btn white">Edit</a>@endcan
  </x-page-header>
  <div class="section lift">
    <x-flash />
    <div class="stat-row">
      <div class="panel stat"><small>On rent now</small><strong>{{ (int) ($stats->on_rent ?? 0) }}</strong></div>
      <div class="panel stat"><small>Jobs in total</small><strong>{{ $stats->n ?? 0 }}</strong></div>
      @if ($billed)
        <div class="panel stat"><small>Invoiced (net)</small><strong>RM {{ number_format((float) $billed->total, 2) }}</strong></div>
        <div class="panel stat"><small>Not paid yet</small><strong>RM {{ number_format((float) $billed->unpaid, 2) }}</strong></div>
      @endif
    </div>

    <div class="grid-2">
      <div class="panel">
        <h2>Contact</h2>
        <dl class="facts">
          <dt>Person in charge</dt><dd>{{ $client->pic_name ?? '–' }}</dd>
          <dt>Phone</dt><dd>@if ($client->phone)<a class="link-inline" href="tel:{{ preg_replace('/[^0-9+]/', '', $client->phone) }}">{{ $client->phone }}</a>@else – @endif</dd>
          <dt>Email</dt><dd>@if ($client->email)<a class="link-inline" href="mailto:{{ $client->email }}">{{ $client->email }}</a>@else – @endif</dd>
          <dt>Address</dt><dd>{{ $address ?: '–' }}</dd>
        </dl>
        <x-contact-links :phone="$client->phone" :email="$client->email" :address="$address" />
      </div>
      <div class="panel">
        <h2>Account</h2>
        <dl class="facts">
          <dt>Customer type</dt><dd>{{ $client->customer_type ?? '–' }}</dd>
          <dt>Sales PIC</dt><dd>{{ $client->sales_pic ?? '–' }}</dd>
          <dt>Payment term</dt><dd>{{ $client->payment_term_days !== null ? $client->payment_term_days.' days' : '–' }}</dd>
          <dt>Notes</dt><dd style="white-space:pre-line">{{ $client->notes ?: '–' }}</dd>
        </dl>
      </div>
    </div>

    <h2 class="list-title">Rental jobs</h2>
    @include('rental._table', ['jobs' => $jobs, 'showEnded' => true, 'empty' => 'No rental jobs with this client yet.'])
    <x-pager :p="$jobs" />
  </div>
@endsection
