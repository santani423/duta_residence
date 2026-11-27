<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 12px; }
        h1 { font-size: 20px; margin: 0 0 8px; }
        h2 { font-size: 15px; margin: 18px 0 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #d1d5db; padding: 6px; text-align: left; }
        th { background: #f3f4f6; }
        .muted { color: #6b7280; }
        .right { text-align: right; }
        .billing-recap-title { font-size: 17px; line-height: 1.4; text-align: center; margin: 0 0 14px; padding: 0 12px 10px; border-bottom: 1px solid #6b7280; }
        .billing-unit-meta { table-layout: fixed; margin: 0 0 14px; }
        .billing-unit-meta td { padding: 7px 8px; vertical-align: top; }
        .billing-unit-meta .label { width: 25%; background: #f3f4f6; font-weight: bold; }
        .billing-unit-meta .value { width: 25%; }
        .billing-intro { font-size: 11px; margin: 0 0 6px; }
        .billing-recap-table { margin-top: 0; }
        .billing-recap-table th { text-align: center; }
        .billing-recap-table td { vertical-align: top; }
        .billing-recap-table tbody tr:nth-child(even) { background: #f9fafb; }
        .billing-recap-table .right { white-space: nowrap; }
        .billing-grand-total { background: #e5e7eb; }
        .billing-notes { margin-top: 18px; font-size: 10px; line-height: 1.45; }
        .billing-notes h2 { font-size: 12px; margin: 0 0 6px; }
        .billing-notes ol { margin: 0; padding-left: 20px; }
        .billing-notes ol > li { margin-bottom: 5px; }
        .billing-notes ul { margin: 4px 0 0; padding-left: 18px; }
        .billing-issued { margin: 10px 0 14px; text-align: right; font-style: italic; }
        .billing-notes .billing-confirmation-title { margin-top: 12px; }
        .billing-notes p:last-child { margin-bottom: 0; }
    </style>
</head>
<body>
    @yield('content')
</body>
</html>
