<?php

/**
 * A small inline SVG trend line for a series of readings. Drawn on the server, so it needs no
 * script and prints.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class Sparkline
{
    /**
     * @param list<float> $values oldest first
     * @param array{float, float}|null $band a reference range to shade, low and high
     */
    public static function svg(array $values, string $label, ?array $band = null, int $width = 140, int $height = 32): string
    {
        $values = array_values(array_slice($values, -24));
        if (count($values) < 2) {
            return '';
        }
        $all = $band !== null ? array_merge($values, $band) : $values;
        $min = min($all);
        $max = max($all);
        $span = $max - $min ?: 1.0;
        $pad = 3;
        $x = static fn(int $i): float => $pad + $i * ($width - 2 * $pad) / (count($values) - 1);
        $y = static fn(float $v): float => $height - $pad - ($v - $min) * ($height - 2 * $pad) / $span;
        $points = [];
        foreach ($values as $i => $value) {
            $points[] = sprintf('%.1f,%.1f', $x($i), $y($value));
        }
        $shade = '';
        if ($band !== null) {
            $top = $y(max($band));
            $shade = sprintf('<rect class="spark-band" x="0" y="%.1f" width="%d" height="%.1f"/>', $top, $width, max(1.0, $y(min($band)) - $top));
        }
        $last = end($points);
        return sprintf(
            '<svg class="spark" viewBox="0 0 %1$d %2$d" width="%1$d" height="%2$d" role="img" aria-label="%3$s">%4$s<polyline points="%5$s"/><circle cx="%6$s" cy="%7$s" r="2.5"/></svg>',
            $width,
            $height,
            h($label),
            $shade,
            implode(' ', $points),
            explode(',', (string)$last)[0],
            explode(',', (string)$last)[1]
        );
    }
}
