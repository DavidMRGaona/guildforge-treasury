{{-- Opened in a tab of its own, out of the panel: only what happened. The layout of the sheets to print is
     for sheets --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('treasury::messages.vouchers.unavailable_title') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-content: center; padding: 1.5rem; font: 1rem/1.5 system-ui, sans-serif; text-align: center; }
        h1 { font-size: 1.25rem; margin: 0 0 0.5rem; }
        p { margin: 0; max-width: 30rem; }
    </style>
</head>
<body>
    <main>
        <h1>{{ __('treasury::messages.vouchers.unavailable_title') }}</h1>
        <p>{{ __('treasury::messages.vouchers.unavailable') }}</p>
    </main>
</body>
</html>
