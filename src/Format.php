<?php

/**
 * Turns FHIR values into words: dates, ages, codeable concepts, references, quantities,
 * observation values and lab flags.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class Format
{
    /** A FHIR date or dateTime as "Mar 4, 2026" (or "Mar 2026" / "2026" when that's all there is). */
    public static function date(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }
        if (preg_match('/^\d{4}$/', $value)) {
            return $value;
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $value, $m)) {
            return date('M Y', (int)mktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]));
        }
        $time = strtotime(substr($value, 0, 10));
        return $time === false ? $value : date('M j, Y', $time);
    }

    /** The sortable date part of a FHIR date or dateTime ("" when none). */
    public static function sortKey(mixed $value): string
    {
        return is_string($value) ? substr($value, 0, 19) : '';
    }

    public static function age(mixed $birthDate, ?\DateTimeImmutable $today = null): string
    {
        if (!is_string($birthDate) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $birthDate)) {
            return '';
        }
        $years = (new \DateTimeImmutable(substr($birthDate, 0, 10)))->diff($today ?? new \DateTimeImmutable('today'))->y;
        return $years . ' year' . ($years === 1 ? '' : 's');
    }

    /** A CodeableConcept's text, else its first coding's display or code. */
    public static function concept(mixed $concept): string
    {
        if (!is_array($concept)) {
            return '';
        }
        if (is_string($concept['text'] ?? null) && trim($concept['text']) !== '') {
            return trim($concept['text']);
        }
        foreach (is_array($concept['coding'] ?? null) ? $concept['coding'] : [] as $coding) {
            if (is_array($coding) && is_string($coding['display'] ?? null) && $coding['display'] !== '') {
                return $coding['display'];
            }
        }
        $first = is_array($concept['coding'][0] ?? null) ? $concept['coding'][0] : [];
        return is_string($first['code'] ?? null) ? $first['code'] : '';
    }

    /** The first coding's code within a system, or any first code. */
    public static function code(mixed $concept, ?string $system = null): string
    {
        foreach (is_array($concept['coding'] ?? null) ? $concept['coding'] : [] as $coding) {
            if (is_array($coding) && is_string($coding['code'] ?? null) && ($system === null || ($coding['system'] ?? null) === $system)) {
                return $coding['code'];
            }
        }
        return '';
    }

    /** A Reference's display, else nothing (a bare id means nothing to a patient). */
    public static function reference(mixed $reference): string
    {
        return is_array($reference) && is_string($reference['display'] ?? null) ? $reference['display'] : '';
    }

    public static function quantity(mixed $quantity): string
    {
        if (!is_array($quantity) || !isset($quantity['value']) || !is_numeric($quantity['value'])) {
            return '';
        }
        $unit = is_string($quantity['unit'] ?? null) ? $quantity['unit'] : (is_string($quantity['code'] ?? null) ? $quantity['code'] : '');
        return trim(self::number($quantity['value']) . ' ' . $unit);
    }

    /** A number without trailing zeros: 98.60 -> 98.6, 120.0 -> 120. */
    public static function number(mixed $value): string
    {
        if (!is_numeric($value)) {
            return '';
        }
        $text = rtrim(rtrim(number_format((float)$value, 4, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /** The numeric value of an Observation (or of one of its components), for trends. */
    public static function numeric(array $observation): ?float
    {
        $value = $observation['valueQuantity']['value'] ?? ($observation['valueInteger'] ?? null);
        return is_numeric($value) ? (float)$value : null;
    }

    /** An Observation's (or component's) value in words. */
    public static function value(array $observation): string
    {
        return match (true) {
            isset($observation['valueQuantity']) => self::quantity($observation['valueQuantity']),
            isset($observation['valueCodeableConcept']) => self::concept($observation['valueCodeableConcept']),
            is_string($observation['valueString'] ?? null) => $observation['valueString'],
            is_bool($observation['valueBoolean'] ?? null) => $observation['valueBoolean'] ? 'Yes' : 'No',
            isset($observation['valueInteger']) && is_numeric($observation['valueInteger']) => (string)$observation['valueInteger'],
            is_string($observation['valueDateTime'] ?? null) => self::date($observation['valueDateTime']),
            default => '',
        };
    }

    /** "70–99 mg/dL", or the range's text. */
    public static function range(array $observation): string
    {
        $range = is_array($observation['referenceRange'][0] ?? null) ? $observation['referenceRange'][0] : null;
        if ($range === null) {
            return '';
        }
        if (is_string($range['text'] ?? null) && $range['text'] !== '') {
            return $range['text'];
        }
        $low = is_array($range['low'] ?? null) ? $range['low'] : null;
        $high = is_array($range['high'] ?? null) ? $range['high'] : null;
        $unit = (string)($low['unit'] ?? $high['unit'] ?? '');
        return match (true) {
            $low !== null && $high !== null => trim(self::number($low['value'] ?? '') . '–' . self::number($high['value'] ?? '') . ' ' . $unit),
            $low !== null => trim('at least ' . self::number($low['value'] ?? '') . ' ' . $unit),
            $high !== null => trim('up to ' . self::number($high['value'] ?? '') . ' ' . $unit),
            default => '',
        };
    }

    /**
     * Whether a result is outside its range: from the interpretation code when the lab sent one,
     * else by comparing the value with the reference range. Returns high, low, abnormal or ''.
     */
    public static function flag(array $observation): string
    {
        $code = strtoupper(self::code($observation['interpretation'][0] ?? null));
        if (in_array($code, ['H', 'HH', 'HU', '>'], true)) {
            return 'high';
        }
        if (in_array($code, ['L', 'LL', 'LU', '<'], true)) {
            return 'low';
        }
        if (in_array($code, ['A', 'AA', 'POS', 'DET', 'R'], true)) {
            return 'abnormal';
        }
        if ($code !== '') {
            return '';
        }
        $value = self::numeric($observation);
        $range = is_array($observation['referenceRange'][0] ?? null) ? $observation['referenceRange'][0] : [];
        $low = $range['low']['value'] ?? null;
        $high = $range['high']['value'] ?? null;
        return match (true) {
            $value === null => '',
            is_numeric($high) && $value > (float)$high => 'high',
            is_numeric($low) && $value < (float)$low => 'low',
            default => '',
        };
    }
}
