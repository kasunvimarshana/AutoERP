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
    <title>{{ $payment['payment_number'] ?? 'Cheque calibration' }}</title>
    <style>
        @page { size: {{ (float) $template['page_width_mm'] }}mm {{ (float) $template['page_height_mm'] }}mm; margin: 0; }
        html, body { margin: 0; padding: 0; color: #000; }
        .cheque { position: relative; overflow: hidden; width: {{ (float) $template['page_width_mm'] }}mm; height: {{ (float) $template['page_height_mm'] }}mm; }
        .field { position: absolute; white-space: nowrap; line-height: 1.2; font-family: '{{ $layout['font'] }}'; }
        .crossing span { position: absolute; left: 1mm; top: 3.5mm; width: 32mm; height: 10mm; box-sizing: border-box; border-top: .4mm solid #000; border-bottom: .4mm solid #000; line-height: 9mm; text-align: center; transform: rotate(-12deg); }
        .strike { background: #000; }
        .watermark { position: absolute; bottom: 9mm; left: 5mm; color: #555; font: bold 10pt sans-serif; }
        .ruler { position: absolute; bottom: 4mm; left: 5mm; width: 50mm; border-top: .3mm solid #000; text-align: center; font: 8pt sans-serif; }
    </style>
</head>
<body>
    <div class="cheque">
        @foreach ($layout['fields'] as $field)
            <div class="field {{ $field['kind'] }}" style="left: {{ $field['x'] }}mm; top: {{ $field['y'] }}mm; font-size: {{ $field['size'] }}pt; font-weight: {{ $field['bold'] ? 'bold' : 'normal' }}; @if ($field['kind'] !== 'text') width: {{ $field['width'] }}mm; height: {{ $field['height'] }}mm; @endif">
                @if ($field['kind'] === 'crossing')
                    <span>{{ $field['text'] }}</span>
                @else
                    {{ $field['text'] }}
                @endif
            </div>
        @endforeach
        @if (in_array($mode, ['html', 'calibration'], true))
            <div class="watermark">{{ $mode === 'calibration' ? 'CALIBRATION SAMPLE' : 'PREVIEW ONLY' }}</div>
        @endif
        @if ($mode === 'calibration' && (float) $template['page_width_mm'] >= 60)
            <div class="ruler">50 mm at actual size</div>
        @endif
    </div>
</body>
</html>
