{{-- What importing a bank statement does. Its own styles, since the panel's theme only compiles the
     classes the core uses --}}
<div class="treasury-statement text-sm" style="overflow-wrap: anywhere">
    <style>
        .treasury-statement { display: grid; gap: 0.75rem; }
        .treasury-statement .new { font-weight: 600; font-size: 1rem; }
        .treasury-statement ul { display: grid; gap: 0.25rem; padding-inline-start: 1.25rem; list-style: disc; }
        .treasury-statement .warning { color: var(--warning-700); }
        .treasury-statement .error { color: var(--danger-600); }
        .dark .treasury-statement .warning { color: var(--warning-400); }
        .dark .treasury-statement .error { color: var(--danger-400); }
    </style>
    @if ($error !== null)
        <p class="error" role="alert">{{ $error }}</p>
    @elseif ($preview !== null)
        <div>
            <p class="new">{{ $preview['new'] }}</p>
            <p>{{ $preview['period'] }}</p>
        </div>
        @if ($preview['warnings'] !== [])
            <ul class="warning">
                @foreach ($preview['warnings'] as $warning)
                    <li>{{ $warning }}</li>
                @endforeach
            </ul>
        @endif
        @if ($preview['details'] !== [])
            <ul>
                @foreach ($preview['details'] as $detail)
                    <li>{{ $detail }}</li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
