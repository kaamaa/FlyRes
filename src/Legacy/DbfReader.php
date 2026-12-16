<?php

namespace App\Legacy;

/**
 * Liest dBASE-Tabellen (.DBF) des Altsystems – Version III und Level 7 (Altsystem nutzt Level 7).
 * Nur lesend, Satz fuer Satz (Generator), damit auch grosse Tabellen wenig Speicher brauchen.
 * Text ist cp1252 und wird nach UTF-8 gewandelt; Nullbytes und Leerzeichen am Ende werden entfernt.
 * Geloeschte Saetze (Markierung "*") werden uebersprungen.
 */
final class DbfReader
{
    /** @var list<array{name: string, type: string, length: int, decimals: int, offset: int}> */
    private array $fields = [];
    private int $records;
    private int $headerLength;
    private int $recordLength;

    /** Oeffnet die Datei und liest den Kopf (Feldbeschreibungen). */
    public function __construct(private readonly string $path)
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            throw new \RuntimeException("Altsystem-Datei nicht lesbar: {$path}");
        }
        try {
            $head = fread($h, 32);
            if (strlen($head) < 32) {
                throw new \RuntimeException("Keine dBASE-Datei: {$path}");
            }
            $version = ord($head[0]);
            ['n' => $this->records, 'hl' => $this->headerLength, 'rl' => $this->recordLength] = unpack('Vn/vhl/vrl', substr($head, 4, 8));
            $level7   = ($version & 0x07) === 4;
            $descLen  = $level7 ? 48 : 32;
            if ($level7) {
                fread($h, 36);   // Sprachtreiber-Name und Reserve
            }
            $offset = 1;          // Byte 0 eines Satzes = Loeschmarkierung
            while (ftell($h) < $this->headerLength - 1) {
                $d = fread($h, $descLen);
                if ($d === '' || $d === false || ord($d[0]) === 0x0D) {
                    break;
                }
                $nameLen = $level7 ? 32 : 11;
                $typePos = $level7 ? 32 : 11;
                $lenPos  = $level7 ? 33 : 16;
                $name    = rtrim(strstr(substr($d, 0, $nameLen) . "\0", "\0", true));
                $len     = ord($d[$lenPos]);
                $this->fields[] = [
                    'name' => strtoupper($name), 'type' => $d[$typePos], 'length' => $len,
                    'decimals' => ord($d[$lenPos + 1]), 'offset' => $offset,
                ];
                $offset += $len;
            }
        } finally {
            fclose($h);
        }
    }

    /** @return list<array{name: string, type: string, length: int, decimals: int, offset: int}> die Felder der Tabelle */
    public function fields(): array
    {
        return $this->fields;
    }

    /** Liefert die Anzahl der Saetze laut Kopf (inklusive geloeschter). */
    public function count(): int
    {
        return $this->records;
    }

    /**
     * Liefert die Saetze einzeln als [FELDNAME => Wert]. Werte sind Strings: Text getrimmt (UTF-8),
     * Zahlen wie gespeichert ("2.91300"), Datum als "JJJJMMTT", logisch als "T"/"F"/"".
     *
     * @param list<string>|null $only nur diese Felder (Grossschreibung egal); null = alle
     * @param bool              $withDeleted auch gelöschte Sätze liefern (dann mit Schlüssel "_deleted" = true)
     * @return \Generator<int, array<string, string>>
     */
    public function rows(?array $only = null, bool $withDeleted = false): \Generator
    {
        $want   = $only === null ? null : array_flip(array_map('strtoupper', $only));
        $fields = array_values(array_filter($this->fields, static fn ($f) => $want === null || isset($want[$f['name']])));
        $h      = fopen($this->path, 'rb');
        try {
            fseek($h, $this->headerLength);
            for ($i = 0; $i < $this->records; $i++) {
                $raw = fread($h, $this->recordLength);
                if ($raw === false || strlen($raw) < $this->recordLength) {
                    break;
                }
                $deleted = $raw[0] === '*';
                if ($deleted && !$withDeleted) {
                    continue;
                }
                $row = $withDeleted ? ['_deleted' => $deleted] : [];
                foreach ($fields as $f) {
                    $v = rtrim(str_replace("\0", '', substr($raw, $f['offset'], $f['length'])));
                    $row[$f['name']] = in_array($f['type'], ['C', 'M'], true) ? mb_convert_encoding($v, 'UTF-8', 'Windows-1252') : trim($v);
                }
                yield $row;
            }
        } finally {
            fclose($h);
        }
    }
}
