<?php

namespace App\Tests\Unit\Billing;

use App\Billing\FlightLog;
use PHPUnit\Framework\TestCase;

/** Zerlegen des Zeitfelds der Flugbuch-Arbeitsliste („Start Landung") in zwei Uhrzeiten. */
final class FlightLogSplitTimesTest extends TestCase
{
    /** Übliche Schreibweisen ergeben Start und Landung; alles andere null. */
    public function testSplit(): void
    {
        self::assertSame(['0905', '0950'], FlightLog::splitTimes('0905 0950'));
        self::assertSame(['09:05', '09:50'], FlightLog::splitTimes(' 09:05 - 09:50 '));
        self::assertSame(['0905', '0950'], FlightLog::splitTimes('0905/0950'));
        self::assertSame(['0905', '0950'], FlightLog::splitTimes('09050950'));
        self::assertSame(['905', '950'], FlightLog::splitTimes('905 950'));
        self::assertSame(['9.05', '9.50'], FlightLog::splitTimes('9.05–9.50'));
        self::assertNull(FlightLog::splitTimes('0905'));
        self::assertNull(FlightLog::splitTimes('0905 0950 1000'));
    }
}
