<?php

namespace App\Tests\Unit;

use App\Security\PasswordPolicy;
use App\Twig\PasswordPolicyExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Passwortregeln (src/Security/PasswordPolicy.php) und Gleichlauf mit der Browser-Anzeige
 * (public/images/js/password-strength.js).
 */
final class PasswordPolicyTest extends TestCase
{
    private const PERSONAL = ['mmuster', 'Martin', 'Mustermann', 'martin.m@example.com', 'ASW Worms'];

    /** Passwort => erwartete Stufe (0 rot/abgelehnt, 1 gelb, 2 gruen) */
    public static function cases(): array
    {
        return [
            'zu kurz'                 => ['Ab1!x', 0],
            'Ziffernfolge'            => ['12345678', 0],
            'Buchstabenfolge'         => ['abcdefgh', 0],
            'ein Zeichen'             => ['aaaaaaaa', 0],
            'Tastaturfolge'           => ['Qwertz123!', 0],
            'bekanntes Wort'          => ['Passwort1!', 0],
            'Jahreszeit + Jahr'       => ['Sommer2026!', 0],
            'Vereinsname'             => ['flugschule', 0],
            'eigener Vorname'         => ['Martin1985', 0],
            'eigener Nachname'        => ['xMustermann#9', 0],
            'Teil des Mandanten'      => ['Worms-Flieger-77', 0],
            'zufaellig 8 Zeichen'     => ['Fl!9xK#2', 1],
            'langes Wort'             => ['segelflugplatz', 1],
            'zwei Woerter'            => ['Kaffee&Kuchen', 2],
            'Satz mit Umlaut'         => ['Wolken über Rheinhessen', 2],
            'Passphrase'              => ['correct horse battery staple', 2],
        ];
    }

    #[DataProvider('cases')]
    public function testLevel(string $password, int $expected): void
    {
        self::assertSame($expected, PasswordPolicy::level($password, self::PERSONAL));
        self::assertSame($expected === 0, PasswordPolicy::validate($password, self::PERSONAL) !== []);
    }

    public function testMessagesAreHelpful(): void
    {
        self::assertStringContainsString('mindestens 8 Zeichen', PasswordPolicy::validate('kurz', [])[0]);
        self::assertStringContainsString('eigenen Daten', PasswordPolicy::validate('Martin1985xyz', ['Martin'])[0]);
        self::assertStringContainsString('leicht zu erraten', PasswordPolicy::validate('12345678', [])[0]);
    }

    /** Browser und Server muessen gleich rechnen, sonst zeigt die Ampel Gruen und der Server lehnt ab. */
    public function testJavascriptMatchesServer(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node nicht installiert');
        }
        $passwords = array_merge(array_column(self::cases(), 0), ['', 'ÄÖÜäöü ß', "Tab\there", '9876543210', 'zyxwvuts', 'MUSTERMANN']);
        $script = sprintf(
            'const p=require(%s);const cfg=%s;const pers=%s;process.stdout.write(JSON.stringify(%s.map(pw=>{const r=p.check(cfg,pw,pers);return [r.level,Math.round(p.score(cfg,pw,pers)*1000)/1000];})));',
            json_encode(dirname(__DIR__, 2) . '/public/images/js/password-strength.js'),
            json_encode(PasswordPolicyExtension::rules()),
            json_encode(self::PERSONAL),
            json_encode($passwords),
        );
        $file = tempnam(sys_get_temp_dir(), 'pw') . '.js';
        file_put_contents($file, $script);
        $js = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file)), true);
        unlink($file);

        self::assertIsArray($js);
        foreach ($passwords as $i => $pw) {
            self::assertSame(
                [PasswordPolicy::level($pw, self::PERSONAL), round(PasswordPolicy::score($pw, self::PERSONAL), 3)],
                [$js[$i][0], round((float) $js[$i][1], 3)],
                'Passwort: ' . json_encode($pw, JSON_UNESCAPED_UNICODE)
            );
        }
    }
}
