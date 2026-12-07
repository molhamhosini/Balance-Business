<?php

namespace App\Support;

use App\Models\Company;

/**
 * The one PDF layout for reports and lists: header band (logo, company, title, period), styled tables
 * (section / total / grand rows, negatives in brackets, empty columns dropped) and a page footer.
 * tables: [['title'?, 'headers' => [...], 'rows' => [['cells' => [raw values], 'style' => ''|section|sub|total|grand|gap]], 'empty'?]]
 * A raw value is an int (fils), a float (quantity), a string, or ['t' => text, 'n' => numeric?].
 */
class ReportPdf
{
    /** mPDF with the bundled Tajawal font (Arabic and Latin), in the current locale's direction. */
    public static function mpdf(string $format = 'A4', array $margins = []): \Mpdf\Mpdf
    {
        $margins += ['margin_top' => 12, 'margin_bottom' => 16, 'margin_left' => 12, 'margin_right' => 12, 'margin_footer' => 7];
        @mkdir(storage_path('framework/cache/mpdf'), 0775, true);
        $defaults = (new \Mpdf\Config\ConfigVariables)->getDefaults();
        $fonts = (new \Mpdf\Config\FontVariables)->getDefaults();
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => $format, 'tempDir' => storage_path('framework/cache/mpdf'),
            ...$margins,
            'fontDir' => array_merge($defaults['fontDir'], [resource_path('fonts')]),
            'fontdata' => $fonts['fontdata'] + ['tajawal' => ['R' => 'Tajawal-Regular.ttf', 'B' => 'Tajawal-Bold.ttf', 'useOTL' => 0xFF]],
            'default_font' => 'tajawal',
        ]);
        $mpdf->SetDirectionality(app()->getLocale() === 'ar' ? 'rtl' : 'ltr');

        return $mpdf;
    }

    /** Logo size in mm that keeps its proportions: at most $h high and $w wide. */
    public static function logoSize(?string $file, float $h, float $w): array
    {
        $size = $file ? @getimagesize($file) : false;
        if (! $size || ! $size[0] || ! $size[1]) {
            return [$h, $h];
        }
        $ratio = $size[0] / $size[1];
        $lw = min($w, $h * $ratio);

        return [round($lw, 1), round($lw / $ratio, 1)];
    }

    public static function render(Company $company, string $title, array $subtitle, array $tablesIn, ?string $logo = null, ?string $format = null, ?array $chart = null): string
    {
        $tables = [];
        $maxCols = 0;
        foreach ($tablesIn as $t) {
            $headers = array_values($t['headers']);
            $rows = [];
            foreach ($t['rows'] as $r) {
                $rows[] = ['cells' => array_map(fn ($v) => static::cell($v), array_values($r['cells'])), 'style' => $r['style'] ?? ''];
            }
            $cols = max(count($headers), ...array_map(fn ($r) => count($r['cells']), $rows ?: [['cells' => []]]));
            // Pad rows, then drop columns (other than the first) that are empty in every row.
            foreach ($rows as &$r) {
                $r['cells'] = array_pad($r['cells'], $cols, ['t' => '', 'n' => false, 'neg' => false, 'indent' => false, 'blank' => true]);
            }
            unset($r);
            $headers = array_pad($headers, $cols, '');
            $keep = [];
            $numeric = [];
            for ($i = 0; $i < $cols; $i++) {
                $values = array_filter($rows, fn ($r) => $r['style'] !== 'gap' && ! $r['cells'][$i]['blank']);
                if ($i === 0 || $values || ! $rows) {
                    $keep[] = $i;
                }
            }
            $headers = array_values(array_map(fn ($i) => $headers[$i], $keep));
            foreach ($rows as &$r) {
                $r['cells'] = array_values(array_map(fn ($i) => $r['cells'][$i], $keep));
            }
            unset($r);
            foreach ($headers as $j => $h) {
                if (collect($rows)->contains(fn ($r) => $r['cells'][$j]['n'] && $r['cells'][$j]['t'] !== '')) {
                    $numeric[] = $j;
                }
            }
            if ($headers && $headers[0] === '') {
                $headers[0] = __('Description');
            }
            $maxCols = max($maxCols, count($headers));
            $tables[] = ['title' => $t['title'] ?? null, 'headers' => $headers, 'rows' => $rows, 'numeric' => $numeric, 'empty' => $t['empty'] ?? null];
        }

        $html = view('pdf.report', [
            'company' => \App\Support\InvoiceText::name($company, app()->getLocale()) ?: $company->name, 'logo' => $logo, 'trn' => $company->trn, 'address' => $company->address ?? null,
            'title' => $title, 'subtitle' => $subtitle, 'tables' => $tables, 'chart' => $chart,
        ])->render();

        $mpdf = static::mpdf($format ?? ($maxCols > 6 ? 'A4-L' : 'A4'));
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** A chart image sent by the browser, kept only if it really is a PNG of sane size. Returns a data URI. */
    public static function chartPng(?string $dataUri): ?string
    {
        if (! $dataUri || strlen($dataUri) > 8_000_000 || ! str_starts_with($dataUri, 'data:image/png;base64,')) {
            return null;
        }
        $bin = base64_decode(substr($dataUri, 22), true);
        $info = $bin ? @getimagesizefromstring($bin) : false;
        if (! $info || $info[2] !== IMAGETYPE_PNG || $info[0] < 50 || $info[1] < 30 || $info[0] > 6000 || $info[1] > 6000) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($bin);
    }

    public static function cell(mixed $v): array
    {
        if (is_array($v)) { // ['t' => text, 'n' => numeric?]
            $text = (string) ($v['t'] ?? '');
            $num = (bool) ($v['n'] ?? false);
            $neg = $num && str_starts_with($text, '-');

            return ['t' => $neg ? '('.substr($text, 1).')' : $text, 'n' => $num, 'neg' => $neg, 'indent' => false, 'blank' => $text === ''];
        }
        $num = is_int($v) || is_float($v);
        $neg = $num && $v < 0;
        $text = match (true) {
            is_int($v) => $v === 0 ? '' : \App\Support\Money::format(abs($v)),
            is_float($v) => $v == 0 ? '' : number_format(abs($v), 3),
            default => (string) $v,
        };
        if ($neg && $text !== '') {
            $text = '('.$text.')';
        }
        $indent = is_string($v) && str_starts_with($v, '  ');

        return ['t' => static::ltrDates($indent ? trim($text) : $text), 'n' => $num, 'neg' => $neg, 'indent' => $indent, 'blank' => $v === null || $v === ''];
    }

    /** Keep dates (2026-11-30) left-to-right inside Arabic text. */
    public static function ltrDates(string $s): string
    {
        return preg_replace('/\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?/', "\u{202A}$0\u{202C}", $s);
    }
}
