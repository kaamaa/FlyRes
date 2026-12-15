<?php

namespace App\Backup;

/**
 * Verschluesselung der Backups mit libsodium, nach dem Prinzip "Schloss und Schluessel":
 *  - Auf dem Server liegt nur der OEFFENTLICHE Schluessel (BACKUP_PUBLIC_KEY). Damit kann er
 *    verschluesseln, aber nichts entschluesseln – auch nicht, wenn der Server uebernommen wird.
 *  - Der GEHEIME Schluessel liegt nur beim Admin (Passwort-Manager, Ausdruck).
 *
 * Je Datei ein zufaelliger Dateischluessel (XChaCha20-Poly1305, secretstream, 1-MB-Bloecke),
 * der mit crypto_box_seal fuer den oeffentlichen Schluessel versiegelt wird.
 * Dateiformat: "FRBK1" | Laenge(2) | versiegelter Schluessel | Stream-Kopf(24) | Bloecke (Laenge(4) | Daten).
 * Der letzte Block traegt die Markierung FINAL – eine abgeschnittene Datei wird erkannt.
 */
final class BackupCrypto
{
    private const MAGIC = 'FRBK1';
    private const CHUNK = 1048576;

    /** @return array{public:string, secret:string} base64 */
    public static function keypair(): array
    {
        $pair = sodium_crypto_box_keypair();

        return [
            'public' => base64_encode(sodium_crypto_box_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_box_secretkey($pair) . sodium_crypto_box_publickey($pair)),
        ];
    }

    public static function encryptFile(string $in, string $out, string $publicKeyB64): void
    {
        $public = base64_decode($publicKeyB64, true);
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new \RuntimeException('BACKUP_PUBLIC_KEY ist ungueltig (kein oeffentlicher Schluessel).');
        }
        $key    = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $sealed = sodium_crypto_box_seal($key, $public);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);

        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        try {
            fwrite($dst, self::MAGIC . pack('n', strlen($sealed)) . $sealed . $header);
            $chunk = fread($src, self::CHUNK);
            do {
                $next  = fread($src, self::CHUNK);
                $final = $next === '' || $next === false;
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push(
                    $state, (string) $chunk, '',
                    $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE
                );
                fwrite($dst, pack('N', strlen($cipher)) . $cipher);
                $chunk = $next;
            } while (!$final);
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    public static function decryptFile(string $in, string $out, string $secretKeyB64): void
    {
        $pair = base64_decode(trim($secretKeyB64), true);
        if ($pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            throw new \RuntimeException('Der geheime Schluessel ist ungueltig.');
        }
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        try {
            if (fread($src, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new \RuntimeException('Keine FlyRes-Backup-Datei (Kennung fehlt).');
            }
            $len = unpack('n', (string) fread($src, 2))[1];
            $key = sodium_crypto_box_seal_open((string) fread($src, $len), $pair);
            if ($key === false) {
                throw new \RuntimeException('Falscher Schluessel – diese Datei wurde fuer einen anderen Schluessel verschluesselt.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string) fread($src, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
            sodium_memzero($key);

            $done = false;
            while (!$done) {
                $head = fread($src, 4);
                if ($head === false || strlen($head) < 4) {
                    throw new \RuntimeException('Datei ist unvollstaendig (Ende fehlt).');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, (string) fread($src, unpack('N', $head)[1]));
                if ($result === false) {
                    throw new \RuntimeException('Datei ist beschaedigt oder wurde veraendert.');
                }
                [$plain, $tag] = $result;
                fwrite($dst, $plain);
                $done = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } finally {
            fclose($src);
            fclose($dst);
        }
    }
}
