@props(['machine'])
@php $state = $machine?->pmaState(); @endphp
@if ($state)
  <span class="pma-flag {{ $state }}" title="PMA {{ $state === 'expired' ? 'expired' : 'near expiry' }}: {{ $machine->pma_expiry->format('j M Y') }}" aria-label="PMA {{ $state === 'expired' ? 'expired' : 'near expiry' }}">{{ $state === 'expired' ? '✕' : '⚠' }}</span>
@endif
