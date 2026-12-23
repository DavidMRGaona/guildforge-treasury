{{-- What is told about a grant, each with the entries it is about. Its own styles, since the panel's theme
     only compiles the classes the core uses --}}
<div class="treasury-notices text-sm">
    <style>
        .treasury-notices > ul { display: grid; gap: 1rem; overflow-wrap: anywhere; }
        .treasury-notices .title { font-weight: 600; }
        .treasury-notices .detail { opacity: 0.8; }
        .treasury-notices li ul { margin-top: 0.25rem; padding-inline-start: 1.25rem; list-style: disc; }
        .treasury-notices a { text-decoration: underline; }
    </style>
    <ul>
    @foreach ($notices as $notice)
        <li>
            <p class="title">{{ $notice['title'] }}</p>
            <p class="detail">{{ $notice['text'] }}</p>
            @if ($notice['entries'] !== [])
                <ul>
                    @foreach ($notice['entries'] as $entry)
                        <li><a href="{{ $entry['url'] }}">{{ $entry['text'] }}</a></li>
                    @endforeach
                    @if ($notice['more'] !== null)
                        <li>{{ $notice['more'] }}</li>
                    @endif
                </ul>
            @endif
        </li>
    @endforeach
</ul>
</div>
