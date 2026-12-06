<?php

namespace App\Filament\Admin\Pages;

use App\Services\Accounting\InventoryService;
use App\Support\Money;

/**
 * Report rendered from plain table definitions, so the screen and the Excel export share one source.
 * tables(): [['title'?, 'description'?, 'headers' => [...], 'rows' => [['cells' => [...], 'class' => 'head|total|'] ...]]]
 * A cell is a string, an int (fils, shown as money), ['q' => milli-units] (quantity), or ['t' => text, 'url' => link].
 */
abstract class TableReport extends ReportPage
{
    protected static string $view = 'filament.pages.table-report';

    abstract public function tables(): array;

    public function intro(): ?string { return null; }

    /** A percentage cell (null shows a dash). */
    protected static function pct(?float $v, int $dp = 1): array
    {
        return ['t' => $v === null ? '—' : number_format($v, $dp).'%', 'n' => true];
    }

    /** A plain number cell (null shows a dash). */
    protected static function num(?float $v, int $dp = 1): array
    {
        return ['t' => $v === null ? '—' : number_format($v, $dp), 'n' => true];
    }

    /** A difference cell: zero reads as matched, anything else is flagged. */
    protected static function diff(int $fils): array
    {
        return $fils === 0 ? ['t' => '✓', 'n' => true] : ['t' => \App\Support\Money::format($fils), 'n' => true, 'cls' => 'bb-bad'];
    }

    /** Money cell that shows zero as 0.00 (an int cell leaves zero blank). */
    protected static function money(int $fils): array
    {
        return ['t' => \App\Support\Money::format($fils), 'n' => true, 'cls' => $fils < 0 ? 'bb-bad' : ''];
    }

    public static function cellText(mixed $c): string
    {
        return match (true) {
            is_int($c) => $c === 0 ? '' : Money::format($c),
            is_array($c) && array_key_exists('q', $c) => $c['q'] === null ? '' : number_format(InventoryService::qty($c['q']), 3),
            is_array($c) => (string) ($c['t'] ?? ''),
            default => (string) $c,
        };
    }

    public static function cellNumeric(mixed $c): bool
    {
        return is_int($c) || (is_array($c) && (array_key_exists('q', $c) || ($c['n'] ?? false)));
    }

    /** PDF keeps each table with its own title and headers; 'head' rows become sections. */
    protected function pdfTables(): array
    {
        $tables = $this->tables();

        return array_map(fn ($t) => [
            'title' => count($tables) > 1 ? ($t['title'] ?? null) : null,
            'headers' => $t['headers'],
            'empty' => $t['empty'] ?? null,
            'rows' => array_map(fn ($r) => [
                'style' => match ($r['class'] ?? '') { 'head' => 'section', 'total' => 'total', default => '' },
                'cells' => array_map(fn ($c) => match (true) {
                    is_int($c) => $c,
                    is_array($c) && array_key_exists('q', $c) => ['t' => static::cellText($c), 'n' => true],
                    is_array($c) => ['t' => (string) ($c['t'] ?? ''), 'n' => (bool) ($c['n'] ?? false)],
                    default => (string) $c,
                }, $r['cells']),
            ], $t['rows']),
        ], $tables);
    }

    protected function exportRows(): array
    {
        $headers = [];
        $out = [];
        foreach ($this->tables() as $i => $t) {
            if ($i === 0) {
                $headers = $t['headers'];
            } else {
                $out[] = [];
                $out[] = [$t['title'] ?? ''];
                $out[] = $t['headers'];
            }
            foreach ($t['rows'] as $r) {
                $out[] = array_map(fn ($c) => match (true) {
                    is_int($c) => $c,
                    is_array($c) && array_key_exists('q', $c) => $c['q'] === null ? '' : (float) InventoryService::qty($c['q']),
                    default => static::cellText($c),
                }, $r['cells']);
            }
        }

        return [$headers, $out];
    }
}
