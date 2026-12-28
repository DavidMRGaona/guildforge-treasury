{{-- A sheet to print, without the panel around it: light whatever the panel's scheme, A4 upright --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title ?? '' }}</title>
    <style>
        @page { size: A4 portrait; margin: 16mm 14mm; }

        @isset($running)
            /* What is said at the foot of every page, where the browser knows how: a page may get lost */
            @@page {
                @@bottom-left { content: {!! \Modules\Treasury\Filament\Support\CssString::quoted($running) !!}; font: 8pt system-ui, sans-serif; color: #44403c; }
                @@bottom-right { content: {!! \Modules\Treasury\Filament\Support\CssString::quoted((string) __('treasury::messages.print.page')) !!} " " counter(page) " / " counter(pages); font: 8pt system-ui, sans-serif; color: #44403c; }
            }
        @endisset

        :root { color-scheme: light; }

        * { box-sizing: border-box; }

        html, body { margin: 0; padding: 0; }

        body {
            background: #e7e5e4;
            color: #1c1917;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 14px;
            line-height: 1.45;
        }

        .impersonation {
            margin: 0;
            padding: 10px 16px;
            background: #b45309;
            color: #ffffff;
            font-weight: 600;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: #ffffff;
            border-bottom: 1px solid #d6d3d1;
        }

        .toolbar p { margin: 0; color: #57534e; max-width: 60ch; }

        .toolbar nav { display: flex; flex-wrap: wrap; gap: 8px; }

        .toolbar a, .toolbar button {
            display: inline-flex;
            align-items: center;
            min-height: 40px;
            padding: 0 14px;
            border: 1px solid #a8a29e;
            border-radius: 8px;
            background: #ffffff;
            color: #1c1917;
            font: inherit;
            text-decoration: none;
            cursor: pointer;
        }

        .toolbar button.print { background: #1c1917; border-color: #1c1917; color: #ffffff; font-weight: 600; }

        .toolbar a:focus-visible, .toolbar button:focus-visible, .scroll:focus-visible { outline: 3px solid #2563eb; outline-offset: 2px; }

        .stage { padding: 24px 12px; overflow-x: auto; }

        .sheet {
            max-width: 210mm;
            margin: 0 auto;
            padding: 16mm 14mm;
            background: #ffffff;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.15);
        }

        .sheet header { border-bottom: 2px solid #1c1917; padding-bottom: 8px; margin-bottom: 16px; }

        .sheet header .site { margin: 0; font-weight: 600; }

        .notice { margin: 0 0 16px; padding: 10px 12px; border: 2px solid #1c1917; }

        .watermark { display: none; }

        h1 { margin: 4px 0 0; font-size: 22px; line-height: 1.25; }

        dl.facts { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 0 0 20px; }

        dl.facts dt { font-weight: 600; }

        dl.facts dd { margin: 0; overflow-wrap: anywhere; }

        table { width: 100%; border-collapse: collapse; margin: 0 0 16px; }

        thead { display: table-header-group; }

        th, td { padding: 5px 6px; border-bottom: 1px solid #d6d3d1; text-align: left; vertical-align: top; overflow-wrap: anywhere; }

        th { font-size: 12px; border-bottom: 1px solid #1c1917; }

        td.number, th.number { text-align: right; }

        td.number, th.number, td.day { white-space: nowrap; }

        /* Two years side by side, in the same place in every table */
        .compared th.number { width: 8.5rem; }

        tbody.category th[scope="rowgroup"] { padding-top: 12px; font-size: 14px; border-bottom: 1px solid #a8a29e; }

        tr.line th { font-size: inherit; border-bottom: 1px solid #a8a29e; padding-top: 10px; }

        tr.line td { font-weight: 600; border-bottom: 1px solid #a8a29e; padding-top: 10px; }

        /* With its total, when it fits in a page */
        tbody.whole { break-inside: avoid; }

        /* The name of a line never stays alone at the foot of a page */
        tr.line { break-after: avoid; }

        tr.part td:first-child { padding-left: 20px; }

        tr.subtotal td { font-weight: 600; border-bottom: 1px solid #a8a29e; }

        tr { break-inside: avoid; }

        tfoot td { font-weight: 700; font-size: 15px; border-top: 2px solid #1c1917; border-bottom: none; padding-top: 8px; }

        h2 { margin: 24px 0 8px; font-size: 16px; break-after: avoid; }

        .text { margin: 0 0 16px; white-space: pre-line; overflow-wrap: anywhere; }

        .small { display: block; font-size: 12px; color: #57534e; }

        .document + .document { margin-top: 6px; }

        .empty { margin: 0 0 24px; color: #57534e; }

        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-top: 40px; break-inside: avoid; }

        .signatures div { min-height: 36mm; display: flex; flex-direction: column; justify-content: space-between; }

        .signatures p { margin: 0; }

        .signatures .line { border-top: 1px solid #1c1917; padding-top: 4px; font-size: 12px; color: #44403c; }

        @media screen and (max-width: 640px) {
            .sheet { padding: 20px 14px; }
            .scroll { overflow-x: auto; }
            .scroll table { min-width: 34rem; }
            /* Both years in sight on a phone: the names wrap */
            .compared table { min-width: 18rem; }
            .compared th.number { width: auto; }
            .signatures { grid-template-columns: 1fr; }
        }

        @media print {
            body { background: #ffffff; font-size: 11pt; }
            .toolbar, .impersonation { display: none; }
            .stage { padding: 0; overflow: visible; }
            .sheet { max-width: none; padding: 0; box-shadow: none; }
            /* A total is told once, not at the foot of every page */
            tfoot { display: table-row-group; }
            /* Once in every page, behind what it says */
            .watermark { display: block; position: fixed; top: 40%; left: 0; right: 0; z-index: -1; margin: 0; text-align: center; font-size: 64pt; font-weight: 700; color: #d6d3d1; transform: rotate(-30deg); print-color-adjust: exact; }
            .sheet { background: none; }
        }
    </style>
</head>
<body>
    {{ $slot }}
</body>
</html>
