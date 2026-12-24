{{-- What was recorded, newest first; nothing here can be changed. Inline styles where the panel's theme has no class --}}
<div class="text-sm" style="overflow-wrap: anywhere">
    <ol class="space-y-3">
        @forelse ($entries as $entry)
            <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <p class="font-medium text-gray-950 dark:text-white">{{ $entry['title'] }}</p>
                @foreach ($entry['lines'] as $line)
                    @if ($line['whole'] === null)
                        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ $line['text'] }}</p>
                    @else
                        <details class="mt-1 text-gray-700 dark:text-gray-200">
                            <summary style="cursor: pointer">{{ $line['text'] }}</summary>
                            <dl class="mt-1" style="padding-inline-start: 1rem">
                                @foreach ($line['whole'] as $when => $text)
                                    <dt class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('treasury::messages.history.'.$when) }}</dt>
                                    <dd>{{ $text }}</dd>
                                @endforeach
                            </dl>
                        </details>
                    @endif
                @endforeach
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $entry['by'] }}</p>
            </li>
        @empty
            <li class="text-gray-700 dark:text-gray-200">{{ __('treasury::messages.history.empty') }}</li>
        @endforelse
    </ol>
</div>
