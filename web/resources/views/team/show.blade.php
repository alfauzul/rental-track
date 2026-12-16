@extends('layouts.app', ['title' => 'Team access'])

@section('content')
  <x-person-header :person="$person" :back="route('team')" title="Team access" />
  <div class="section" style="margin-top:-40px">
    <x-access-form :person="$person" :levels="$levels" :defaults="$defaults" :can-edit="true" />
  </div>
@endsection
