<?php

namespace App\Billing;

/**
 * Liest und prueft Formulareingaben der Abrechnung. Jede Methode liefert den bereinigten Wert oder
 * traegt eine verstaendliche Fehlermeldung (Du-Form) in $errors ein und liefert null.
 */
final class FormInput
{
    /** @var list<string> gesammelte Fehlermeldungen */
    public array $errors = [];

    /** Liest die Werte eines Formulars (POST-Felder). */
    public function __construct(private readonly array $data)
    {
    }

    /** Liefert, ob beim Lesen Fehler aufgetreten sind. */
    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** Liefert einen getrimmten Text; leer = null. Pflichtfeld: Fehler, wenn leer; zu lang: Fehler. */
    public function text(string $field, string $label, int $maxLen, bool $required = false): ?string
    {
        $v = trim((string) ($this->data[$field] ?? ''));
        if ($v === '') {
            if ($required) {
                $this->errors[] = "Bitte gib {$label} an.";
            }

            return null;
        }
        if (mb_strlen($v) > $maxLen) {
            $this->errors[] = "Bitte kürze die Eingabe auf höchstens {$maxLen} Zeichen ({$label}).";

            return null;
        }

        return $v;
    }

    /** Liefert, ob eine Checkbox angehakt ist. */
    public function flag(string $field): bool
    {
        return (bool) ($this->data[$field] ?? false);
    }

    /** Liefert eine ganze Zahl im Bereich min..max; leer = null (Pflichtfeld: Fehler). */
    public function int(string $field, string $label, int $min, int $max, bool $required = false): ?int
    {
        $v = trim((string) ($this->data[$field] ?? ''));
        if ($v === '') {
            if ($required) {
                $this->errors[] = "Bitte gib {$label} an.";
            }

            return null;
        }
        if (!preg_match('/^-?\d+$/', $v) || (int) $v < $min || (int) $v > $max) {
            $this->errors[] = "{$label} muss eine ganze Zahl zwischen {$min} und {$max} sein.";

            return null;
        }

        return (int) $v;
    }

    /**
     * Liefert eine Dezimalzahl als String mit fester Nachkommazahl (fuer DECIMAL-Spalten).
     * Akzeptiert deutsche Schreibweise: "2,913", "1.234,50", auch "2.913" (Punkt als Komma, wenn
     * kein Komma vorkommt und hoechstens zwei Punkte-Gruppen nicht wie Tausender aussehen).
     */
    public function decimal(string $field, string $label, int $scale, string $min = '0', string $max = '99999999', bool $required = true): ?string
    {
        $raw = trim(str_replace([' ', '€', '%'], '', (string) ($this->data[$field] ?? '')));
        if ($raw === '') {
            if ($required) {
                $this->errors[] = "Bitte gib {$label} an.";
            }

            return null;
        }
        $norm = self::normalizeNumber($raw);
        if ($norm === null) {
            $this->errors[] = "{$label}: \"{$raw}\" ist keine gültige Zahl.";

            return null;
        }
        if ((float) $norm < (float) $min || (float) $norm > (float) $max) {
            $this->errors[] = "{$label} muss zwischen {$min} und {$max} liegen.";

            return null;
        }
        if (self::decimals($norm) > $scale) {
            $this->errors[] = "{$label} darf höchstens {$scale} Nachkommastellen haben.";

            return null;
        }

        return self::pad($norm, $scale);
    }

    /** Bringt "2.5" auf feste Nachkommastellen, z. B. "2.50000" (ohne Gleitkomma-Rundung). */
    public static function pad(string $norm, int $scale): string
    {
        [$int, $frac] = array_pad(explode('.', $norm, 2), 2, '');
        $frac = substr(rtrim($frac, '0'), 0, $scale);

        return $scale === 0 ? $int : $int . '.' . str_pad($frac, $scale, '0');
    }

    /** Liefert ein Datum (Formularfeld type=date, JJJJ-MM-TT, oder TT.MM.JJJJ); leer = null. */
    public function date(string $field, string $label, bool $required = true): ?\DateTimeImmutable
    {
        $v = trim((string) ($this->data[$field] ?? ''));
        if ($v === '') {
            if ($required) {
                $this->errors[] = "Bitte gib {$label} an.";
            }

            return null;
        }
        foreach (['!Y-m-d', '!d.m.Y'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat($fmt, $v);
            if ($d !== false && $d->format(substr($fmt, 1)) === $v) {
                return $d;
            }
        }
        $this->errors[] = "{$label}: \"{$v}\" ist kein gültiges Datum.";

        return null;
    }

    /** Liefert eine Uhrzeit HH:MM; leer = null. */
    public function time(string $field, string $label): ?\DateTimeImmutable
    {
        $v = trim((string) ($this->data[$field] ?? ''));
        if ($v === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!H:i', $v);
        if ($d === false || $d->format('H:i') !== $v) {
            $this->errors[] = "{$label}: \"{$v}\" ist keine gültige Uhrzeit (HH:MM).";

            return null;
        }

        return $d;
    }

    /** Liefert einen ICAO-Code (4 Buchstaben/Ziffern, gross); leer = null. */
    public function icao(string $field, string $label, bool $required = false): ?string
    {
        $v = strtoupper(trim((string) ($this->data[$field] ?? '')));
        if ($v === '') {
            if ($required) {
                $this->errors[] = "Bitte gib {$label} an.";
            }

            return null;
        }
        if (!preg_match('/^[A-Z0-9]{4}$/', $v)) {
            $this->errors[] = "{$label}: \"{$v}\" ist kein ICAO-Code (4 Zeichen, z. B. EDFV).";

            return null;
        }

        return $v;
    }

    /** Liefert einen Wert aus einer festen Auswahl; sonst Fehler. */
    public function choice(string $field, string $label, array $allowed): ?string
    {
        $v = (string) ($this->data[$field] ?? '');
        if (!in_array($v, $allowed, true)) {
            $this->errors[] = "Bitte wähle {$label}.";

            return null;
        }

        return $v;
    }

    /** Wandelt eine deutsch oder englisch geschriebene Zahl in "1234.5" um; ungueltig = null. */
    public static function normalizeNumber(string $raw): ?string
    {
        if (str_contains($raw, ',')) {
            // Deutsch: Punkte sind Tausender, Komma ist Dezimaltrenner
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        }
        if (!preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            return null;
        }

        return $raw;
    }

    /** Liefert die Anzahl Nachkommastellen ohne abschliessende Nullen. */
    private static function decimals(string $norm): int
    {
        $pos = strpos($norm, '.');

        return $pos === false ? 0 : strlen(rtrim(substr($norm, $pos + 1), '0'));
    }
}
