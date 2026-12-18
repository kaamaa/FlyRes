<?php

namespace App\Tests\Integration\Ui;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresBooking;
use App\Entity\FresFIAvailability;
use App\Entity\FresLicencetype;
use App\Entity\FresNote;
use App\Entity\FresUserlicences;
use App\Tests\DatabaseTestCase;

/**
 * Oberflächen-Regeltest: klickt sich wie ein Mensch vom Dashboard aus durch alle erreichbaren Seiten des modernen
 * Webs (als Admin mit allen Rechten, mit Daten in allen Bereichen) und prüft jede Seite gegen die Regeln aus
 * docs/ui-checkliste.md (U01 …). Befunde landen als Bericht in var/reports/ui-befunde.md.
 *
 * Bekannte Befunde stehen in ui-befunde-bekannt.txt; der Test schlägt nur bei NEUEN Befunden an. Behobene Befunde
 * fliegen aus der Liste. Liste neu schreiben: UI_BEFUNDE_AKTUALISIEREN=1 php bin/phpunit --filter UiRulesTest
 */
final class UiRulesTest extends DatabaseTestCase
{
    /** Höchstzahl besuchter Seiten (Schutz gegen Endlos-Crawl). */
    private const MAX_PAGES = 400;
    /** Je Seitenmuster (IDs durch {n} ersetzt) so viele Varianten mit verschiedenen Parametern besuchen. */
    private const VARIANTS = 3;
    /** Pfade, die der Crawler nie aufruft (Abmelden, Dateien, Exporte). */
    private const SKIP = ['#^/web/logout#', '#^/logout#', '#/(pdf|xml)$#', '#format=(csv|sql)#', '#/datei/#', '#^/web/hilfe/druck#'];

    /** Wörter in Umschrift statt mit Umlaut (Auswahl häufiger Wörter der Oberfläche). */
    private const ASCII_UMLAUT = '/\b(fuer|Fuer|ueber|Ueber\w*|Fluege\w*|pruef\w*|Pruef\w*|gepruef\w*|Gebuehr\w*|gebuehr\w*|loesch\w*|Loesch\w*|aender\w*|Aender\w*|zurueck|Zurueck|waehl\w*|Waehl\w*|moeglich|koennen|koennte|muess\w*|ungueltig\w*|gueltig\w*|Gueltig\w*|spaeter|naechst\w*|Naechst\w*|hinzufueg\w*|Schluessel|Laerm\w*|Uebersicht|uebernehm\w*|Uebernahme|Saetze|Saetzen|Plaetze|Taetigkeit|Hoehe|hoeher|Groesse|groesser|Kuerzel|Faelligkeit|faellig|Rueck\w*|rueck\w*|erhoeh\w*|Pfl?aend\w*|Gaeste|Gaest\w*)\b/u';
    /** Technische Begriffe und englische Reste, die Nutzer nicht sehen sollten. */
    private const TECH = '/\b(NULL|null|Exception|Array|Entity|undefined|NaN|Submit|Cancel|Delete|Save|Edit|Loading|Error)\b/u';
    /** Rohwerte von Statusfeldern, die als eigener Zelleninhalt nicht roh erscheinen sollten. */
    private const RAW_STATUS = ['entwurf', 'abgeschlossen', 'geprueft', 'erfasst', 'abgerechnet', 'abgeloest', 'echt', 'probe', 'charter', 'school', 'block', 'flight'];
    /** Nichtssagende Knopftexte. */
    private const VAGUE = ['ok', 'los', 'ausführen', 'absenden', 'weiter', 'senden', 'go', 'anwenden', 'übernehmen'];

    /** @var list<string> besuchte Adressen (für den Bericht) */
    private array $visitedUrls = [];

    /** @var array<string, array{rule: string, page: string, detail: string, url: string}> */
    private array $findings = [];

    /** Crawlt alle erreichbaren Seiten, prüft die Regeln, schreibt den Bericht und vergleicht mit den bekannten Befunden. */
    public function testAllReachablePagesFollowTheRules(): void
    {
        $this->seed();

        $queue    = ['/web'];
        $seen     = ['/web' => true];
        $variants = [];
        $visited  = 0;
        while ($queue && $visited < self::MAX_PAGES) {
            $url = array_shift($queue);
            $this->client->request('GET', $url);
            $res    = $this->client->getResponse();
            $status = $res->getStatusCode();
            if ($status >= 300 && $status < 400) {
                $to = (string) $res->headers->get('Location');
                $to = preg_replace('#^https?://[^/]+#', '', $to);
                if ($to !== '' && !isset($seen[$to]) && $this->crawlable($to)) {
                    $seen[$to] = true;
                    $queue[]   = $to;
                }
                continue;
            }
            $visited++;
            $this->visitedUrls[] = $url;
            if ($status >= 400) {
                $this->add('U11', $url, 'Link führt ins Leere (HTTP ' . $status . ')', $url);
                continue;
            }
            if (!str_contains((string) $res->headers->get('Content-Type'), 'html')) {
                continue;
            }
            $html = (string) $res->getContent();
            $this->checkPage($url, $html);

            foreach ($this->links($html) as $link) {
                if (isset($seen[$link]) || !$this->crawlable($link)) {
                    continue;
                }
                $key = self::pattern($link);
                if (($variants[$key] ?? 0) >= self::VARIANTS) {
                    continue;
                }
                $variants[$key] = ($variants[$key] ?? 0) + 1;
                $seen[$link]    = true;
                $queue[]        = $link;
            }
        }
        self::assertGreaterThan(60, $visited, 'Der Crawler sollte die meisten Seiten erreichen');

        $this->writeReport($visited);
        $this->compareWithKnown();
    }

    /** Prüft eine Seite gegen alle Regeln (Sidebar nur auf dem Dashboard, sonst nur der Hauptbereich). */
    private function checkPage(string $url, string $html): void
    {
        $raw = $html;
        // Skripte/Styles vorher entfernen: „<“ im JavaScript bringt den HTML-Leser sonst durcheinander (Code würde zu Text)
        $html = preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#is', '', $html);
        $doc  = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);
        $xp   = new \DOMXPath($doc);
        $main = $xp->query('//div[contains(@class,"fr-main")]')->item(0);
        if (!$main) {
            return;
        }
        $in = static fn (string $q) => $xp->query('.' . $q, $main);
        $cls = static fn (string $c) => 'contains(concat(" ",normalize-space(@class)," ")," ' . $c . ' ")';

        // U01 Seitenaufbau: Karteireiter + Panel
        if ($in('//*[' . $cls('fr-tabrow') . ']')->length === 0) {
            $this->add('U01', $url, 'keine Karteireiter (ph.tabs)');
        }

        // U02 kein eigener Zurück-Knopf
        foreach ($in('//a|//button') as $el) {
            $t = self::text($el);
            if (preg_match('/^(zurück|zur liste|zur übersicht)\b/iu', $t) && !$this->insideClass($el, 'fr-crumbs')) {
                $this->add('U02', $url, 'Zurück-Knopf „' . $t . '“');
            }
        }

        // U03 Formulare: „Abbrechen“ neben „Speichern“
        foreach ($in('//*[' . $cls('fr-pactions') . ']') as $bar) {
            $texts = array_map(static fn ($e) => mb_strtolower(self::text($e)), iterator_to_array($xp->query('.//a|.//button', $bar)));
            $save  = array_filter($texts, static fn ($t) => preg_match('/speichern/u', $t));
            if ($save && !array_filter($texts, static fn ($t) => str_contains($t, 'abbrechen'))) {
                $this->add('U03', $url, 'Speichern ohne Abbrechen („' . reset($save) . '“)');
            }
            // U12 überladene Aktionszeile
            if (count($texts) > 6) {
                $this->add('U12', $url, count($texts) . ' Aktionen in einer Zeile');
            }
        }

        // U04 Eingabefeld ohne Beschriftung
        foreach ($in('//input|//select|//textarea') as $el) {
            /** @var \DOMElement $el */
            $type = strtolower($el->getAttribute('type'));
            if (in_array($type, ['hidden', 'submit', 'button', 'reset', 'image'], true) || $this->hiddenByStyle($el)) {
                continue;
            }
            if ($this->hasLabel($xp, $el) || $this->insideClass($el, 'fr-searchwrap')) {
                continue; // Suchfeld mit Lupe und Platzhalter „Suchen…“ ist eine übliche, verständliche Form
            }
            $name = $el->getAttribute('name') ?: $el->getAttribute('id') ?: $el->nodeName;
            $name = preg_replace('/\[\d+\]/', '[n]', $name);
            $this->add('U04', $url, ($el->getAttribute('placeholder') !== '' ? 'nur Platzhalter als Beschriftung: ' : 'Feld ohne Beschriftung: ') . $name);
        }

        // U05 Knöpfe sagen, was passiert
        foreach ($in('//button|//a[' . $cls('fr-btn') . ']|//input[@type="submit"]') as $el) {
            /** @var \DOMElement $el */
            $t = $el->nodeName === 'input' ? trim($el->getAttribute('value')) : self::text($el);
            if ($t === '' && $el->getAttribute('title') === '' && $el->getAttribute('aria-label') === '') {
                $this->add('U05', $url, 'Knopf ohne Text und ohne Tooltip' . ($el->getAttribute('class') ? ' (' . $el->getAttribute('class') . ')' : ''));
            } elseif (in_array(mb_strtolower($t), self::VAGUE, true)) {
                $this->add('U05', $url, 'nichtssagender Knopftext „' . $t . '“');
            }
        }

        // U06 Löschen/Stornieren: mit Rückfrage (confirm, Rückfrage im Skript über die id oder aufklappende Bestätigung).
        // Reine Links (GET, z. B. „Filter zurücksetzen“) verändern nichts und zählen nicht.
        foreach ($in('//button|//a[@onclick]|//input[@type="submit"]') as $el) {
            /** @var \DOMElement $el */
            $t = $el->nodeName === 'input' ? trim($el->getAttribute('value')) : self::text($el);
            if (!preg_match('/^(löschen|entfernen|stornieren|zurücksetzen|rückgängig|archivieren)\b/iu', $t . ' ' . $el->getAttribute('title'))) {
                continue;
            }
            $form    = $this->ancestor($el, 'form');
            $id      = $el->getAttribute('id');
            $confirm = str_contains($el->getAttribute('onclick'), 'confirm(') || $el->hasAttribute('data-confirm')
                || str_contains($el->getAttribute('onclick'), 'toggle(')
                || ($id !== '' && str_contains($raw, "getElementById('" . $id . "')") && str_contains($raw, 'confirm('))
                || ($form && str_contains($form->getAttribute('onsubmit'), 'confirm('));
            if (!$confirm) {
                $this->add('U06', $url, '„' . ($t ?: $el->getAttribute('title')) . '“ ohne Rückfrage');
            }
        }

        // U07 / U08 / U10 sichtbarer Text
        $text = $this->visibleText($main);
        if (preg_match_all(self::ASCII_UMLAUT, $text, $m)) {
            foreach (array_unique($m[0]) as $w) {
                $this->add('U07', $url, 'Umschrift statt Umlaut: „' . $w . '“');
            }
        }
        if (preg_match_all(self::TECH, $text, $m)) {
            foreach (array_unique($m[0]) as $w) {
                $this->add('U08', $url, 'technischer/englischer Begriff: „' . $w . '“');
            }
        }
        foreach ($in('//td') as $td) {
            $t = self::text($td);
            if (in_array($t, self::RAW_STATUS, true)) {
                $this->add('U08', $url, 'Rohwert in Tabelle: „' . $t . '“');
            }
        }
        if (!str_contains($url, 'sunrise') && preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text, $m)) {
            // Zeichen nur im Bericht, nicht im Schlüssel (manche hängen von der Uhrzeit ab)
            $this->add('U10', $url, 'Emoji im Text', null, implode(' ', array_unique($m[0])));
        }

        // U09 Eingabe in der Einheit, in der Menschen denken (€/h brutto statt €/Min netto)
        foreach ($in('//label|//th') as $el) {
            $t = self::text($el);
            if (preg_match('/pro minute|€\/min/iu', $t) && $this->ancestor($el, 'form')) {
                $this->add('U09', $url, 'Eingabe pro Minute: „' . $t . '“');
            }
        }

        // U13 leere Liste ohne nächsten Schritt
        foreach ($in('//*[' . $cls('fr-empty') . ']') as $el) {
            if ($xp->query('.//a|.//button', $el)->length === 0 && mb_strlen(self::text($el)) < 40) {
                $this->add('U13', $url, 'leer ohne Hinweis auf den nächsten Schritt: „' . mb_substr(self::text($el), 0, 60) . '“');
            }
        }

        // Sidebar einmal prüfen (gleich auf allen Seiten)
        if ($url === '/web') {
            $side = $xp->query('//*[' . $cls('fr-side') . ']')->item(0);
            if ($side && preg_match('/\d/', implode(' ', array_map(static fn ($n) => $n->textContent, iterator_to_array($xp->query('.//a', $side)))))) {
                $this->add('U14', $url, 'Zahlen im Menü');
            }
        }
    }

    /** Ob ein Feld eine Beschriftung hat (umschließendes label, label[for], aria-label/-labelledby, title). */
    private function hasLabel(\DOMXPath $xp, \DOMElement $el): bool
    {
        if ($el->getAttribute('aria-label') !== '' || $el->getAttribute('aria-labelledby') !== '' || $el->getAttribute('title') !== '') {
            return true;
        }
        if ($this->ancestor($el, 'label')) {
            return true;
        }
        $id = $el->getAttribute('id');
        if ($id !== '' && $xp->query('//label[@for="' . $id . '"]')->length > 0) {
            return true;
        }
        // Formularzeile mit eigener Beschriftung: <div class="fr-frow"><label>…</label><div class="fr-ctrl">FELD</div></div>
        for ($n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (preg_match('/\b(fr-frow|fr-fl)\b/', $n->getAttribute('class'))) {
                return $xp->query('./label', $n)->length > 0 || $n->nodeName === 'label';
            }
            if ($n->nodeName === 'td' || $n->nodeName === 'form') {
                // Tabellenzelle: Spaltenkopf zählt als Beschriftung
                if ($n->nodeName === 'td') {
                    return $this->hasColumnHeader($xp, $n);
                }
                break;
            }
        }

        return false;
    }

    /** Ob die Tabellenspalte einer Zelle einen nicht leeren Kopf hat. */
    private function hasColumnHeader(\DOMXPath $xp, \DOMElement $td): bool
    {
        $pos   = $xp->query('preceding-sibling::td|preceding-sibling::th', $td)->length + 1;
        $table = $this->ancestor($td, 'table');

        return $table && trim((string) $xp->query('.//tr[th][1]/th[' . $pos . ']', $table)->item(0)?->textContent) !== '';
    }

    /** Nächster Vorfahre mit Tag-Namen. */
    private function ancestor(\DOMNode $el, string $tag): ?\DOMElement
    {
        for ($n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
            if ($n->nodeName === $tag) {
                return $n;
            }
        }

        return null;
    }

    /** Ob ein Element in einem Vorfahren mit der CSS-Klasse liegt. */
    private function insideClass(\DOMNode $el, string $class): bool
    {
        for ($n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (preg_match('/\b' . preg_quote($class, '/') . '\b/', $n->getAttribute('class'))) {
                return true;
            }
        }

        return false;
    }

    /** Ob ein Feld per Inline-Style versteckt ist (z. B. Datei-Upload hinter einem Knopf). */
    private function hiddenByStyle(\DOMElement $el): bool
    {
        for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (preg_match('/display\s*:\s*none/', $n->getAttribute('style')) || $n->hasAttribute('hidden')) {
                return true;
            }
        }

        return false;
    }

    /** Sichtbarer Text eines Bereichs (ohne script/style/template, Attribute zählen nicht). */
    private function visibleText(\DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $c) {
            if ($c instanceof \DOMText) {
                $out .= $c->textContent . ' ';
            } elseif ($c instanceof \DOMElement && !in_array($c->nodeName, ['script', 'style', 'template', 'noscript'], true)
                && !in_array($c->nodeName, ['input', 'textarea', 'select'], true)) {
                $out .= $this->visibleText($c) . ' ';
            }
        }

        return preg_replace('/\s+/u', ' ', $out);
    }

    /** Normalisierter Text eines Elements. */
    private static function text(\DOMNode $el): string
    {
        return trim(preg_replace('/\s+/u', ' ', $el->textContent));
    }

    /** Interne Links einer Seite (nur /web, ohne Anker). @return list<string> */
    private function links(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"#]+)"/i', $html, $m);
        $out = [];
        foreach ($m[1] as $h) {
            $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5);
            $h = preg_replace('#^https?://localhost#', '', $h);
            if (str_starts_with($h, '/web')) {
                $out[] = $h;
            }
        }

        return array_values(array_unique($out));
    }

    /** Ob der Crawler die Adresse aufrufen darf. */
    private function crawlable(string $url): bool
    {
        if (!str_starts_with($url, '/web')) {
            return false;
        }
        foreach (self::SKIP as $re) {
            if (preg_match($re, $url)) {
                return false;
            }
        }

        return true;
    }

    /** Seitenmuster: Zahlen im Pfad → {n}, Parameterwerte weggelassen (für Gruppierung und bekannte Befunde). */
    private static function pattern(string $url): string
    {
        $path  = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $path  = preg_replace('#/\d+(?=/|$)#', '/{n}', $path);
        parse_str($query, $q);
        $keys = array_keys($q);
        sort($keys);

        return $path . ($keys ? '?' . implode('&', $keys) : '');
    }

    /** Merkt einen Befund (je Regel, Seitenmuster und Detail nur einmal). */
    private function add(string $rule, string $url, string $detail, ?string $realUrl = null, string $extra = ''): void
    {
        $page = self::pattern($url);
        $key  = $rule . ' | ' . $page . ' | ' . $detail;
        $this->findings[$key] ??= ['rule' => $rule, 'page' => $page, 'detail' => $detail, 'url' => $realUrl ?? $url, 'extra' => ''];
        if ($extra !== '') {
            $this->findings[$key]['extra'] = trim($this->findings[$key]['extra'] . ' ' . $extra);
        }
    }

    /** Schreibt den Bericht nach var/reports/ui-befunde.md (gruppiert nach Regel). */
    private function writeReport(int $visited): void
    {
        $pages = array_unique(array_map(static fn ($u) => self::pattern($u), $this->visitedUrls));
        sort($pages);
        $names = [
            'U01' => 'Seitenaufbau: Karteireiter fehlen', 'U02' => 'Eigener Zurück-Knopf', 'U03' => 'Speichern ohne Abbrechen',
            'U04' => 'Eingabefeld ohne Beschriftung', 'U05' => 'Knopf sagt nicht, was passiert', 'U06' => 'Löschen/Stornieren ohne Rückfrage',
            'U07' => 'Umschrift statt Umlaut', 'U08' => 'Technische/englische Begriffe, Rohwerte', 'U09' => 'Eingabe in unnatürlicher Einheit',
            'U10' => 'Emoji', 'U11' => 'Link führt ins Leere', 'U12' => 'Überladene Aktionszeile', 'U13' => 'Knappe Leermeldung ohne nächsten Schritt',
            'U14' => 'Zahlen im Menü',
        ];
        $by = [];
        foreach ($this->findings as $f) {
            $by[$f['rule']][] = $f;
        }
        ksort($by);
        $md = "# Oberflächen-Befunde (automatisch, " . date('d.m.Y H:i') . ")\n\n" . $visited . ' Seiten besucht, '
            . count($this->findings) . " Befunde. Regeln: docs/ui-checkliste.md\n\n";
        foreach ($by as $rule => $list) {
            $md .= '## ' . $rule . ' ' . ($names[$rule] ?? '') . ' (' . count($list) . ")\n\n";
            usort($list, static fn ($a, $b) => [$a['page'], $a['detail']] <=> [$b['page'], $b['detail']]);
            foreach ($list as $f) {
                $md .= '- `' . $f['page'] . '` – ' . $f['detail'] . ($f['extra'] !== '' ? ': ' . $f['extra'] : '') . "\n";
            }
            $md .= "\n";
        }
        $md .= "## Besuchte Seiten (" . count($pages) . " Muster)\n\n" . implode("\n", array_map(static fn ($p) => '- `' . $p . '`', $pages)) . "\n";
        $dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/reports';
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/ui-befunde.md', $md);
    }

    /** Vergleicht mit den bekannten Befunden: neue lassen den Test scheitern; mit UI_BEFUNDE_AKTUALISIEREN=1 neu schreiben. */
    private function compareWithKnown(): void
    {
        $file  = __DIR__ . '/ui-befunde-bekannt.txt';
        $now   = array_keys($this->findings);
        sort($now);
        if (getenv('UI_BEFUNDE_AKTUALISIEREN') === '1' || !is_file($file)) {
            file_put_contents($file, "# Bekannte Oberflächen-Befunde (Regel | Seite | Detail) – siehe UiRulesTest\n" . implode("\n", $now) . "\n");
            self::assertTrue(true);

            return;
        }
        $known = array_filter(array_map('trim', file($file)), static fn ($l) => $l !== '' && $l[0] !== '#');
        $new   = array_values(array_diff($now, $known));
        self::assertSame([], $new, "Neue Oberflächen-Befunde (Regeln: docs/ui-checkliste.md, Bericht: var/reports/ui-befunde.md).\n"
            . "Beheben – oder bewusst akzeptieren mit UI_BEFUNDE_AKTUALISIEREN=1:\n" . implode("\n", $new));
    }

    /** Daten in allen Bereichen: Buchung, Lizenz, Pinnwand, Lehrerzeit, Abrechnung mit Flug, Entwurf, Altbeleg, Lieferschein, Zahlung. */
    private function seed(): void
    {
        $t     = $this->createTenant();
        $cid   = $t->getId();
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_FI', 'ROLE_ADMIN', 'ROLE_SYSTEM_ADMIN', 'ROLE_GLOBAL_ADMIN']);
        $pilot = $this->createUser($t, 'pilot');
        $fi    = $this->createUser($t, 'lehrer', ['ROLE_FI']);
        $plane = $this->createAircraft($t, 'D-EFLB');

        $b = new FresBooking();
        $b->setClientid($cid);
        $b->setAircraftid($plane->getId());
        $b->setFlightpurposeid(2);
        $b->setFlightinstructor($fi->getId());
        $b->setOwnerUserId($pilot->getId());
        $b->setCreatedByUserId($admin->getId());
        $b->setItemstart(new \DateTime('today 10:00'));
        $b->setItemstop(new \DateTime('today 12:00'));
        $b->setCreatedDate(new \DateTime());
        $b->setChangeddate(new \DateTime());
        $b->setDescription('Rundflug');
        $b->setEmailinfoi('');
        $b->setEmailinfoe('');
        $b->setStatus(0);
        $this->em->persist($b);

        $type = new FresLicencetype();
        $type->setCategoryid(1);
        $type->setCategoryname('Lizenz');
        $type->setLongname('PPL(A)');
        $type->setDescription('Privatpilot');
        $type->setStatus('0');
        $this->em->persist($type);
        $l = new FresUserlicences();
        $l->setClientid($cid);
        $l->setUser($pilot);
        $l->setAccountid($pilot->getId());
        $l->setLicence($type);
        $l->setValidunlimited(false);
        $l->setValiduntil(new \DateTime('+20 days'));
        $l->setComment('');
        $l->setStatus('0');
        $this->em->persist($l);

        $a = new FresFIAvailability();
        $a->setClientid($cid);
        $a->setFlightinstructor($fi);
        $a->setItemstart(new \DateTime('today 08:00'));
        $a->setItemstop(new \DateTime('today 18:00'));
        $a->setStatus('0');
        $this->em->persist($a);

        $n = new FresNote();
        $n->setClientid($cid);
        $n->setCreatedbyuserid($admin->getId());
        $n->setCreateddate(new \DateTime());
        $n->setChangeddate(new \DateTime());
        $n->setValiduntil(new \DateTime('+7 days'));
        $n->setHeader('Platzrunde gesperrt');
        $n->setDescription('Bitte beachten');
        $n->setStatus('0');
        $this->em->persist($n);

        $school = (new FlightType($cid, 'A', 'Ausbildung'))->setWithInstructor(true)->setRateKind('school')->touchBy('test');
        foreach ([(new ClientBilling($cid))->setEnabled(true)->setTestMail('test@example.com')->setSenderName('Testverein e. V.')
                     ->setSenderStreet('Am Flugplatz 1')->setSenderZip('67547')->setSenderCity('Worms')->touchBy('test'),
                  $school, (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('test'),
                  (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test'),
                  new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2),
                  (new AircraftRate($cid, $plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'),
                  (new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('test'),
                  (new AccountBilling($pilot->getId(), $cid))->setCustomerNumber('1001')->setDiscountPct('5.00')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();

        $conn = $this->em->getConnection();
        $conn->executeStatement("INSERT INTO tools_countries (id, Country_Code, Country_Name, ICAO_Region, Timezone) VALUES (199, 'GM', 'Germany', 'ED', 'Europe/Berlin')");
        $conn->executeStatement("INSERT INTO tools_airports (id, Type, Airport_Code, ICAO, Airport, Airport_ICAO, Continent, sLat, sLong, ELEV, Country, TIME, Timezone)
            VALUES (89082, 'A', 'GM00052', 'EDFV', 'WORMS', 'WORMS EDFV (GERMANY)', '8', 'N49362344', 'E008220624', 295, 'GM', 'UTC+1(+2DT)', 'Europe/Berlin')");
        $conn->insert('FRes_airfield', ['airfield' => 'Worms', 'kennung' => 'EDFV']);
        $conn->insert('fres_ledger_entry', ['clientid' => $cid, 'account_id' => $pilot->getId(), 'entry_date' => '2026-10-01',
            'kind' => 'zahlung', 'amount' => '1000.00', 'mode' => 'echt', 'created_at' => '2026-10-01 10:00:00']);
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $pilot->getId(), 'createdByUserID' => $pilot->getId(), 'flightinstructor' => $fi->getId()]);
        $booking = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260001', 'doc_type' => 'R', 'invoice_date' => '2026-01-05',
            'account_id' => $pilot->getId(), 'name1' => 'Pilot Test', 'net_total' => '100.00', 'gross_total' => '119.00',
            'source' => 'altsystem', 'created_at' => '2026-01-05 00:00:00']);
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => 'L260022', 'doc_type' => 'L', 'invoice_date' => '2026-11-30',
            'name1' => 'Motorenbau GmbH', 'city' => 'Teststadt', 'net_total' => '0.00', 'gross_total' => '0.00',
            'source' => 'altsystem', 'created_at' => '2026-12-16 10:00:00']);

        $this->loginAs($admin);
        // Flug erfassen und prüfen (wie im Flugbuch), dann Abrechnungslauf und Lieferschein-Entwurf
        $this->client->request('POST', '/web/abrechnung/flugbuch/speichern', ['flugzeug' => $plane->getId(), 'monat' => '2026-11', 'rows' => [[
            'id' => '', 'booking' => (string) $booking, 'date' => '2026-11-10', 'takeoff' => '0905', 'landing' => '0950',
            'dep' => 'EDFV', 'arr' => 'EDFV', 'landings' => '3', 'type' => (string) $school->getId(),
            'pilot' => (string) $pilot->getId(), 'instructor' => (string) $fi->getId(), 'invoice' => '', 'remark' => '']]]);
        $this->client->request('POST', '/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $plane->getId(), 'monat' => '2026-11', 'aktion' => 'pruefen']);
        $this->client->request('POST', '/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$pilot->getId()]]);
        $this->client->request('POST', '/web/abrechnung/lieferscheine/neu');
        $this->client->request('GET', '/web');
    }
}
