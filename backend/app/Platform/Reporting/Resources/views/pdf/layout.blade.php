{{--
    Every PDF's frame (PdfRenderer): the school's logo and name (and its address lines, when the document gives
    `address`, a receipt does), the title, the period (when it has one), the time printed and who
    printed it, at the top of the first page and in a footer on every page. A document view extends it and fills
    `content`. dompdf reads this CSS: keep to CSS 2.1, no flex or grid.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 18mm 14mm 20mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; }
        .masthead { width: 100%; border-bottom: 2px solid #00C4F8; padding-bottom: 6px; margin-bottom: 10px; }
        .masthead td { vertical-align: middle; }
        .logo { width: 44px; height: 44px; }
        .school { font-size: 13pt; font-weight: bold; }
        h1 { font-size: 12pt; margin: 2px 0 0 0; }
        .meta { color: #4b5563; font-size: 8pt; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 7pt; color: #6b7280; border-top: 1px solid #d1d5db; padding-top: 3px; padding-right: 80px; }
        table.report { width: 100%; border-collapse: collapse; }
        table.report thead { display: table-header-group; }
        table.report tr { page-break-inside: avoid; }
        table.report th { text-align: left; font-weight: bold; border-bottom: 1px solid #9ca3af; padding: 3px 4px; background: #f3f4f6; }
        table.report td { border-bottom: 1px solid #e5e7eb; padding: 2px 4px; }
        table.report .num { text-align: right; white-space: nowrap; }
        table.report tr.heading td { font-weight: bold; background: #f9fafb; }
        table.report tr.total td { font-weight: bold; border-top: 1px solid #9ca3af; }
    </style>
</head>
<body>
    <div class="footer">
        {{ $school }} &middot; {{ $title }} &middot; @if ($period !== null){{ $period }} &middot; @endif{{ $printed }}
    </div>

    <table class="masthead">
        <tr>
            @if ($logo !== null)
                <td style="width: 52px;"><img class="logo" src="{{ $logo }}" alt=""></td>
            @endif
            <td>
                <div class="school">{{ $school }}</div>
                @if (($address ?? []) !== [])
                    <div class="meta">{{ implode(', ', $address) }}</div>
                @endif
                <h1>{{ $title }}</h1>
                <div class="meta">
                    @if ($period !== null){{ __('reports.pdf.period', ['period' => $period]) }} &middot; @endif{{ $printed }}
                </div>
            </td>
        </tr>
    </table>

    @yield('content')
</body>
</html>
