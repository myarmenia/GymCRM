<!doctype html>
<html lang="hy">
<head>
    <meta charset="utf-8">
    <title>Հաշիվ վավերագիր</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; width: 595pt; font-family: 'DejaVu Serif', serif; font-size: 8pt; color: #000; }
        .form { position: relative; width: 595pt; height: 566.17pt; }
        .background { position: absolute; left: 0; top: 0; display: block; width: 595pt; }
        .field { position: absolute; overflow: hidden; }
        .field-content { line-height: 1.15; overflow-wrap: break-word; word-wrap: break-word; }
        .invoice-page { page-break-after: always; }
        .invoice-page:last-child { page-break-after: auto; }
        .continuation { height: 17pt; }
        .table-heading { display: block; margin-left: 17pt; width: 561.54pt; height: 108.49pt; }
        .invoice-row { position: relative; margin-left: 17pt; width: 561.54pt; height: 24.29pt; }
        .invoice-cell { position: absolute; top: 0; height: 23.79pt; border: .5pt solid #000; border-top: 0; overflow: hidden; }
        .cell-content { padding-left: 1.25pt; padding-right: 1.25pt; line-height: 1.15; overflow-wrap: break-word; word-wrap: break-word; }
        .total-row { position: relative; margin-left: 17pt; width: 560.54pt; height: 13pt; background: #d9d9d9; border: .5pt solid #000; border-top: 0; font-weight: bold; }
        .total-amount { position: absolute; left: 528.51pt; top: 0; width: 31.53pt; height: 13pt; border-left: .5pt solid #000; text-align: right; font-family: 'DejaVu Sans', sans-serif; }
        .signatures { position: relative; width: 595pt; height: 70.05pt; page-break-inside: avoid; }
    </style>
</head>
<body>
@php
    $f = $invoice['fields'];
    $asset = fn ($name) => 'data:image/jpeg;base64,'.base64_encode(file_get_contents(resource_path('images/partner-invoice/'.$name.'.jpg')));
    $months = ['Հունվար', 'Փետրվար', 'Մարտ', 'Ապրիլ', 'Մայիս', 'Հունիս', 'Հուլիս', 'Օգոստոս', 'Սեպտեմբեր', 'Հոկտեմբեր', 'Նոյեմբեր', 'Դեկտեմբեր'];
    $dateParts = function ($date) use ($months) {
        if (! $date) return ['', '', ''];
        $date = \Carbon\Carbon::parse($date);
        return [$date->day, $months[$date->month - 1], $date->year.' թ.'];
    };
    $shortDate = fn ($date) => $date ? \Carbon\Carbon::parse($date)->format('d.m.Y') : '';
    $money = fn ($cents) => number_format($cents / 100, $cents % 100 ? 2 : 0, '.', ',');
    $percent = fn ($value) => rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    $fit = function ($text, $width, $height, $size = 8, $sans = false) use ($fontMetrics) {
        $font = $fontMetrics->getFont($sans ? 'DejaVu Sans' : 'DejaVu Serif');
        do {
            $lines = 1;
            $line = '';
            foreach (preg_split('/\s+/u', (string) $text) as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($line !== '' && $fontMetrics->getTextWidth($candidate, $font, $size) > $width) {
                    $lines++;
                    $line = $word;
                } else {
                    $line = $candidate;
                }
                $lines += max(0, (int) ceil($fontMetrics->getTextWidth($word, $font, $size) / max($width, 1)) - 1);
            }
            if ($lines * $size * 1.15 <= $height) return $size;
            $size -= .25;
        } while ($size > 4);
        return 4;
    };
    $positions = [];
    $put = function ($text, $x, $y, $w, $h, $align = 'left', $size = 8, $sans = false) use (&$positions, $fit, $fontMetrics) {
        $size = $fit($text, $w, $h, $size, $sans);
        $font = $fontMetrics->getFont($sans ? 'DejaVu Sans' : 'DejaVu Serif');
        $line = '';
        $count = 1;
        foreach (preg_split('/\s+/u', (string) $text) as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && $fontMetrics->getTextWidth($candidate, $font, $size) > $w) {
                $count++;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        foreach (preg_split('/\s+/u', (string) $text) as $word) $count += max(0, (int) ceil($fontMetrics->getTextWidth($word, $font, $size) / max($w, 1)) - 1);
        $y += max(0, ($h - $count * $size * 1.15) / 2);
        $positions[] = compact('text', 'x', 'y', 'w', 'h', 'align', 'sans', 'size');
    };
    $put(($f['series'] ?? '').($f['number'] ?? ''), 485, 2, 93.5, 10, 'right', 8, true);
    foreach ($dateParts($f['issued_on']) as $i => $part) {
        $put($part, [17.5, 56.5, 140.6][$i], 33.2, [39, 84.1, 41.3][$i], 12.9, 'center');
    }
    foreach ($dateParts($f['service_date']) as $i => $part) {
        $put($part, [17.5, 56.5, 140.6][$i], 60.4, [39, 84.1, 41.3][$i], 25.3, 'center');
    }
    $put($f['series'], 407.5, 33.2, 55.5, 27.2, 'center', 8, true);
    $put($f['number'], 463.5, 33.2, 114.5, 27.2, 'center', 8, true);
    $put($f['corrected_series'], 407.5, 85.7, 55.5, 12.9, 'center');
    $put($f['corrected_number'], 463.5, 85.7, 114.5, 12.9, 'center');
    foreach ($dateParts($f['corrected_issued_on']) as $i => $part) {
        $put($part, [407.5, 463.5, 521][$i], 122.2, [55.5, 57, 57][$i], 12.5, 'center', 7);
    }
    $put($shortDate($f['contract_date']), 182.5, 148.8, 103.5, 11.6, 'center');
    $put($f['contract_number'], 286.5, 148.8, 120, 11.6, 'center');
    $put($f['additional_info'], 18.25, 174.6, 559, 20.8);
    $put($f['hdm_receipt_number'], 18.25, 209.6, 559, 12.5);
    foreach (['supplier' => 241.3, 'recipient' => 395.73] as $party => $y) {
        foreach (str_split((string) $f[$party.'_tax_number']) as $i => $digit) {
            $put($digit, 267.2 + $i * 37.44, $y, 37.44, 18.3, 'center', 8, true);
        }
    }
    $put($f['supplier_vat_number'], 242.7, 262, 334.5, 23.5);
    foreach (str_split((string) $f['recipient_vat_number']) as $i => $digit) {
        $put($digit, 267.2 + $i * 29.61, 424.97, 29.61, 18.3, 'center', 8, true);
    }
    foreach (['supplier' => [285.7, 34.6, 320.3, 338.7, 357.05, 12.8], 'recipient' => [445.9, 18.3, 464.25, 482.6, 500.95, 18.3]] as $party => [$nameY, $nameH, $bankY, $addressY, $extraY, $extraH]) {
        $put($f[$party.'_name'], 242.7, $nameY, 334.5, $nameH);
        $put($f[$party.'_bank_name'], 242.7, $bankY, 149.5, 18.3);
        $put($f[$party.'_account_number'] ? 'Հաշվեհամար '.$f[$party.'_account_number'] : '', 394.7, $bankY, 182.5, 18.3);
        $put($f[$party.'_address'], 242.7, $addressY, 334.5, 18.3);
        $put($f[$party.'_additional_info'], 242.7, $extraY, 334.5, $extraH);
    }
    $put($f['via_name'], 394.7, 519.3, 182.5, 12.8);
    $put($f['power_number'], 394.7, 532.2, 182.5, 12.8);
    $put($shortDate($f['power_date']), 394.7, 545.1, 182.5, 12.8);
    $widths = [28.05, 168.31, 46.93, 81.77, 57.59, 39.67, 106.69, 32.53];
    $remaining = $invoice['lines'];
    $pages = [array_splice($remaining, 0, 3)];
    foreach (array_chunk($remaining, 24) as $chunk) $pages[] = $chunk;
    $rowNumber = 0;
@endphp
@foreach($pages as $pageIndex => $pageLines)
<div class="invoice-page">
    @if($pageIndex === 0)
    <div class="form">
        <img class="background" src="{{ $asset('form') }}" alt="Հաշիվ վավերագիր, դաշտեր 1-20" style="height: 566.17pt;">
        @foreach($positions as $p)
            <div class="field" style="left: {{ $p['x'] }}pt; top: {{ $p['y'] }}pt; width: {{ $p['w'] }}pt; height: {{ $p['h'] }}pt; font-size: {{ $p['size'] }}pt; text-align: {{ $p['align'] }}; @if($p['sans']) font-family: 'DejaVu Sans', sans-serif; @endif"><div class="field-content">{{ $p['text'] }}</div></div>
        @endforeach
    </div>
    @else
        <div class="continuation"></div>
    @endif
    <img class="table-heading" src="{{ $asset('table-heading') }}" alt="Ծառայությունների հաշվարկ, դաշտ 21, սյունակներ 1-8">
    @foreach($pageLines as $line)
        @php
            $values = [++$rowNumber, $line['name'], 'աբոնեմենտ', $line['quantity'], $money($line['unit_price_cents']), $percent($line['discount_percent']), $f['transaction_type'], $money($line['amount_cents'])];
            $left = 0;
        @endphp
        <div class="invoice-row">
            @foreach($values as $index => $value)
                @php
                    $sans = in_array($index, [4, 7], true);
                    $width = $widths[$index] - 4;
                    $size = $fit($value, $width, $sans ? 10 : 22, 8, $sans);
                    $font = $fontMetrics->getFont($sans ? 'DejaVu Sans' : 'DejaVu Serif');
                    $wrapped = 1;
                    $currentLine = '';
                    foreach (preg_split('/\s+/u', (string) $value) as $word) {
                        $candidate = $currentLine === '' ? $word : $currentLine.' '.$word;
                        if ($currentLine !== '' && $fontMetrics->getTextWidth($candidate, $font, $size) > $width) {
                            $wrapped++;
                            $currentLine = $word;
                        } else {
                            $currentLine = $candidate;
                        }
                    }
                    foreach (preg_split('/\s+/u', (string) $value) as $word) $wrapped += max(0, (int) ceil($fontMetrics->getTextWidth($word, $font, $size) / max($width, 1)) - 1);
                    $padding = max(0, (23.79 - $wrapped * $size * 1.15) / 2);
                @endphp
                <div class="invoice-cell" style="left: {{ $left }}pt; width: {{ $widths[$index] - 1 }}pt; font-size: {{ $size }}pt; text-align: {{ $sans ? 'right' : 'center' }}; @if($sans) font-family: 'DejaVu Sans', sans-serif; @endif"><div class="cell-content" style="padding-top: {{ $padding }}pt;">{{ $value }}</div></div>
                @php($left += $widths[$index])
            @endforeach
        </div>
    @endforeach
    @if($loop->last)
        <div class="total-row"><span style="padding-left: 1pt;">Ընդամենը</span><div class="total-amount" style="font-size: {{ $fit($money($invoice['total_cents']), 29, 10, 8, true) }}pt; padding-right: 1pt;">{{ $money($invoice['total_cents']) }}</div></div>
    @endif
    @if($loop->last)
    <div class="signatures">
        <img class="background" src="{{ $asset('signatures') }}" alt="Պատասխանատու անձանց անունները և ստորագրության տեղերը" style="height: 70.05pt;">
        @foreach(['supplier' => 27.75, 'recipient' => 308.52] as $party => $x)
            <div class="field" style="left: {{ $x }}pt; top: 20.5pt; width: 250pt; height: 12pt; font-family: 'DejaVu Sans', sans-serif; font-weight: bold; font-size: {{ $fit($f[$party.'_representative'], 250, 12, 8, true) }}pt;"><div class="field-content">{{ $f[$party.'_representative'] }}</div></div>
            @if($f[$party.'_signature_at'])
                <div class="field" style="left: {{ $x - 10 }}pt; top: 48.5pt; width: 260pt; height: 18pt; font-family: 'DejaVu Sans', sans-serif; font-size: 12pt;"><div class="field-content">{{ \Carbon\Carbon::parse($f[$party.'_signature_at'])->format('d/m/Y H:i:s') }}</div></div>
            @endif
        @endforeach
    </div>
    @endif
</div>
@endforeach
</body>
</html>
