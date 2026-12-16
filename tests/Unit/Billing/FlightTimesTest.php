<?php

namespace App\Tests\Unit\Billing;

use App\Billing\FlightTimes;
use App\Entity\Billing\TaxiRule;
use PHPUnit\Framework\TestCase;

/** Blockzeit aus Bordbuch-Zeiten (UTC) mit Rollzeit-Regel, Weiterflug, Lehrerminuten, Flugtag in Ortszeit. */
final class FlightTimesTest extends TestCase
{
    /** Rollzeit-Regeln wie beim Mandanten ASW (2/1 ab 2013, 3/2 ab 02/2021, 5/2 ab 11/2026). */
    private function rules(): array
    {
        return [
            new TaxiRule(1, new \DateTimeImmutable('2013-01-01'), 2, 1),
            new TaxiRule(1, new \DateTimeImmutable('2021-02-01'), 3, 2),
            new TaxiRule(1, new \DateTimeImmutable('2026-11-01'), 5, 2),
        ];
    }

    /** Liest „Tag HH:MM“ als UTC. */
    private function utc(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
    }

    /** Beispiel aus dem Altsystem (2013): Start 12:00, Landung 12:54 → Offblock 11:58, Onblock 12:55, 57 Min. */
    public function testLegacyExample(): void
    {
        $t = FlightTimes::calculate($this->utc('2013-01-06 12:00'), $this->utc('2013-01-06 12:54'), $this->rules(), 'EDFV', 1, false, false);
        self::assertSame(54, $t->flightMinutes);
        self::assertSame(57, $t->blockMinutes);
        self::assertSame('11:58', $t->offblockUtc->format('H:i'));
        self::assertSame('12:55', $t->onblockUtc->format('H:i'));
        self::assertSame(0, $t->instructorMinutes);
    }

    /** Heutige Regel 5/2; mit Lehrer = Blockminuten; Weiterflug ohne Abstellen ohne Zuschlag vorher. */
    public function testCurrentRuleInstructorAndContinued(): void
    {
        $t = FlightTimes::calculate($this->utc('2026-12-01 09:10'), $this->utc('2026-12-01 10:00'), $this->rules(), 'EDFV', 1, false, true);
        self::assertSame(57, $t->blockMinutes);
        self::assertSame(57, $t->instructorMinutes);
        $c = FlightTimes::calculate($this->utc('2026-12-01 10:02'), $this->utc('2026-12-01 10:30'), $this->rules(), 'EDFV', 1, true, true);
        self::assertSame(30, $c->blockMinutes, '28 Flug + 0 vorher + 2 nachher');
        self::assertSame('10:02', $c->offblockUtc->format('H:i'));
    }

    /** Flugtag ist der Tag in Ortszeit: 23:30 UTC im Sommer ist schon der nächste Tag. */
    public function testFlightDateIsLocal(): void
    {
        $t = FlightTimes::calculate($this->utc('2026-07-04 22:30'), $this->utc('2026-07-04 23:10'), $this->rules(), 'EDFV', 1, false, false);
        self::assertSame('2026-07-05', $t->flightDate->format('Y-m-d'));
        self::assertSame('00:30', FlightTimes::toLocal($t->takeoffUtc)->format('H:i'));
        $w = FlightTimes::calculate($this->utc('2026-01-10 09:00'), $this->utc('2026-01-10 09:30'), $this->rules(), 'EDFV', 1, false, false);
        self::assertSame('10:00', FlightTimes::toLocal($w->takeoffUtc)->format('H:i'), 'Winter UTC+1');
    }

    /** Spezifischere Regel (Flugzeug, Platz) geht vor; Regel aus der Zukunft zählt nicht. */
    public function testRuleSelection(): void
    {
        $rules   = $this->rules();
        $rules[] = new TaxiRule(1, new \DateTimeImmutable('2020-01-01'), 8, 4, 'EDFM');
        $rules[] = new TaxiRule(1, new \DateTimeImmutable('2020-01-01'), 1, 1, null, 7);
        $day = new \DateTimeImmutable('2026-12-01');
        self::assertSame(8, FlightTimes::taxiRule($rules, $day, 'EDFM', 1)->getMinutesBefore());
        self::assertSame(1, FlightTimes::taxiRule($rules, $day, 'EDFM', 7)->getMinutesBefore(), 'Flugzeug vor Platz');
        self::assertSame(5, FlightTimes::taxiRule($rules, $day, 'EDFV', 1)->getMinutesBefore());
        self::assertSame(3, FlightTimes::taxiRule($rules, new \DateTimeImmutable('2026-10-31'), 'EDFV', 1)->getMinutesBefore());
        self::assertNull(FlightTimes::taxiRule([], $day, 'EDFV', 1));
    }

    /** Eingabe „HH:MM“, „HHMM“, „H.MM“; Unsinn ergibt null; Landung vor Start wird abgelehnt. */
    public function testParseAndInvalid(): void
    {
        $d = new \DateTimeImmutable('2026-12-01');
        self::assertSame('2026-12-01 09:05', FlightTimes::parseUtc($d, '0905')->format('Y-m-d H:i'));
        self::assertSame('09:05', FlightTimes::parseUtc($d, '9.05')->format('H:i'));
        self::assertSame('UTC', FlightTimes::parseUtc($d, '09:05')->getTimezone()->getName());
        self::assertNull(FlightTimes::parseUtc($d, '25:00'));
        self::assertNull(FlightTimes::parseUtc($d, 'abc'));
        $this->expectException(\InvalidArgumentException::class);
        FlightTimes::calculate($this->utc('2026-12-01 10:00'), $this->utc('2026-12-01 09:00'), [], 'EDFV', 1, false, false);
    }
}
