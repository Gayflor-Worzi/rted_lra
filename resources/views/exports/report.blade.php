<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 18mm 12mm 19mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; line-height: 1.35; color: #1f2937; }
        .brand { border-bottom: 3px solid #9b111e; padding: 0 0 8px; }
        .logo { max-width: 190px; max-height: 42px; }
        .brand-name { font-size: 15pt; font-weight: bold; color: #0f2a5c; }
        .brand-subtitle { color: #596579; font-size: 8pt; }
        h1 { color: #0f2a5c; font-size: 16pt; margin: 14px 0 3px; }
        .description { color: #475569; margin-bottom: 10px; }
        .metadata { width: 100%; border-collapse: collapse; margin: 8px 0 12px; }
        .metadata td { border: 1px solid #dbe2ea; padding: 5px 7px; vertical-align: top; }
        .metadata .key { width: 17%; color: #526174; font-weight: bold; background: #f3f6fa; }
        .summary-title, .section-title { color: #0f2a5c; font-size: 10pt; font-weight: bold; margin: 12px 0 5px; }
        .kpis { width: 100%; border-collapse: collapse; margin: 4px 0 10px; }
        .kpis td { width: 25%; border: 1px solid #dbe2ea; background: #f7f9fc; padding: 7px; vertical-align: top; }
        .kpi-label { color: #526174; font-size: 7.5pt; }
        .kpi-value { color: #0f2a5c; font-size: 12pt; font-weight: bold; margin-top: 3px; }
        table.data { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 4px 0 10px; }
        table.data thead { display: table-header-group; }
        table.data th { background: #0f2a5c; color: #fff; font-size: 7.5pt; text-align: left; padding: 5px 5px; overflow-wrap: break-word; }
        table.data td { border-bottom: 1px solid #dbe2ea; padding: 4px 5px; font-size: 8pt; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        table.data tbody tr:nth-child(even) td { background: #f7f9fc; }
        table.data tr { page-break-inside: avoid; }
        .empty { color: #64748b; font-style: italic; padding: 8px 0; }
        .record-count { color: #475569; font-size: 8pt; text-align: right; margin-top: 4px; }
        .section { page-break-inside: auto; }
        .no-break { page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="brand">
        @if($logo_data_uri)
            <img class="logo" src="{{ $logo_data_uri }}" alt="Liberia Revenue Authority">
        @else
            <div class="brand-name">RETD / LIBERIA REVENUE AUTHORITY</div>
            <div class="brand-subtitle">Real Estate Tax Division · Domestic Tax Department</div>
        @endif
    </div>

    <h1>{{ $title }}</h1>
    @if(!empty($description))
        <div class="description">{{ $description }}</div>
    @endif

    <table class="metadata">
        <tr>
            <td class="key">Reporting period</td>
            <td>{{ $period ?: 'All available records' }}</td>
            <td class="key">Generated</td>
            <td>{{ $generated_at }}</td>
        </tr>
        <tr>
            <td class="key">Applied filters</td>
            <td colspan="3">{{ $filters ?: 'None' }}</td>
        </tr>
        @if(!empty($prepared_by))
            <tr>
                <td class="key">Prepared by</td>
                <td colspan="3">{{ $prepared_by }}</td>
            </tr>
        @endif
    </table>

    @if(!empty($kpis))
        <div class="summary-title">Executive Summary</div>
        <table class="kpis">
            @foreach(array_chunk($kpis, 4) as $kpi_row)
                <tr>
                    @foreach($kpi_row as $kpi)
                        <td>
                            <div class="kpi-label">{{ $kpi['label'] }}</div>
                            <div class="kpi-value">{{ $kpi['value'] }}</div>
                        </td>
                    @endforeach
                    @for($i = count($kpi_row); $i < 4; $i++)
                        <td></td>
                    @endfor
                </tr>
            @endforeach
        </table>
    @endif

    @foreach($sections as $section)
        <div class="section">
            <div class="section-title">{{ $section['title'] }}</div>
            @if(!empty($section['headers']))
                @if(empty($section['rows']))
                    <div class="empty">{{ $section['empty_message'] ?? 'No records for this report period.' }}</div>
                @else
                    <table class="data">
                        @if(!empty($section['column_widths']))
                            <colgroup>
                                @foreach($section['column_widths'] as $width)
                                    <col style="width: {{ $width }}%">
                                @endforeach
                            </colgroup>
                        @endif
                        <thead>
                            <tr>
                                @foreach($section['headers'] as $header)
                                    <th>{{ $header }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($section['rows'] as $row)
                                <tr>
                                    @foreach($row as $value)
                                        <td>{{ is_scalar($value) || $value === null ? ($value ?? '') : '[details unavailable]' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if(isset($section['record_count']))
                        <div class="record-count">{{ number_format($section['record_count']) }} record(s)</div>
                    @endif
                @endif
            @endif
        </div>
    @endforeach
</body>
</html>
