<?php

namespace App\Billing;

/** Ergebnis von FlightTimes::calculate(): Flugtag (Ortszeit), Zeiten in UTC und Minuten eines Flugs. */
final class FlightTimesResult
{
    /** Hält die berechneten Werte (alle Zeiten in UTC). */
    public function __construct(
        public readonly \DateTimeImmutable $flightDate,
        public readonly \DateTimeImmutable $takeoffUtc,
        public readonly \DateTimeImmutable $landingUtc,
        public readonly \DateTimeImmutable $offblockUtc,
        public readonly \DateTimeImmutable $onblockUtc,
        public readonly int $flightMinutes,
        public readonly int $blockMinutes,
        public readonly int $instructorMinutes,
        public readonly int $minutesBefore,
        public readonly int $minutesAfter,
        public readonly bool $continued,
    ) {
    }
}
