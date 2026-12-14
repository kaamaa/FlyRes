<?php

namespace App\Security;

use App\Entities\Users;

/**
 * Passwortregeln fuer neu gesetzte Passwoerter (bestehende bleiben gueltig).
 *
 * Bewusst KEINE Pflicht fuer Ziffern/Sonderzeichen (fuehrt zu "Sommer2026!"), sondern:
 *  1. mindestens Users::PASSWORD_MIN_LENGTH Zeichen,
 *  2. Staerke-Wert (Entropie wie Symfonys PasswordStrengthValidator, aber je Unicode-Zeichen)
 *     nach Abzug bekannter Woerter und Tastatur-/Zahlenfolgen; unter SCORE_OK = zu leicht,
 *  3. keine eigenen Daten (Nutzername, Vor-/Nachname, Mailname, Vereinsname).
 *
 * Die Anzeige Rot/Gelb/Gruen im Browser rechnet dasselbe in public/images/js/password-strength.js.
 * Beide muessen gleich bleiben – tests/Unit/PasswordPolicyTest.php vergleicht sie.
 */
final class PasswordPolicy
{
    /** Ab diesem Wert ist das Passwort in Ordnung (gelb). */
    public const SCORE_OK = 50;
    /** Ab diesem Wert gilt es als stark (gruen). */
    public const SCORE_STRONG = 70;

    /** Sehr haeufige Woerter: zaehlen in der Bewertung nur wie ein einzelnes Zeichen. */
    public const COMMON_WORDS = [
        'passwort', 'password', 'kennwort', 'geheim', 'hallo', 'admin', 'letmein', 'willkommen',
        'welcome', 'sommer', 'winter', 'iloveyou', 'ichliebedich', 'schatz', 'fussball', 'flugschule',
        'flyres', 'test', 'qwertz', 'qwerty', 'asdf', 'master', 'login',
    ];

    /** Folgen, deren Abschnitte ab 4 Zeichen (auch rueckwaerts) nur wie ein Zeichen zaehlen. */
    public const SEQUENCES = [
        'abcdefghijklmnopqrstuvwxyz', '01234567890', 'qwertzuiopü', 'qwertyuiop', 'asdfghjklöä',
        'yxcvbnm', 'zxcvbnm',
    ];

    /**
     * Prueft ein neues Passwort. Leere Liste = in Ordnung.
     *
     * @param list<string|null> $personal eigene Daten (Nutzername, Vorname, Nachname, Mail, Verein)
     * @return list<string> Fehlermeldungen im du-Ton
     */
    public static function validate(string $password, array $personal = []): array
    {
        if (mb_strlen($password) < Users::PASSWORD_MIN_LENGTH) {
            return ['Das Passwort muss mindestens ' . Users::PASSWORD_MIN_LENGTH . ' Zeichen lang sein.'];
        }
        $found = self::personalWordsIn($password, $personal);
        if ($found) {
            return [sprintf('Das Passwort enthält deine eigenen Daten („%s“). Die sind leicht zu erraten – nimm bitte etwas anderes.', $found[0])];
        }
        if (self::score($password, $personal) < self::SCORE_OK) {
            return ['Das Passwort ist leicht zu erraten. Am besten nimmst du einen kurzen Satz oder mehrere Wörter, z. B. „Wolken über Worms“.'];
        }

        return [];
    }

    /** Staerke-Wert (etwa Bits), nach Abzug bekannter Woerter, Folgen und eigener Daten. */
    public static function score(string $password, array $personal = []): float
    {
        $words = array_merge(self::COMMON_WORDS, self::personalWords($personal));
        $chars = self::collapse(mb_str_split($password), $words);

        return self::entropy($chars);
    }

    /** 0 = rot, 1 = gelb, 2 = gruen (fuer Tests; im Browser dieselbe Einteilung). */
    public static function level(string $password, array $personal = []): int
    {
        if (self::validate($password, $personal)) {
            return 0;
        }

        return self::score($password, $personal) >= self::SCORE_STRONG ? 2 : 1;
    }

    /** @return list<string> Woerter ab 4 Zeichen aus den eigenen Daten (klein geschrieben) */
    public static function personalWords(array $personal): array
    {
        $words = [];
        foreach ($personal as $value) {
            $value = mb_strtolower(trim((string) $value));
            if (str_contains($value, '@')) {
                $value = strstr($value, '@', true);
            }
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) as $w) {
                if (mb_strlen($w) >= 4) {
                    $words[$w] = true;
                }
            }
        }

        return array_keys($words);
    }

    /** @return list<string> eigene Woerter, die im Passwort vorkommen */
    private static function personalWordsIn(string $password, array $personal): array
    {
        $lower = mb_strtolower($password);

        return array_values(array_filter(self::personalWords($personal), fn ($w) => str_contains($lower, $w)));
    }

    /**
     * Ersetzt bekannte Woerter und Folgen (ab 4 Zeichen) durch ihr erstes Zeichen.
     *
     * @param list<string> $chars
     * @param list<string> $words klein geschrieben
     * @return list<string>
     */
    private static function collapse(array $chars, array $words): array
    {
        $lower = array_map('mb_strtolower', $chars);
        $n     = count($chars);
        $out   = [];
        $i     = 0;
        while ($i < $n) {
            $skip = 0;
            foreach ($words as $w) {
                $len = mb_strlen($w);
                if ($len > $skip && implode('', array_slice($lower, $i, $len)) === $w) {
                    $skip = $len;
                }
            }
            $seq = self::sequenceLength($lower, $i);
            $skip = max($skip, $seq);
            $out[] = $chars[$i];
            $i += max(1, $skip);
        }

        return $out;
    }

    /** Laenge der Folge (ab 4 Zeichen) ab Position $i, sonst 0. */
    private static function sequenceLength(array $lower, int $i): int
    {
        $best = 0;
        foreach (self::SEQUENCES as $seq) {
            foreach ([$seq, implode('', array_reverse(mb_str_split($seq)))] as $s) {
                $len = 0;
                $pos = mb_strpos($s, $lower[$i] ?? '');
                if ($pos === false) {
                    continue;
                }
                $len = 1;
                while (isset($lower[$i + $len]) && mb_substr($s, $pos + $len, 1) === $lower[$i + $len]) {
                    $len++;
                }
                if ($len >= 4 && $len > $best) {
                    $best = $len;
                }
            }
        }

        return $best;
    }

    /** Entropie wie Symfony PasswordStrengthValidator::estimateStrength, aber je Zeichen statt Byte. */
    private static function entropy(array $chars): float
    {
        $length = count($chars);
        if ($length === 0) {
            return 0.0;
        }
        $unique = array_unique($chars);
        $count  = count($unique);
        $control = $digit = $upper = $lower = $symbol = $other = 0;
        foreach ($unique as $c) {
            $o = mb_ord($c);
            match (true) {
                $o < 32 || $o === 127   => $control = 33,
                $o >= 48 && $o <= 57    => $digit = 10,
                $o >= 65 && $o <= 90    => $upper = 26,
                $o >= 97 && $o <= 122   => $lower = 26,
                $o >= 128               => $other = 128,
                default                 => $symbol = 33,
            };
        }
        $pool = $control + $digit + $upper + $lower + $symbol + $other;

        return $count * log($pool, 2) + ($length - $count) * ($count > 1 ? log($count, 2) : 0);
    }
}
