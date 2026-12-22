{{-- Every version approved or fixed, the newest first: the one in force unfolded. Nothing here can be changed --}}
<div class="space-y-3 text-sm">
    @foreach ($versions as $version)
        <details class="rounded-lg border border-gray-200 p-3 dark:border-white/10" @if ($loop->first) open @endif>
            <summary class="font-medium text-gray-950 dark:text-white" style="cursor: pointer">{{ $version['title'] }}</summary>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $version['by'] }}</p>
            <div class="mt-1 text-gray-700 dark:text-gray-200">
                @include('treasury::filament.budget-table', ['table' => $version['table']])
            </div>
        </details>
    @endforeach
</div>
