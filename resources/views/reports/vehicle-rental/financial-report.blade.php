{{--
@author Kasun Vimarshana <kasunvmail@gmail.com>
Phone: +94713525253
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $header['report_title'] }}</title>
    <style>
        @page { size: A4 {{ ($orientation ?? 'landscape') === 'portrait' ? 'portrait' : 'landscape' }}; margin: 8mm 10mm; }
        body { font: 12px/1.4 Arial, sans-serif; color: #172033; }
        h1 { font-size: 21px; margin: 5px 0; }
        h2 { font-size: 14px; margin: 18px 0 6px; break-after: avoid; }
        p { margin: 6px 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 11px; }
        th, td { padding: 3px; border-bottom: 1px solid #d8e0eb; text-align: left; }
        th, td { overflow-wrap: break-word; }
        th { background: #f1f5f9; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        .numeric { text-align: right; font-variant-numeric: tabular-nums; }
        td.numeric { white-space: nowrap; }
        .portrait h2 { margin-top: 12px; }
        .portrait table { table-layout: fixed; }
        .portrait th, .portrait td { line-height: 1.25; }
        .portrait td.numeric { white-space: normal; }
        @media print { .toolbar { display: none; } }
    </style>
</head>
<body @class(['portrait' => ($orientation ?? 'landscape') === 'portrait'])>
    @if ($mode !== 'pdf')
        <div class="toolbar"><button type="button" onclick="window.print()">Print</button></div>
    @endif
    <header>
        <div>{{ $header['company_name'] }}</div>
        <h1>{{ $header['report_title'] }}</h1>
        <div>{{ $header['duration'] }}</div>
        <div>Generated {{ $header['report_date'] }}</div>
        <p>{{ $description }}</p>
    </header>
    @foreach ($tables as $table)
        <section>
            <h2>{{ $table['title'] }}</h2>
            @if ($table['rows'] === [])
                <p>No matching records.</p>
            @else
                <table>
                    <thead>
                        <tr>
                            @foreach ($table['columns'] as $column)
                                <th scope="col" @class(['numeric' => $table['numeric'][$loop->index]])>{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $row)
                            <tr>
                                @foreach ($row as $value)
                                    <td @class(['numeric' => $table['numeric'][$loop->index]])>{{ $value }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    @endforeach
</body>
</html>
