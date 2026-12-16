<?php

namespace App\Tests\Unit\Billing;

use App\Billing\FormInput;
use PHPUnit\Framework\TestCase;

/** Formulareingaben der Abrechnung: Zahlen, Datum, ICAO, Pflichtfelder. */
final class FormInputTest extends TestCase
{
    /** Deutsche und englische Schreibweise werden zu festen Nachkommastellen. */
    public function testDecimalAcceptsGermanAndEnglish(): void
    {
        $in = new FormInput(['a' => '2,913', 'b' => '1.234,5', 'c' => '0.63', 'd' => ' 49 € ']);
        self::assertSame('2.91300', $in->decimal('a', 'Preis', 5));
        self::assertSame('1234.50', $in->decimal('b', 'Preis', 2));
        self::assertSame('0.63000', $in->decimal('c', 'Preis', 5));
        self::assertSame('49.00', $in->decimal('d', 'Preis', 2));
        self::assertFalse($in->hasErrors());
    }

    /** Zu viele Nachkommastellen, Buchstaben und Bereichsfehler ergeben Meldungen. */
    public function testDecimalErrors(): void
    {
        $in = new FormInput(['a' => '1,123456', 'b' => 'abc', 'c' => '-1', 'e' => '']);
        self::assertNull($in->decimal('a', 'Preis', 5));
        self::assertNull($in->decimal('b', 'Preis', 5));
        self::assertNull($in->decimal('c', 'Preis', 5));
        self::assertNull($in->decimal('e', 'Preis', 5));
        self::assertCount(4, $in->errors);
    }

    /** Datum in beiden Formaten; ungueltige Tage werden abgelehnt. */
    public function testDate(): void
    {
        $in = new FormInput(['a' => '2026-04-01', 'b' => '01.04.2026', 'c' => '31.02.2026']);
        self::assertSame('2026-04-01', $in->date('a', 'Datum')->format('Y-m-d'));
        self::assertSame('2026-04-01', $in->date('b', 'Datum')->format('Y-m-d'));
        self::assertNull($in->date('c', 'Datum'));
        self::assertCount(1, $in->errors);
    }

    /** ICAO wird grossgeschrieben, falsche Laenge abgelehnt, leer erlaubt. */
    public function testIcao(): void
    {
        $in = new FormInput(['a' => 'edfv', 'b' => 'EDF', 'c' => '']);
        self::assertSame('EDFV', $in->icao('a', 'Platz'));
        self::assertNull($in->icao('b', 'Platz'));
        self::assertNull($in->icao('c', 'Platz'));
        self::assertCount(1, $in->errors);
    }

    /** Pflichttext, Laenge und ganze Zahlen. */
    public function testTextAndInt(): void
    {
        $in = new FormInput(['n' => '  Standard ', 'l' => str_repeat('x', 61), 'i' => '5', 'j' => '5,5']);
        self::assertSame('Standard', $in->text('n', 'einen Namen', 60, true));
        self::assertNull($in->text('l', 'Der Name', 60));
        self::assertNull($in->text('fehlt', 'einen Namen', 60, true));
        self::assertSame(5, $in->int('i', 'Minuten', 0, 60));
        self::assertNull($in->int('j', 'Minuten', 0, 60));
        self::assertCount(3, $in->errors);
    }
}
