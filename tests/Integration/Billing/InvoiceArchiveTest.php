<?php

namespace App\Tests\Integration\Billing;

use App\Billing\InvoiceArchive;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Rechnungsarchiv: einmal schreiben, nie überschreiben, Prüfsumme erkennt Veränderungen. */
final class InvoiceArchiveTest extends KernelTestCase
{
    private string $dir;

    /** Leert die Test-Ablage. */
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = static::getContainer()->getParameter('kernel.cache_dir') . '/invoices';
        (new Filesystem())->remove($this->dir);
    }

    /** Räumt die Test-Ablage auf. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    /** Schreibt eine temporäre Datei mit Inhalt und liefert den Pfad. */
    private static function tmp(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($f, $content);

        return $f;
    }

    /** Pfad, Ablage, gleiche Datei erneut, andere Datei abgelehnt, Prüfung erkennt Änderungen. */
    public function testStoreOnceAndVerify(): void
    {
        $archive = static::getContainer()->get(InvoiceArchive::class);
        $path = InvoiceArchive::pathFor(1, new \DateTimeImmutable('2024-05-02'), 'Rechnung 240001.pdf');
        self::assertSame('1/2024/Rechnung_240001.pdf', $path);

        $a = self::tmp('Inhalt A');
        $f = $archive->store($path, $a);
        self::assertSame(hash('sha256', 'Inhalt A'), $f['sha256']);
        self::assertSame(8, $f['bytes']);
        self::assertFileExists($this->dir . '/1/2024/Rechnung_240001.pdf');
        self::assertSame(['1/2024/Rechnung_240001.pdf' => 8], $archive->listFiles(), 'keine Zwischendatei übrig');

        self::assertSame($f, $archive->store($path, $a), 'dieselbe Datei erneut: nichts passiert');
        try {
            $archive->store($path, self::tmp('Inhalt B'));
            self::fail('andere Datei darf nicht überschreiben');
        } catch (\LogicException $e) {
            self::assertStringContainsString('nicht überschrieben', $e->getMessage());
        }
        self::assertSame('Inhalt A', file_get_contents($this->dir . '/' . $path));

        self::assertNull($archive->verify($path, $f['sha256'], 8));
        file_put_contents($this->dir . '/' . $path, 'Inhalt X');
        self::assertSame('Inhalt verändert (Prüfsumme weicht ab)', $archive->verify($path, $f['sha256'], 8));
        self::assertSame('Größe weicht ab', $archive->verify($path, $f['sha256'], 9));
        self::assertSame('Datei fehlt', $archive->verify('1/2024/gibtsnicht.pdf', $f['sha256'], 8));
        unlink($a);
    }

    /** Unsichere Dateinamen werden abgelehnt bzw. entschärft. */
    public function testPathRejectsHiddenNames(): void
    {
        self::assertSame('1/2025/a_.._x', InvoiceArchive::pathFor(1, new \DateTimeImmutable('2025-01-01'), 'a/../x'));
        $this->expectException(\InvalidArgumentException::class);
        InvoiceArchive::pathFor(1, new \DateTimeImmutable('2025-01-01'), '.htaccess');
    }
}
