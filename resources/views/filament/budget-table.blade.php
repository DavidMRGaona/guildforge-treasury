{{-- Amounts by category, with their totals: a budget, or what was expected against what there has been.
     Its own styles, since the panel's theme only compiles the classes the core uses --}}
<div class="treasury-budget text-sm" style="overflow-wrap: anywhere">
    <style>
        .treasury-budget table { width: 100%; border-collapse: collapse; }
        .treasury-budget th, .treasury-budget td { padding: 0.5rem 0 0.5rem 0.75rem; text-align: end; vertical-align: top; font-variant-numeric: tabular-nums; }
        .treasury-budget td, .treasury-budget thead th { white-space: nowrap; }
        .treasury-budget th:first-child { padding-inline-start: 0; text-align: start; white-space: normal; font-weight: inherit; }
        .treasury-budget thead th, .treasury-budget thead th:first-child { font-weight: 600; }
        .treasury-budget tr { border-bottom: 1px solid color-mix(in srgb, currentColor 12%, transparent); }
        .treasury-budget .is-total th:first-child, .treasury-budget .is-total td { font-weight: 600; }
        .treasury-budget .note { display: block; opacity: 0.7; font-size: 0.75rem; line-height: 1.25rem; font-weight: 400; }
        .treasury-budget .bad { color: var(--danger-600); }
        .treasury-budget .good { color: var(--success-600); }
        .dark .treasury-budget .bad { color: var(--danger-400); }
        .dark .treasury-budget .good { color: var(--success-400); }
        @media (max-width: 639.98px) { .treasury-budget .from-sm { display: none; } }
        @media (max-width: 1279.98px) { .treasury-budget .from-xl { display: none; } }
        @media (min-width: 640px) { .treasury-budget .below-sm { display: none; } }
        @media (min-width: 1280px) { .treasury-budget .below-xl { display: none; } }
    </style>
    <table>
        <thead>
            <tr>
                <th scope="col">{{ $table['name'] ?? __('treasury::messages.budgets.table.category') }}</th>
                @foreach ($table['columns'] as $column)
                    <th scope="col" class="{{ $column['class'] }}">{{ $column['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($table['rows'] as $row)
                <tr @class(['is-total' => $row['isTotal']])>
                    <th scope="row">
                        {{ $row['name'] }}
                        @foreach ($row['notes'] as $note)
                            <span class="note {{ $note['class'] }}">{{ $note['text'] }}</span>
                        @endforeach
                    </th>
                    @foreach ($row['cells'] as $index => $cell)
                        <td class="{{ $table['columns'][$index]['class'] }}"><span class="{{ $cell['class'] }}">{{ $cell['text'] }}</span></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
