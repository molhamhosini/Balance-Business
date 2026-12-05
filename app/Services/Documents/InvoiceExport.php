<?php

namespace App\Services\Documents;

use App\Models\Company;
use App\Models\Invoice;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** PDF of one invoice, and PDF / Excel of an invoice list (same layout as the report exports). */
class InvoiceExport
{
    public static function logoFile(Company $c): ?string
    {
        $file = \App\Support\LogoTrim::file($c->logo_path);

        return $file && is_file($file) ? $file : null;
    }

    protected static function mpdf(string $format, string $dir = 'rtl'): \Mpdf\Mpdf
    {
        $mpdf = \App\Support\ReportPdf::mpdf($format, ['margin_top' => 10, 'margin_bottom' => 18, 'margin_footer' => 6, 'margin_left' => 10, 'margin_right' => 10]);
        $mpdf->SetDirectionality($dir);

        return $mpdf;
    }

    public static function invoicePdf(Invoice $inv, string $lang = 'ar'): string
    {
        $lang = \App\Support\InvoiceText::lang($lang);
        $inv->loadMissing(['company', 'branch', 'party', 'lines.taxCode', 'lines.item', 'original']);
        $mpdf = static::mpdf('A4', $lang === 'en' ? 'ltr' : 'rtl');
        $mpdf->SetTitle($inv->display_number);
        $logo = static::logoFile($inv->company);
        if ($logo) { // faint logo watermark in the middle of every page
            [$w, $h] = \App\Support\ReportPdf::logoSize($logo, 120, 120);
            $mpdf->SetWatermarkImage($logo, 0.07, [$w, $h], 'P');
            $mpdf->showWatermarkImage = true;
        }
        $mpdf->WriteHTML(view('pdf.invoice', ['inv' => $inv, 'lang' => $lang, 'logo' => $logo])->render());

        return $mpdf->Output('', 'S');
    }

    public static function fileName(Invoice $inv, string $ext = 'pdf', string $lang = 'ar'): string
    {
        return str_replace(['/', '\\', ' '], '-', $inv->display_number).($lang === 'en' ? '-en' : '').'.'.$ext;
    }

    /** @return array{0: array<int,string>, 1: array<int,array<int,mixed>>} money as int fils, totals row last */
    public static function listRows(Collection $invoices, callable $kindLabel, array $statusLabels, string $partyLabel): array
    {
        $headers = [__('Number'), __('Type'), $partyLabel, __('Date'), __('Due date'), __('Untaxed amount'), __('VAT'), __('Total'), __('Amount due'), __('Status')];
        $rows = [];
        $t = [0, 0, 0, 0];
        foreach ($invoices as $inv) {
            $sign = str_ends_with($inv->kind, '_return') ? -1 : 1;
            $vals = [Money::toCents($inv->subtotal), Money::toCents($inv->tax_total), Money::toCents($inv->total), $inv->openCents()];
            if (! in_array($inv->status, ['draft', 'cancelled'], true) && ! $inv->isQuotation()) {
                foreach ($vals as $i => $v) {
                    $t[$i] += $sign * $v;
                }
            }
            $state = $inv->status === 'posted' ? $inv->paymentState() : $inv->status;
            $rows[] = [$inv->display_number, $kindLabel($inv->kind), (string) $inv->party?->name_ar, $inv->date?->format('Y-m-d'), (string) $inv->due_date?->format('Y-m-d'),
                ...array_map(fn ($v) => $sign * $v, $vals), $statusLabels[$state] ?? $state];
        }
        $rows[] = [__('Total').' ('.count($invoices).')', '', '', '', '', ...$t, ''];

        return [$headers, $rows];
    }

    public static function listPdf(Company $c, string $title, string $subtitle, array $headers, array $rows): string
    {
        $last = array_key_last($rows);
        $out = array_map(fn ($k) => ['cells' => array_values($rows[$k]), 'style' => $k === $last ? 'total' : ''], array_keys($rows));
        $sub = array_map(fn ($l) => \App\Support\ReportPdf::ltrDates($l), array_values(array_filter(explode(' · ', $subtitle))));

        return \App\Support\ReportPdf::render($c, $title, $sub, [['headers' => $headers, 'rows' => $out]], static::logoFile($c), 'A4-L');
    }

    public static function listExcel(Company $c, string $title, string $subtitle, array $headers, array $rows): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setRightToLeft(app()->getLocale() === 'ar');
        $sheet->setTitle(mb_substr(trim(str_replace(['\\', '/', '?', '*', ':', '[', ']'], '-', $title), " '"), 0, 30));
        $sheet->fromArray([[$c->name.' — '.$title], [$subtitle], $headers], null, 'A1');
        $r = 4;
        foreach ($rows as $row) {
            $sheet->fromArray(array_map(fn ($v) => is_int($v) ? $v / 100 : $v, $row), null, 'A'.$r++);
        }
        $last = $r - 1;
        $sheet->getStyle('A3:J3')->getFont()->setBold(true);
        $sheet->getStyle("A{$last}:J{$last}")->getFont()->setBold(true);
        $sheet->getStyle("F4:I{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        ob_start();
        (new Xlsx($book))->save('php://output');

        return ob_get_clean();
    }
}
