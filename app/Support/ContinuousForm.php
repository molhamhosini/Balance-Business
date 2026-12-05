<?php

namespace App\Support;

/**
 * Layout of the invoice on pre-printed continuous paper (9.5 x 11 in, tractor feed, 3-part carbonless).
 * One set of positions (mm from the top and from the reading-start edge) drives both outputs:
 * the colored form sent to the print shop and the data-only print for the dot matrix printer.
 */
class ContinuousForm
{
    public const WIDTH = 241.3;   // 9.5 in

    public const HEIGHT = 279.4;  // 11 in

    public const MARGIN = 14.0;   // tractor strips (12.7 mm) + a little air

    public const ROWS = 15;       // item lines per sheet

    public const ROW_H = 7.0;

    public const TABLE_TOP = 84.0;

    public const HEAD_H = 9.0;

    /** Item table columns, from the reading-start edge: key => width (mm). They add up to the inner width. */
    public const COLS = ['no' => 8, 'description' => 75.3, 'qty' => 22, 'unit_price' => 22, 'net' => 24, 'rate' => 12, 'vat' => 22, 'line_total' => 28];

    public static function inner(): float { return self::WIDTH - 2 * self::MARGIN; }

    /** Column start positions (mm from the start edge of the page). */
    public static function columns(): array
    {
        $x = self::MARGIN;
        $out = [];
        foreach (self::COLS as $k => $w) {
            $out[$k] = ['x' => $x, 'w' => $w];
            $x += $w;
        }

        return $out;
    }

    public static function rowTop(int $i): float
    {
        return self::TABLE_TOP + self::HEAD_H + $i * self::ROW_H;
    }

    public static function tableBottom(): float
    {
        return self::rowTop(self::ROWS);
    }

    /** Sheets of item lines: at least one, ROWS lines each. */
    public static function sheets(iterable $lines): array
    {
        $chunks = collect($lines)->values()->chunk(self::ROWS)->map->values()->all();

        return $chunks ?: [collect()];
    }
}
