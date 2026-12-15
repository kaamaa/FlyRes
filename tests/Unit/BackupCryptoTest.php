<?php

namespace App\Tests\Unit;

use App\Backup\BackupCrypto;
use PHPUnit\Framework\TestCase;

final class BackupCryptoTest extends TestCase
{
    private array $tmp = [];

    protected function tearDown(): void
    {
        array_map(fn ($f) => @unlink($f), $this->tmp);
    }

    private function file(string $content = ''): string
    {
        $f = $this->tmp[] = tempnam(sys_get_temp_dir(), 'frbk');
        file_put_contents($f, $content);

        return $f;
    }

    public function testRoundTripSmallAndMultiChunk(): void
    {
        $keys = BackupCrypto::keypair();
        foreach (['', 'kurz', random_bytes(2_500_000)] as $plain) {
            $in = $this->file($plain);
            $enc = $this->file();
            $out = $this->file();
            BackupCrypto::encryptFile($in, $enc, $keys['public']);
            self::assertStringNotContainsString('kurz', (string) file_get_contents($enc));
            BackupCrypto::decryptFile($enc, $out, $keys['secret']);
            self::assertSame($plain, file_get_contents($out));
        }
    }

    public function testWrongKeyIsRejected(): void
    {
        $in = $this->file('geheim');
        $enc = $this->file();
        BackupCrypto::encryptFile($in, $enc, BackupCrypto::keypair()['public']);

        $this->expectExceptionMessage('Falscher Schluessel');
        BackupCrypto::decryptFile($enc, $this->file(), BackupCrypto::keypair()['secret']);
    }

    public function testTruncatedFileIsDetected(): void
    {
        $keys = BackupCrypto::keypair();
        $in = $this->file(random_bytes(2_200_000));   // 3 Bloecke
        $enc = $this->file();
        BackupCrypto::encryptFile($in, $enc, $keys['public']);
        // Nur Kopf + ersten Block behalten -> der Block mit FINAL fehlt
        // Kopf: Kennung(5) + Laenge(2) + versiegelter Schluessel(80) + Stream-Kopf(24); Block: Laenge(4) + 1 MB + Pruefsumme(17)
        $data = (string) file_get_contents($enc);
        file_put_contents($enc, substr($data, 0, 5 + 2 + 80 + 24 + 4 + 1048576 + 17));

        $this->expectExceptionMessage('unvollstaendig');
        BackupCrypto::decryptFile($enc, $this->file(), $keys['secret']);
    }

    public function testTamperingIsDetected(): void
    {
        $keys = BackupCrypto::keypair();
        $in = $this->file('Buchungen');
        $enc = $this->file();
        BackupCrypto::encryptFile($in, $enc, $keys['public']);
        $data = (string) file_get_contents($enc);
        $data[strlen($data) - 3] = chr(ord($data[strlen($data) - 3]) ^ 1);
        file_put_contents($enc, $data);

        $this->expectExceptionMessage('beschaedigt');
        BackupCrypto::decryptFile($enc, $this->file(), $keys['secret']);
    }
}
