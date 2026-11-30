<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class SchoolTime
{
    public const TIMEZONE = 'Europe/Skopje';

    public static function parse(string $value): CarbonImmutable
    {
        $value = str_replace('T', ' ', $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
            $value .= ':00';
        }

        $utc = new DateTimeZone('UTC');
        $wallTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $utc);
        if (!$wallTime || $wallTime->format('Y-m-d H:i:s') !== $value) {
            throw new InvalidArgumentException('Enter a valid Skopje date and time.');
        }

        $zone = new DateTimeZone(self::TIMEZONE);
        $timestamp = $wallTime->getTimestamp();
        $transitions = $zone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $instant = (new DateTimeImmutable('@' . ($timestamp - $offset)))->setTimezone($zone);
            if ($instant->format('Y-m-d H:i:s') === $value) {
                $matches[] = $instant;
            }
        }

        if (count($matches) !== 1) {
            throw new InvalidArgumentException('This Skopje time does not exist or occurs twice due to a clock change. Choose another time.');
        }

        return CarbonImmutable::instance($matches[0]);
    }

    public static function validTimezone(?string $timezone): bool
    {
        return $timezone !== null && in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }
}
