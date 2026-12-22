{{-- What was recorded, newest first; nothing here can be changed --}}
<div class="text-sm">
    <ol class="space-y-3">
        @foreach ($entries as $entry)
            <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <p class="font-medium text-gray-950 dark:text-white">{{ $entry['title'] }}</p>
                @foreach ($entry['lines'] as $line)
                    <p class="mt-1 break-words text-gray-700 dark:text-gray-200">{{ $line }}</p>
                @endforeach
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $entry['by'] }}</p>
            </li>
        @endforeach
    </ol>
</div>
