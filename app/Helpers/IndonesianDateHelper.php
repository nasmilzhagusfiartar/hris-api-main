<?php

namespace App\Helpers;

use Carbon\Carbon;

class IndonesianDateHelper
{
    private const MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public static function formatDate(Carbon|string|null $date): string
    {
        if (! $date) {
            return '—';
        }

        $c = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);
        $month = self::MONTHS[(int) $c->format('n')] ?? $c->format('F');

        return sprintf('%d %s %s', (int) $c->format('j'), $month, $c->format('Y'));
    }

    public static function formatMonthYear(Carbon|string|null $date): string
    {
        if (! $date) {
            return '—';
        }

        $c = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);
        $month = self::MONTHS[(int) $c->format('n')] ?? $c->format('F');

        return sprintf('%s %s', $month, $c->format('Y'));
    }

    public static function formatRange(Carbon|string|null $start, Carbon|string|null $end): string
    {
        if (! $start && ! $end) {
            return '—';
        }
        if ($start && $end) {
            return self::formatDate($start).' – '.self::formatDate($end);
        }

        return self::formatDate($start ?: $end);
    }

    public static function formatDateTimeWib(Carbon|string|null $date = null): string
    {
        $c = $date
            ? ($date instanceof Carbon ? $date->copy()->setTimezone('Asia/Jakarta') : Carbon::parse($date)->setTimezone('Asia/Jakarta'))
            : Carbon::now('Asia/Jakarta');

        return self::formatDate($c).', '.$c->format('H:i').' WIB';
    }
}
