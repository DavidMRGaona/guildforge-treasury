{{-- How the ZIP with the vouchers of a grant is. It asks again only while it is being prepared. Its own
     styles, since the panel's theme only compiles the classes the core uses --}}
<div class="treasury-archive text-sm" @if ($isPending) wire:poll.5s @endif>
    <style>
        .treasury-archive { display: grid; gap: 0.75rem; overflow-wrap: anywhere; }
        .treasury-archive .files { font-weight: 600; font-size: 1rem; }
        .treasury-archive .detail { opacity: 0.8; }
        .treasury-archive ul { display: grid; gap: 0.25rem; padding-inline-start: 1.25rem; list-style: disc; }
        .treasury-archive li a { text-decoration: underline; }
        .treasury-archive .error { color: var(--danger-600); }
        .dark .treasury-archive .error { color: var(--danger-400); }
    </style>
    <p class="detail">{{ __('treasury::messages.grants.vouchers.explanation') }}</p>
    <p class="files">{{ $files }}</p>
    @if ($missing !== [])
        <p>{{ implode(' ', $missing) }}</p>
    @endif
    @if ($tooBig !== null)
        <p class="error">{{ $tooBig }}</p>
    @endif
    {{-- Always there, so what changes in it is read out --}}
    <div role="status">
        @if ($isPending)
            <p>{{ __('treasury::messages.grants.vouchers.preparing') }}</p>
        @elseif ($isReady)
            <p>{{ __('treasury::messages.grants.vouchers.ready', ['until' => $until]) }}</p>
            <p class="detail">{{ __('treasury::messages.grants.vouchers.deleted_if_changed') }}</p>
        @elseif ($failure !== null)
            <p class="error">{{ $failure }}</p>
        @endif
    </div>
    @if ($unreadable !== [])
        <ul>
            @foreach ($unreadable as $voucher)
                <li><a href="{{ $voucher['url'] }}">{{ $voucher['text'] }}</a></li>
            @endforeach
        </ul>
        <p class="detail">{{ __('treasury::messages.grants.vouchers.unreadable_help') }}</p>
    @endif
    @if ($isReady)
        <div>
            <x-filament::button tag="a" :href="$url" icon="heroicon-o-arrow-down-tray">
                {{ __('treasury::messages.grants.vouchers.download') }}
            </x-filament::button>
        </div>
    @endif
</div>
