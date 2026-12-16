<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Motonos invoice</title>
    @yield('css_custom')
    <style>
        @page { margin: 24pt 27pt 36pt; }
        body { margin: 0; background: #fff; }
        .invoice-document { margin: 0; padding: 0; max-width: none; font: 10pt/1.3 'DejaVu Sans', sans-serif; }
        .invoice-document h2 { font-size: 22pt; }
        .invoice-document h3 { font-size: 10pt; margin-bottom: 5pt; page-break-after: avoid; }
        .invoice-document .invoice-masthead, .invoice-document .invoice-columns { display: table; width: 100%; table-layout: fixed; }
        .invoice-document .invoice-masthead > *, .invoice-document .invoice-columns > * { display: table-cell; vertical-align: top; }
        .invoice-document .invoice-masthead { margin-bottom: 33pt; }
        .invoice-document .invoice-masthead > :first-child { width: 42%; }
        .invoice-document .invoice-masthead > :nth-child(2) { width: 34%; }
        .invoice-document .invoice-masthead > :last-child { width: 24%; }
        .invoice-document .invoice-issuer, .invoice-document .invoice-contact { font-size: 7.5pt; line-height: 1.25; }
        .invoice-document .invoice-issuer > div { margin: 0; line-height: 1.25; }
        .invoice-document .invoice-contact p { white-space: nowrap; overflow-wrap: normal; line-height: 1.25; }
        .invoice-document .invoice-parties > :first-child { width: 57%; }
        .invoice-document .invoice-columns > section:first-child { padding-right: 18pt; }
        .invoice-document .invoice-meta { display: block; margin: 0; }
        .invoice-document .invoice-meta dt { float: left; clear: left; width: 79pt; }
        .invoice-document .invoice-meta dd { margin: 0 0 2pt 82pt; }
        .invoice-document .invoice-meta::after { content: ''; display: block; clear: both; }
        .invoice-document .invoice-rule { margin-top: 10pt; padding-top: 8pt; }
        .invoice-document .invoice-balance { font-size: 11pt; }
        .invoice-document .invoice-line { display: block; padding: 5pt 0; }
        .invoice-document .invoice-line dt { float: left; }
        .invoice-document .invoice-line dd { float: right; }
        .invoice-document .invoice-line::after { content: ''; display: block; clear: both; }
        .invoice-document .invoice-items thead { display: table-header-group; }
        .invoice-document .invoice-items tfoot { display: table-row-group; }
        .invoice-document .invoice-items tr, .invoice-document .invoice-masthead,
        .invoice-document .invoice-columns { page-break-inside: avoid; }
        .invoice-document .invoice-items th, .invoice-document .invoice-items td { padding-top: 5pt; padding-bottom: 5pt; }
        .invoice-document p { margin: 0; }
    </style>
</head>
<body>@yield('content')</body>
</html>
