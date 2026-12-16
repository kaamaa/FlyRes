<?php

namespace App\Tests\Support;

/**
 * Schreibt kleine dBASE-Dateien im Format Level 7 (wie im Altsystem, Feldnamen bis 31 Zeichen) fuer Tests.
 * Nur Textfelder "C" – Zahlen und Datum als Text reichen, weil DbfReader alle Werte als String liefert.
 */
final class DbfWriter
{
    /**
     * Legt die Datei an. Feldlaengen ergeben sich aus dem laengsten Wert (mind. 1).
     *
     * @param list<string>                $fields Feldnamen
     * @param list<array<string, string>> $rows   Saetze als [Feld => Wert]; Schluessel "_deleted" markiert geloescht
     */
    public static function write(string $path, array $fields, array $rows): void
    {
        $len = [];
        foreach ($fields as $f) {
            $len[$f] = 1;
            foreach ($rows as $r) {
                $len[$f] = max($len[$f], strlen(mb_convert_encoding((string) ($r[$f] ?? ''), 'Windows-1252', 'UTF-8')));
            }
        }
        $recLen = 1 + array_sum($len);
        $hdrLen = 32 + 36 + 48 * count($fields) + 1;
        $out = str_pad(pack('C4Vvv', 0x04, 126, 12, 16, count($rows), $hdrLen, $recLen), 32, "\0");
        $out .= str_repeat("\0", 36);   // Sprachtreiber und Reserve
        foreach ($fields as $f) {
            $out .= str_pad($f, 32, "\0") . 'C' . chr($len[$f]) . "\0" . str_repeat("\0", 13);
        }
        $out .= "\r";
        foreach ($rows as $r) {
            $out .= !empty($r['_deleted']) ? '*' : ' ';
            foreach ($fields as $f) {
                $out .= str_pad(mb_convert_encoding((string) ($r[$f] ?? ''), 'Windows-1252', 'UTF-8'), $len[$f]);
            }
        }
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $out . "\x1A");
    }
}
