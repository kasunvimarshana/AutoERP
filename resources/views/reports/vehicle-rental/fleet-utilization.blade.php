{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $header['report_title'] }} - {{ $header['duration'] }}</title>
    <style>
        * { box-sizing: border-box; }
        @page {
            size: A4 landscape;
            margin: 8mm 10mm 8mm 10mm;
        }
        body {
            margin: 0;
            padding: 0;
            background: #fff;
            color: #000;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
            line-height: 1.25;
        }
        .sheet-container {
            width: 100%;
            max-width: 1120px;
            margin: 0 auto;
            padding: 10px;
        }
        .mode-pdf .sheet-container, .mode-print .sheet-container {
            padding: 0;
            max-width: 100%;
        }
        .screen-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 16px;
            margin-bottom: 15px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
        }
        .screen-toolbar .title {
            font-weight: 700;
            font-size: 13px;
            color: #0f172a;
        }
        .screen-toolbar .actions {
            display: flex;
            gap: 8px;
        }
        .screen-toolbar button, .screen-toolbar a {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #fff;
            color: #0f172a;
            border: 1px solid #94a3b8;
            border-radius: 4px;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .screen-toolbar button.primary, .screen-toolbar a.primary {
            background: #0284c7;
            color: #fff;
            border-color: #0284c7;
        }
        .screen-toolbar button:hover, .screen-toolbar a:hover {
            background: #e2e8f0;
        }
        .screen-toolbar button.primary:hover, .screen-toolbar a.primary:hover {
            background: #0369a1;
        }

        .chart-header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .chart-header-table td {
            vertical-align: top;
            padding: 1px 0;
        }
        .company-name {
            font-size: 16px;
            font-weight: 800;
            letter-spacing: -0.2px;
            color: #000;
        }
        .report-subtitle {
            font-size: 11px;
            font-weight: 700;
            margin-top: 2px;
            color: #111;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
            margin-bottom: 8px;
            font-size: 9.5px;
        }
        .meta-table td {
            padding: 2px 0;
            vertical-align: top;
        }
        .meta-label { font-weight: 600; color: #333; }
        .meta-val { font-weight: 700; color: #000; }

        .kpi-cards {
            display: flex;
            gap: 10px;
            margin-bottom: 10px;
        }
        .kpi-card {
            flex: 1;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 6px 10px;
            background: #f8fafc;
        }
        .mode-pdf .kpi-cards { display: table; table-layout: fixed; width: 100%; border-spacing: 4px 0; }
        .mode-pdf .kpi-card { display: table-cell; vertical-align: top; }
        .kpi-title { font-size: 8.5px; text-transform: uppercase; color: #64748b; font-weight: 700; }
        .kpi-value { font-size: 14px; font-weight: 800; color: #0f172a; margin-top: 2px; }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.5px;
        }
        .data-table th, .data-table td {
            border: 1px solid #777;
            padding: 3px 4px;
        }
        .data-table th {
            background: #f1f5f9;
            font-weight: 700;
            text-align: center;
            font-size: 8.5px;
            color: #000;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .font-bold { font-weight: 700; }
        .nowrap { white-space: nowrap; }

        .footer-branding {
            margin-top: 10px;
            padding-top: 4px;
            border-top: 1px solid #999;
            font-size: 8.5px;
            color: #444;
            display: flex;
            justify-content: space-between;
        }

        @media print {
            .no-print { display: none !important; }
            body { font-size: 8.5pt; }
            .data-table th, .data-table td { padding: 2px 3px; font-size: 7.5pt; }
        }
    </style>
</head>
<body class="mode-{{ $mode }}">
<div class="sheet-container">
    @if ($mode !== 'pdf')
    <div class="no-print screen-toolbar">
        <div class="title">
            📄 {{ $header['report_title'] }} Preview &mdash; {{ $header['duration'] }}
        </div>
        <div class="actions">
            <button onclick="window.print()" class="primary">
                🖨️ Print
            </button>
            <button onclick="window.close()">
                ✖ Close
            </button>
        </div>
    </div>
    @endif

    <table class="chart-header-table">
        <tr>
            <td style="width: 70%;">
                <div class="company-name">{{ $header['company_name'] }}</div>
                <div class="report-subtitle">{{ $header['report_title'] }}</div>
            </td>
            <td style="width: 30%; text-align: right; font-size: 9.5px;">
                <span class="meta-label">Report Date:</span> <span class="meta-val">{{ $header['report_date'] }}</span>
            </td>
        </tr>
    </table>

    <table class="meta-table">
        <tr>
            <td style="width: 50%;">
                <span class="meta-label">Coverage Period :</span> <span class="meta-val">{{ $header['duration'] }}</span>
                <div><span class="meta-label">Status at</span> <span class="meta-val">{{ $header['status_at_label'] }}</span></div>
            </td>
            <td style="width: 50%; text-align: right;">
                <span class="meta-label">Ownership Filter :</span> <span class="meta-val">{{ ucfirst(str_replace('_', ' ', $filters['ownership_type'])) }}</span>
                &nbsp;&nbsp;&bull;&nbsp;&nbsp;
                <span class="meta-label">Status Filter :</span> <span class="meta-val">{{ $filters['custody_status'] === 'available' ? 'Idle in this report' : ucfirst(str_replace('_', ' ', $filters['custody_status'])) }}</span>
            </td>
        </tr>
    </table>

    <!-- KPI Cards -->
    <div class="kpi-cards">
        <div class="kpi-card">
            <div class="kpi-title">Total Fleet</div>
            <div class="kpi-value">{{ $summary['total_vehicles'] }}</div>
        </div>
        <div class="kpi-card">
            <div class="kpi-title">In Custody</div>
            <div class="kpi-value">{{ $summary['in_custody_count'] }}</div>
        </div>
        <div class="kpi-card">
            <div class="kpi-title">Idle in this report</div>
            <div class="kpi-value">{{ $summary['available_count'] }}</div>
            <div>{{ $summary['planned_count'] }} planned</div>
        </div>
        <div class="kpi-card">
            <div class="kpi-title">Fleet Utilization</div>
            <div class="kpi-value">{{ $summary['average_utilization_rate'] === null ? '—' : $summary['average_utilization_rate'].'%' }}</div>
            <div>{{ $summary['covered_custody_days'] }} of {{ $summary['supply_days'] }} supply days used</div>
        </div>
        <div class="kpi-card">
            <div class="kpi-title">Period Mileage</div>
            <div class="kpi-value">{{ $summary['total_distance_km'] }} km</div>
        </div>
    </div>

    <!-- Data Table -->
    <table class="data-table">
        <thead>
            <tr>
                <th>Vehicle No</th>
                <th>Make & Model</th>
                <th>Ownership</th>
                <th>Owner / Lessor</th>
                <th>Status</th>
                <th>Current Customer</th>
                <th>Agreement</th>
                <th>Driver</th>
                <th>Odometer</th>
                <th>Custody Days</th>
                <th>Supply Days</th>
                <th>Period KM</th>
                <th>Utilization</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
            <tr>
                <td class="text-center font-bold nowrap">{{ $row['registration_number'] }}</td>
                <td class="text-left">{{ $row['vehicle_make_model'] }}</td>
                <td class="text-center">{{ $row['ownership_type'] }}</td>
                <td class="text-left">{{ $row['owner_name'] }}</td>
                <td class="text-center font-bold">{{ $row['custody_status'] }}</td>
                <td class="text-left">{{ $row['current_customer'] }}</td>
                <td class="text-center nowrap">{{ $row['current_agreement'] }}</td>
                <td class="text-left">{{ $row['current_driver'] }}</td>
                <td class="text-right">{{ $row['current_odometer'] }}</td>
                <td class="text-right">{{ $row['days_in_custody'] }}</td>
                <td class="text-right">{{ $row['supply_days'] }}</td>
                <td class="text-right font-bold">{{ $row['period_distance_km'] }}</td>
                <td class="text-right font-bold">{{ $row['utilization_rate'] === null ? '—' : $row['utilization_rate'].'%' }}</td>
            </tr>
            @empty
            <tr>
                <td colspan="13" class="text-center" style="padding: 15px;">No fleet vehicles match the selected criteria.</td>
            </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr style="border-top: 2px solid #000; font-weight: 700; background: #f8fafc;">
                <td colspan="8" class="text-right" style="padding: 6px 4px;">
                    Fleet Totals ({{ $summary['total_vehicles'] }} vehicles)
                </td>
                <td colspan="3" class="text-right" style="padding: 6px 4px;">
                    Total Distance:
                </td>
                <td class="text-right font-bold" style="padding: 6px 4px;">
                    {{ $summary['total_distance_km'] }} km
                </td>
                <td class="text-right font-bold" style="padding: 6px 4px;">
                    {{ $summary['average_utilization_rate'] === null ? '—' : $summary['average_utilization_rate'].'%' }}
                </td>
            </tr>
        </tfoot>
    </table>

    <p>Utilization divides custody days within verified supply by recorded company or lease supply days. Each workspace date counts once per vehicle through the status cutoff. Distance comes from finalized Running Charts that start in the period.</p>
    @if (($summary['unverified_supply_count'] ?? 0) > 0)
        <p>{{ $summary['unverified_supply_count'] }} vehicles have rental activity with unverified supply.</p>
    @endif
    @if ($summary['uncovered_custody_days'] > 0)
        <p>{{ $summary['uncovered_custody_days'] }} custody days lack matching supply evidence.</p>
    @endif

    <div class="footer-branding">
        <div>{{ $footer['software_provider'] }}</div>
    </div>
</div>

</body>
</html>
