<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Support\Options;
use App\Support\Perm;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Base for report pages: filters (period, branch), Excel export and print (PDF via the browser).
 * Every figure links down to the ledger or the entry behind it.
 */
abstract class ReportPage extends Page implements HasForms
{
    use InteractsWithForms;

    #[Url] public ?string $from = null;
    #[Url] public ?string $to = null;
    #[Url] public ?string $branch = null;
    #[Url] public ?string $cc = null;

    /** Show the report's chart above the table (pages that define chartData()). */
    #[Url] public bool $chart = false;

    /** PNG of the chart as drawn on screen, sent by the browser with Print / Export / Send (see chart-snapshot). Used once, then cleared. */
    public ?string $chartImage = null;

    /** Show the cost center filter (reports built on journal lines). */
    protected static bool $costCenterFilter = true;

    protected static ?string $reportPermission = Perm::REPORTS_VIEW;

    public static function getNavigationGroup(): ?string { return __('Reports'); }

    public static function canAccess(): bool
    {
        return auth()->user()->can(static::$reportPermission) || (static::$reportPermission === Perm::REPORTS_LIMITED && auth()->user()->can(Perm::REPORTS_VIEW));
    }

    public function mount(): void
    {
        $y = $this->fiscalYear();
        $inYear = ! $y || (now()->toDateString() >= $y->start_date->toDateString() && now()->toDateString() <= $y->end_date->toDateString());
        $this->from ??= $inYear ? now()->startOfMonth()->toDateString() : $y->start_date->toDateString();
        $this->to ??= $inYear ? now()->endOfMonth()->toDateString() : $y->end_date->toDateString();
        $this->form->fill($this->formState() + ['chart' => $this->chart]);
    }

    /** Reports open on the current open fiscal year; any range across years can still be chosen. */
    protected function fiscalYear(): ?\App\Models\FiscalYear
    {
        return once(fn () => $this->company()->currentFiscalYear());
    }

    protected function fiscalStart(): string
    {
        return $this->fiscalYear()?->start_date->toDateString() ?? now()->startOfYear()->toDateString();
    }

    /** Today, or the end of the open year when today is outside it. */
    protected function fiscalTo(): string
    {
        $y = $this->fiscalYear();
        $today = now()->toDateString();

        return $y && ($today > $y->end_date->toDateString() || $today < $y->start_date->toDateString()) ? $y->end_date->toDateString() : $today;
    }

    protected function formState(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'branch' => $this->branch, 'cc' => $this->cc];
    }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('from')->label(__('From'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\DatePicker::make('to')->label(__('To'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('branch')->label(__('Branch'))->options(fn () => Options::branches())->placeholder(__('All branches'))->live(),
            ...(static::$costCenterFilter ? [$this->costCenterField()] : []),
        ];
    }

    protected function costCenterField(): Forms\Components\Select
    {
        return Forms\Components\Select::make('cc')->label(__('Cost center'))->options(fn () => Options::costCenters())->placeholder(__('All cost centers'))->searchable()->live();
    }

    /** Report service with the page's cost center filter applied. */
    protected function reports(): \App\Services\Accounting\ReportService
    {
        return app(\App\Services\Accounting\ReportService::class)->forCostCenter(static::$costCenterFilter && $this->cc ? (int) $this->cc : null);
    }

    public function form(Form $form): Form
    {
        $fields = $this->filterFields();
        if (static::hasChart()) {
            $fields[] = Forms\Components\Checkbox::make('chart')->label(__('Show chart'))->live()->inline(false);
        }

        return $form->schema([Forms\Components\Section::make()->columns(5)->schema($fields)])
            ->statePath(null);
    }

    /** Whether this report has a chart (it overrides chartData()). */
    public static function hasChart(): bool
    {
        return (new \ReflectionMethod(static::class, 'chartData'))->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * The report's chart, drawn when "Show chart" is ticked:
     * ['type' => 'bar'|'line', 'horizontal' => bool, 'stacked' => bool, 'title' => string, 'unit' => string,
     *  'labels' => [...], 'series' => [['label' => string, 'data' => [float ...]] ...]]. Amounts in AED, not fils.
     */
    public function chartData(): ?array { return null; }

    /** The largest $limit rows by absolute value, kept in that order. @param array<int, array{0: string, 1: float}> $pairs */
    protected static function topPairs(array $pairs, int $limit = 10): array
    {
        usort($pairs, fn ($a, $b) => abs($b[1]) <=> abs($a[1]));

        return array_slice(array_values(array_filter($pairs, fn ($p) => $p[1] != 0)), 0, $limit);
    }

    /** A single-series ranking bar chart from [label, value] pairs. */
    protected static function rankingChart(string $title, string $series, array $pairs, int $limit = 10, string $unit = 'AED'): ?array
    {
        $top = static::topPairs($pairs, $limit);

        return $top ? ['type' => 'bar', 'horizontal' => true, 'title' => $title, 'unit' => $unit,
            'labels' => array_column($top, 0), 'series' => [['label' => $series, 'data' => array_column($top, 1)]]] : null;
    }

    protected function company() { return Filament::getTenant(); }

    protected function branchId(): ?int
    {
        $allowed = auth()->user()->allowedBranchIds($this->company()->id);
        $b = $this->branch ? (int) $this->branch : null;
        if ($allowed && (! $b || ! in_array($b, $allowed, true))) {
            return $allowed[0];
        }

        return $b;
    }

    /** [headers[], rows[][]] for Excel. Amounts in rows are fils (int) or strings. */
    abstract protected function exportRows(): array;

    protected function getHeaderActions(): array
    {
        return [
            $this->exportActions(),
            $this->printActions(),
            $this->sendActions(),
        ];
    }

    /** Run an export in one language (ar or en): labels, titles and account / party names follow it. */
    public function inLanguage(string $lang, callable $fn): mixed
    {
        $before = app()->getLocale();
        app()->setLocale(\App\Support\InvoiceText::lang($lang));
        try {
            return $fn();
        } finally {
            app()->setLocale($before);
        }
    }

    /** Excel and PDF, each in Arabic or English. */
    protected function exportActions(): \Filament\Actions\ActionGroup
    {
        $actions = [];
        foreach (\App\Support\InvoiceText::LANGS as $lang => $name) {
            $actions[] = Action::make('pdf_'.$lang)->label(__('Download PDF').' — '.$name)->icon('heroicon-o-document-arrow-down')
                ->action(fn () => $this->inLanguage($lang, fn () => $this->downloadPdf()));
            $actions[] = Action::make('excel_'.$lang)->label(__('Export to Excel').' — '.$name)->icon('heroicon-o-table-cells')
                ->action(fn () => $this->inLanguage($lang, fn () => $this->downloadExcel()));
        }

        $actions = array_map(fn (Action $a) => static::withChartSnapshot($a), $actions);

        return \Filament\Actions\ActionGroup::make($actions)->label(__('Export'))->icon('heroicon-o-arrow-down-tray')->button()->color('gray');
    }

    /** On click, the browser hands the drawn chart (if any) to the page, so the PDF prints it too. */
    public static function chartSnapshotAttributes(): array
    {
        return ['x-on:click' => 'window.bbChartSnap?.($wire)'];
    }

    protected static function withChartSnapshot(Action $action): Action
    {
        return $action->extraAttributes(static::chartSnapshotAttributes());
    }

    /** Print opens the designed PDF in a new tab (Arabic or English), ready for the browser's print. */
    protected function printActions(): \Filament\Actions\ActionGroup
    {
        $actions = [];
        foreach (\App\Support\InvoiceText::LANGS as $lang => $name) {
            $actions[] = Action::make('print_'.$lang)->label($name)->icon('heroicon-o-printer')
                ->action(fn () => $this->inLanguage($lang, fn () => $this->openForPrint()));
        }

        $actions = array_map(fn (Action $a) => static::withChartSnapshot($a), $actions);

        return \Filament\Actions\ActionGroup::make($actions)->label(__('Print'))->icon('heroicon-o-printer')->button()->color('gray');
    }

    public function openForPrint(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        foreach ($disk->files('print-reports') as $old) {
            if ($disk->lastModified($old) < now()->subDay()->timestamp) {
                $disk->delete($old);
            }
        }
        $name = \Illuminate\Support\Str::uuid().'.pdf';
        $disk->put('print-reports/'.$name, $this->pdfBinary());
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('report.print', now()->addHour(), ['file' => $name, 'name' => $this->exportFileName('pdf')]);
        $this->js('window.open('.json_encode($url).', "_blank")');
    }

    /** Period / date line under the title. */
    protected function exportSubtitle(): string
    {
        $parts = [];
        if ($this->from && array_key_exists('from', $this->formState())) {
            $parts[] = __('From').' '.substr((string) $this->from, 0, 10).' '.__('To').' '.substr((string) $this->to, 0, 10);
        } elseif ($this->to) {
            $parts[] = __('As of').' '.substr((string) $this->to, 0, 10);
        }
        if ($this->branch) {
            $parts[] = __('Branch').': '.\App\Models\Branch::find($this->branch)?->name;
        }
        if ($this->cc) {
            $parts[] = __('Cost center').': '.\App\Models\CostCenter::find($this->cc)?->label;
        }

        return implode(' · ', $parts);
    }

    public function downloadPdf()
    {
        $pdf = $this->pdfBinary();

        return response()->streamDownload(fn () => print ($pdf), $this->exportFileName('pdf'), ['Content-Type' => 'application/pdf']);
    }

    protected function exportFileName(string $ext): string
    {
        return str($this->getTitle())->slug().'-'.substr((string) ($this->to ?? now()->toDateString()), 0, 10).'.'.$ext;
    }

    /** PDF built from the same rows as the Excel export (pure PHP, Arabic shaping and RTL). */
    /** Local path of the company logo for mPDF (it reads files directly), or null. */
    protected function logoFile(): ?string
    {
        $file = \App\Support\LogoTrim::file($this->company()->logo_path);

        return $file && is_file($file) ? $file : null;
    }

    /**
     * Tables for the PDF: [['title', 'headers', 'rows' => [['cells' => [raw values], 'style' => ''|section|sub|total|grand|gap]], 'empty']].
     * Built from exportRows(); a row may carry '_style' to set its look, otherwise it is inferred.
     */
    protected function pdfTables(): array
    {
        [$headers, $rows] = $this->exportRows();
        $out = [];
        foreach ($rows as $row) {
            $style = $row['_style'] ?? null;
            $cells = static::plainRow($row);
            $out[] = ['cells' => $cells, 'style' => $style ?? static::inferStyle($cells)];
        }

        return [['title' => null, 'headers' => $headers, 'rows' => $out, 'empty' => null]];
    }

    /** Statements with a comparison column: drop it when the previous period has no figures at all. */
    protected static function withoutEmptyComparison(array $headers, array $rows, int $col = 2): array
    {
        foreach ($rows as $r) {
            if (! empty($r[$col])) {
                return [$headers, $rows];
            }
        }
        unset($headers[$col]);

        return [array_values($headers), array_map(function ($r) use ($col) {
            unset($r[$col]);

            return $r;
        }, $rows)];
    }

    /** Row values without the '_style' marker. */
    public static function plainRow(array $row): array
    {
        unset($row['_style']);

        return array_values($row);
    }

    protected static function inferStyle(array $cells): string
    {
        $filled = array_filter($cells, fn ($v) => $v !== null && $v !== '');
        if (! $filled) {
            return 'gap';
        }
        $texts = array_map(fn ($v) => trim((string) $v), array_filter($filled, 'is_string'));
        foreach ($texts as $t) {
            foreach ([__('Total'), 'Total', 'الإجمالي', 'إجمالي'] as $w) {
                if (str_starts_with($t, $w)) {
                    return 'total';
                }
            }
            if (in_array($t, [__('Opening balance'), __('Closing balance')], true)) {
                return 'sub';
            }
        }
        if (count($filled) === 1 && array_key_first($filled) === 0 && is_string($cells[0])) {
            return 'section';
        }

        return '';
    }

    /** Header lines under the report title: period, branch, cost center... */
    protected function pdfSubtitle(): array
    {
        return array_map(fn ($l) => \App\Support\ReportPdf::ltrDates($l), array_values(array_filter(explode(' · ', $this->exportSubtitle()))));
    }

    public function pdfBinary(): string
    {
        $chart = $this->pdfChart();
        $this->chartImage = null;

        return \App\Support\ReportPdf::render($this->company(), strip_tags((string) $this->getTitle()), $this->pdfSubtitle(), $this->pdfTables(), $this->logoFile(), chart: $chart);
    }

    /** The on-screen chart for the PDF, when "Show chart" is ticked: ['title' => string, 'image' => PNG data URI]. */
    protected function pdfChart(): ?array
    {
        $png = \App\Support\ReportPdf::chartPng($this->chartImage);
        if (! $png || ! $this->chart || ! static::hasChart()) {
            return null;
        }
        return ['title' => $this->chartData()['title'] ?? null, 'image' => $png];
    }

    /** Email (PDF attached) or WhatsApp (link to the PDF) for any report. */
    protected function sendActions(): \Filament\Actions\ActionGroup
    {
        $title = fn () => strip_tags((string) $this->getTitle());
        $message = fn (string $lang = 'ar') => $this->inLanguage($lang, fn () => $title().' — '.$this->company()->name."\n".$this->exportSubtitle());
        $langField = fn () => Forms\Components\ToggleButtons::make('lang')->label(__('Report language'))->inline()->options(\App\Support\InvoiceText::LANGS)->default('ar')->required()->live()
            ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('message', $message((string) $state)));

        return \Filament\Actions\ActionGroup::make([
            Action::make('sendEmail')->label(__('Send by email'))->icon('heroicon-o-envelope')
                ->fillForm(fn () => ['lang' => 'ar', 'message' => $message(), 'excel' => false])
                ->form([
                    $langField(),
                    Forms\Components\TextInput::make('to')->label(__('To'))->email()->required(),
                    Forms\Components\TextInput::make('cc')->label(__('Cc'))->placeholder('a@x.com, b@y.com'),
                    Forms\Components\Textarea::make('message')->label(__('Message'))->rows(4)->required()->extraInputAttributes(['dir' => 'auto']),
                    Forms\Components\Toggle::make('excel')->label(__('Also attach the Excel file')),
                ])
                ->modalSubmitActionLabel(__('Send'))
                ->extraAttributes(static::chartSnapshotAttributes())
                ->action(function (array $data) use ($title) {
                    try {
                        $files = $this->inLanguage($data['lang'] ?? 'ar', function () use ($data) {
                            $files = [$this->exportFileName('pdf') => [$this->pdfBinary(), 'application/pdf']];
                            if ($data['excel'] ?? false) {
                                ob_start();
                                $this->downloadExcel()->sendContent();
                                $files[$this->exportFileName('xlsx')] = [ob_get_clean(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
                            }

                            return $files;
                        });
                        $mail = \Illuminate\Support\Facades\Mail::to($data['to']);
                        if (! empty($data['cc'])) {
                            $mail->cc(array_filter(array_map('trim', explode(',', $data['cc']))));
                        }
                        $mail->send(new \App\Mail\ReportMail($this->inLanguage($data['lang'] ?? 'ar', fn () => $title().' — '.$this->company()->name), $data['message'], $files));
                        \App\Models\AuditLog::record('emailed', null, null, ['report' => $title(), 'to' => $data['to']], null, $this->company()->id);
                        Notification::make()->success()->title(__('Report sent to :to', ['to' => $data['to']]))->send();
                    } catch (\Throwable $e) {
                        report($e);
                        Notification::make()->danger()->title(__('The email could not be sent'))->body(__('Check the mail settings (MAIL_*) in the .env file.').' '.$e->getMessage())->persistent()->send();
                    }
                }),
            Action::make('sendWhatsapp')->label(__('Send by WhatsApp'))->icon('heroicon-o-chat-bubble-left-right')
                ->fillForm(fn () => ['lang' => 'ar', 'message' => $message()])
                ->form([
                    $langField(),
                    Forms\Components\TextInput::make('phone')->label(__('WhatsApp number'))->tel()->helperText(__('Leave empty to choose the contact in WhatsApp.')),
                    Forms\Components\Textarea::make('message')->label(__('Message'))->rows(4)->required()->extraInputAttributes(['dir' => 'auto']),
                ])
                ->modalDescription(__('WhatsApp opens with the message and a link to the PDF (valid :d days). Press send there.', ['d' => self::SHARE_DAYS]))
                ->modalSubmitActionLabel(__('Open WhatsApp'))
                ->extraAttributes(static::chartSnapshotAttributes())
                ->action(function (array $data) use ($title) {
                    $disk = \Illuminate\Support\Facades\Storage::disk('local');
                    foreach ($disk->files('shared-reports') as $old) { // links expire, so the files can go
                        if ($disk->lastModified($old) < now()->subDays(self::SHARE_DAYS + 1)->timestamp) {
                            $disk->delete($old);
                        }
                    }
                    $name = \Illuminate\Support\Str::uuid().'.pdf';
                    [$pdf, $fileName] = $this->inLanguage($data['lang'] ?? 'ar', fn () => [$this->pdfBinary(), $this->exportFileName('pdf')]);
                    \Illuminate\Support\Facades\Storage::disk('local')->put('shared-reports/'.$name, $pdf);
                    $link = \Illuminate\Support\Facades\URL::temporarySignedRoute('report.shared', now()->addDays(self::SHARE_DAYS), ['file' => $name, 'name' => $fileName]);
                    \App\Models\AuditLog::record('whatsapp', null, null, ['report' => $title(), 'phone' => $data['phone'] ?? null], null, $this->company()->id);
                    $url = 'https://wa.me/'.\App\Services\Accounting\InvoiceSharing::normalizePhone($data['phone'] ?? '').'?text='.rawurlencode($data['message']."\n".$link);
                    $this->js('window.open('.json_encode($url).', "_blank")');
                }),
        ])->label(__('Send'))->icon('heroicon-o-paper-airplane')->button()->color('success');
    }

    public const SHARE_DAYS = 30;

    public function downloadExcel()
    {
        [$headers, $rows] = $this->exportRows();
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setRightToLeft(app()->getLocale() === 'ar');
        $sheet->setTitle(mb_substr(trim(str_replace(['\\', '/', '?', '*', ':', '[', ']'], '-', strip_tags((string) $this->getTitle())), " '"), 0, 30));
        $sub = $this->exportSubtitle();
        $sheet->fromArray([[$this->company()->name.' — '.$this->getTitle()], [$sub], $headers], null, 'A1');
        $r = 4;
        foreach ($rows as $row) {
            $sheet->fromArray(array_map(fn ($v) => is_int($v) ? $v / 100 : $v, static::plainRow($row)), null, 'A'.$r++);
        }
        $sheet->getStyle('A3:'.$sheet->getHighestColumn().'3')->getFont()->setBold(true);
        foreach (range('A', $sheet->getHighestColumn()) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $file = str($this->getTitle())->slug().'-'.$this->from.'.xlsx';

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $file);
    }
}
