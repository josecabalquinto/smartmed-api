<?php

declare(strict_types=1);

namespace MedCount;

use DateTimeImmutable;
use DateTimeZone;

class Clock
{
    private ?DateTimeImmutable $fixedNow;

    public function __construct(?DateTimeImmutable $fixedNow = null)
    {
        $this->fixedNow = $fixedNow?->setTimezone(new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        if ($this->fixedNow !== null) {
            return $this->fixedNow;
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function nowIso(): string
    {
        return self::formatIso($this->now());
    }

    public function setFixedNow(?DateTimeImmutable $fixedNow): void
    {
        $this->fixedNow = $fixedNow?->setTimezone(new DateTimeZone('UTC'));
    }

    public static function formatIso(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function parseIso(string $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
    }
}
