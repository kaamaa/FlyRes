<?php

namespace App\Billing;

use App\Entity\Billing\TaxiRule;

/**
 * Rechnet aus Start und Landung (UTC, wie im Bordbuch) die Blockzeit eines Flugs: Offblock = Start − Rollzeit
 * vorher (entfällt bei Weiterflug ohne Abstellen), Onblock = Landung + Rollzeit nachher. Die Rollzeit kommt aus
 * der Regel, die am Flugtag gilt (spezifischste zuerst: Flugzeug und Platz, dann Flugzeug, dann Platz, dann
 * allgemein; bei Gleichstand die jüngste). Der Flugtag ist der Tag des Starts in Ortszeit.
 * Lehrerminuten = Blockminuten, wenn die Flugart mit Lehrer ist (Briefing zählt nicht).
 */
final class FlightTimes
{
    public const LOCAL_TZ = 'Europe/Berlin';

    /**
     * @param iterable<TaxiRule> $taxiRules Rollzeit-Regeln des Mandanten
     * @throws \InvalidArgumentException wenn die Landung nicht nach dem Start liegt
     */
    public static function calculate(
        \DateTimeImmutable $takeoffUtc,
        \DateTimeImmutable $landingUtc,
        iterable $taxiRules,
        ?string $depIcao,
        ?int $aircraftId,
        bool $continued,
        bool $withInstructor,
    ): FlightTimesResult {
        $utc      = new \DateTimeZone('UTC');
        $takeoff  = self::asUtc($takeoffUtc);
        $landing  = self::asUtc($landingUtc);
        if ($landing <= $takeoff) {
            throw new \InvalidArgumentException('Die Landung muss nach dem Start liegen.');
        }
        $flightDate = $takeoff->setTimezone(new \DateTimeZone(self::LOCAL_TZ))->setTime(0, 0);
        $rule       = self::taxiRule($taxiRules, $flightDate, $depIcao, $aircraftId);
        $before     = $continued ? 0 : ($rule?->getMinutesBefore() ?? 0);
        $after      = $rule?->getMinutesAfter() ?? 0;
        $flight     = intdiv($landing->getTimestamp() - $takeoff->getTimestamp(), 60);
        $block      = $flight + $before + $after;

        return new FlightTimesResult(
            new \DateTimeImmutable($flightDate->format('Y-m-d')),
            $takeoff,
            $landing,
            $takeoff->modify("-{$before} minutes")->setTimezone($utc),
            $landing->modify("+{$after} minutes")->setTimezone($utc),
            $flight,
            $block,
            $withInstructor ? $block : 0,
            $before,
            $after,
            $continued,
        );
    }

    /** Liefert die am Flugtag gültige, spezifischste Rollzeit-Regel (oder null). */
    public static function taxiRule(iterable $rules, \DateTimeImmutable $flightDate, ?string $depIcao, ?int $aircraftId): ?TaxiRule
    {
        $day  = $flightDate->format('Y-m-d');
        $best = null;
        $bestKey = null;
        foreach ($rules as $r) {
            if ($r->getValidFrom()->format('Y-m-d') > $day) {
                continue;
            }
            if ($r->getAirportIcao() !== null && strtoupper($r->getAirportIcao()) !== strtoupper((string) $depIcao)) {
                continue;
            }
            if ($r->getAircraftId() !== null && $r->getAircraftId() !== $aircraftId) {
                continue;
            }
            $key = [($r->getAircraftId() !== null ? 2 : 0) + ($r->getAirportIcao() !== null ? 1 : 0), $r->getValidFrom()->format('Y-m-d'), $r->getId() ?? 0];
            if ($bestKey === null || $key > $bestKey) {
                [$best, $bestKey] = [$r, $key];
            }
        }

        return $best;
    }

    /** Liest eine Bordbuchzeit „HH:MM“ (auch „HHMM“ oder „H.MM“) an einem Tag als UTC; null bei ungültiger Eingabe. */
    public static function parseUtc(\DateTimeImmutable $day, string $text): ?\DateTimeImmutable
    {
        if (!preg_match('/^\s*(\d{1,2})[:.]?(\d{2})\s*$/', $text, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return new \DateTimeImmutable(sprintf('%s %02d:%02d:00', $day->format('Y-m-d'), $m[1], $m[2]), new \DateTimeZone('UTC'));
    }

    /** Wandelt eine UTC-Zeit in Ortszeit (für die Anzeige neben der Bordbuchzeit). */
    public static function toLocal(\DateTimeImmutable $utc): \DateTimeImmutable
    {
        return self::asUtc($utc)->setTimezone(new \DateTimeZone(self::LOCAL_TZ));
    }

    /** Liefert die Zeit als UTC; eine Zeit ohne Zeitzonenangabe wird als UTC gelesen (so steht sie in der Datenbank). */
    public static function asUtc(\DateTimeImmutable $t): \DateTimeImmutable
    {
        if ($t->getTimezone()->getName() === 'UTC' || $t->getTimezone()->getName() === '+00:00') {
            return $t;
        }

        return new \DateTimeImmutable($t->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
