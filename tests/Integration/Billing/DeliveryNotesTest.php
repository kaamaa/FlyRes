<?php

namespace App\Tests\Integration\Billing;

use App\Billing\DeliveryNotes;
use App\Billing\InvoiceArchive;
use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;

/**
 * Lieferscheine (Stufe 1): anlegen, bearbeiten, Vorschau, abschließen (Nummer im Anschluss an das Altsystem, PDF im Archiv,
 * keine Kontobuchung), kopieren, löschen; getrennt von Rechnungs-Entwürfen; Rechte und Mandantentrennung.
 */
final class DeliveryNotesTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;

    /** Mandant mit Abrechnung (Probebetrieb, Absender eingetragen) und einem Alt-Lieferschein L260022 an FRANZ. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid = $this->tenant->getId();
        $this->admin = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->em->persist((new ClientBilling($cid))->setEnabled(true)->setSenderName('Testverein e. V.')->setSenderStreet('Am Flugplatz 1')
            ->setSenderZip('67547')->setSenderCity('Worms')->touchBy('test'));
        $this->em->flush();
        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => 'L' . date('y') . '0022', 'doc_type' => 'L', 'invoice_date' => date('Y') . '-11-30',
            'name1' => 'Motorenbau GmbH', 'street' => 'Werkstr. 5', 'zip' => '12345', 'city' => 'Teststadt', 'net_total' => '0.00', 'gross_total' => '0.00',
            'source' => 'altsystem', 'created_at' => '2026-12-16 10:00:00']);
        $old = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice_line', ['invoice_id' => $old, 'position' => 1, 'kind' => 'MA', 'text1' => 'Motor zur Überholung', 'text2' => 'S/N 4711',
            'quantity' => '1.000', 'unit' => 'Stück', 'net' => '0.00']);
        $this->loginAs($this->admin);
    }

    /** Ganzer Ablauf: anlegen, speichern, Vorschau, abschließen mit Nummer nach dem Altbeleg, PDF ohne Preise, keine Buchung. */
    public function testCreateEditAndClose(): void
    {
        $cid = $this->tenant->getId();
        self::assertSame(200, $this->get('/web/abrechnung/lieferscheine'));
        self::assertStringContainsString('L' . date('y') . '0022', $this->content());
        self::assertSame(302, $this->post('/web/abrechnung/lieferscheine/neu'));
        $id = (int) basename((string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(200, $this->get('/web/abrechnung/lieferscheine/' . $id));
        self::assertStringContainsString('Motorenbau GmbH', $this->content(), 'früherer Empfänger zur Auswahl');

        // Abschließen ohne Empfänger geht nicht
        $this->post("/web/abrechnung/lieferscheine/{$id}/speichern", ['kopf' => ['name1' => ''], 'rows' => [], 'abschliessen' => '1']);
        $this->get('/web/abrechnung/lieferscheine/' . $id);
        self::assertStringContainsString('Bitte gib den Empfänger an', $this->content());

        // Fehlerhafte Menge: Anschrift gespeichert, Positionen nicht
        $this->post("/web/abrechnung/lieferscheine/{$id}/speichern", ['kopf' => ['name1' => 'Motorenbau GmbH', 'city' => 'Teststadt'],
            'rows' => [['qty' => 'zwei', 'unit' => 'Stück', 'text1' => 'Teil']]]);
        $this->get('/web/abrechnung/lieferscheine/' . $id);
        self::assertStringContainsString('ist keine Zahl', $this->content());

        $rows = [
            ['qty' => '', 'unit' => '', 'text1' => 'Bitte die unten genannten Teile tauschen', 'text2' => ''],
            ['qty' => '2', 'unit' => 'Stück', 'text1' => 'Zündkerze', 'text2' => ''],
            ['qty' => '1,5', 'unit' => 'Liter', 'text1' => 'Öl', 'text2' => 'Probe'],
            ['qty' => '', 'unit' => 'Stück', 'text1' => '', 'text2' => ''],   // leer → fällt weg
        ];
        self::assertSame(302, $this->post("/web/abrechnung/lieferscheine/{$id}/speichern", ['kopf' => ['name1' => 'Motorenbau GmbH', 'street' => 'Werkstr. 5',
            'zip' => '12345', 'city' => 'Teststadt', 'subject' => 'Zur Überholung'], 'rows' => $rows, 'vorschau' => '1']));
        self::assertStringEndsWith("/lieferscheine/{$id}/vorschau", (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(200, $this->get("/web/abrechnung/lieferscheine/{$id}/vorschau"));
        self::assertStringStartsWith('%PDF', $this->content());
        $conn = $this->em->getConnection();
        self::assertSame(3, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$id]));
        self::assertNull($conn->fetchOne('SELECT quantity FROM fres_invoice_line WHERE invoice_id = ? AND position = 1', [$id]));
        self::assertSame('1.500', $conn->fetchOne('SELECT quantity FROM fres_invoice_line WHERE invoice_id = ? AND position = 3', [$id]));

        // Lieferschein-Entwurf taucht nicht bei den Rechnungs-Entwürfen auf; Rechnungs-Abschluss lehnt ihn ab
        $this->get('/web/abrechnung/rechnungen/neu');
        self::assertStringContainsString('<p class="nv-mut">Keine.</p>', $this->content(), 'keine angefangenen Einzelrechnungen');
        self::assertStringContainsString('Entwurf · Motorenbau GmbH', $this->content(), 'als geöffneter Reiter neben Rechnungen | Lieferscheine');
        $r = static::getContainer()->get(\App\Billing\InvoiceCloser::class)->close($cid, $id, 'test');
        self::assertFalse($r['ok']);
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringEndsWith("/lieferscheine/{$id}", (string) $this->client->getResponse()->headers->get('Location'));

        self::assertSame(302, $this->post("/web/abrechnung/lieferscheine/{$id}/speichern", ['kopf' => ['name1' => 'Motorenbau GmbH', 'street' => 'Werkstr. 5',
            'zip' => '12345', 'city' => 'Teststadt', 'subject' => 'Zur Überholung'], 'rows' => $rows, 'abschliessen' => '1']));
        $inv = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame('L' . date('y') . '0023', $inv['number'], 'schließt an den Altbeleg an');
        self::assertSame('abgeschlossen', $inv['status']);
        self::assertSame('echt', $inv['mode'], 'Lieferscheine kennen keinen Probebetrieb');
        self::assertNull($inv['xml_path']);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_ledger_entry WHERE invoice_id = ?', [$id]), 'keine Kontobuchung');
        $pdf = stream_get_contents(static::getContainer()->get(InvoiceArchive::class)->readStream($inv['pdf_path']));
        self::assertStringStartsWith('%PDF', $pdf);
        $this->get('/web/abrechnung/lieferscheine/' . $id);
        self::assertStringContainsString('Lieferschein L' . date('y') . '0023 abgeschlossen', $this->content());
        self::assertStringContainsString('Zündkerze', $this->content());
        self::assertStringNotContainsString('name="rows[', $this->content(), 'abgeschlossen = nur ansehen');

        // Navigation: Menüpunkt Lieferscheine aktiv, Pfadzeile, einheitlicher Zurück-Knopf
        self::assertMatchesRegularExpression('#class="fr-nav on" href="/web/abrechnung/lieferscheine"#', $this->content());
        self::assertStringContainsString('<a href="/web/abrechnung/lieferscheine">Lieferscheine</a>', $this->content());
        self::assertStringNotContainsString('Zurück zu', $this->content(), 'kein eigener Zurück-Knopf');
        $this->get('/web/abrechnung/lieferscheine?jahr=0');
        self::assertStringContainsString('/web/abrechnung/rechnungen/' . $id . '/pdf', $this->content(), 'PDF-Spalte');

        // nicht mehr änderbar, nicht löschbar
        $this->post("/web/abrechnung/lieferscheine/{$id}/speichern", ['kopf' => ['name1' => 'Andere'], 'rows' => []]);
        self::assertSame('Motorenbau GmbH', $conn->fetchOne('SELECT name1 FROM fres_invoice WHERE id = ?', [$id]));
        $this->post("/web/abrechnung/lieferscheine/{$id}/loeschen");
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice WHERE id = ?', [$id]));

        // zweiter bekommt die nächste Nummer
        $this->post('/web/abrechnung/lieferscheine/' . $id . '/kopieren');
        $copy = (int) basename((string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(3, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$copy]));
        $this->post("/web/abrechnung/lieferscheine/{$copy}/speichern", ['kopf' => ['name1' => 'Motorenbau GmbH', 'city' => 'Teststadt'],
            'rows' => [['qty' => '1', 'unit' => 'Stück', 'text1' => 'Propeller']], 'abschliessen' => '1']);
        self::assertSame('L' . date('y') . '0024', $conn->fetchOne('SELECT number FROM fres_invoice WHERE id = ?', [$copy]));
    }

    /** Altbeleg kopieren, Entwurf löschen; andere Mandanten und Nutzer ohne Abrechnungsrecht kommen nicht dran. */
    public function testCopyDeleteAndAccess(): void
    {
        $conn = $this->em->getConnection();
        $old = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE clientid = ? AND doc_type = 'L'", [$this->tenant->getId()]);
        self::assertSame(302, $this->get('/web/abrechnung/lieferscheine/' . $old), 'Altbeleg öffnet die Belegansicht');
        // Das Altsystem hat zu Lieferscheinen eine 0-€-XRechnung abgelegt: wird nicht angeboten
        $conn->executeStatement("UPDATE fres_invoice SET xml_path = 'x/L.xml' WHERE id = ?", [$old]);
        $this->get('/web/abrechnung/rechnungen/' . $old);
        self::assertStringContainsString('Als neuen Lieferschein kopieren', $this->content());
        self::assertStringNotContainsString('E-Rechnung', $this->content(), 'kein E-Rechnungs-Knopf beim Lieferschein');
        self::assertStringContainsString('<a href="/web/abrechnung/lieferscheine">Lieferscheine</a>', $this->content(), 'Pfadzeile führt zu den Lieferscheinen');
        self::assertMatchesRegularExpression('#class="fr-nav on" href="/web/abrechnung/lieferscheine"#', $this->content());
        // aktiven Reiter schließen → zurück zur Liste der Pfadzeile
        $this->post('/web/reiter/schliessen', ['bereich' => 'rechnungen', 'key' => (string) $old, 'aktiv' => '1', 'liste' => '/web/abrechnung/lieferscheine']);
        self::assertSame('/web/abrechnung/lieferscheine', $this->client->getResponse()->headers->get('Location'));
        $this->post('/web/abrechnung/lieferscheine/' . $old . '/kopieren');
        $copy = (int) basename((string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['Motor zur Überholung', 'S/N 4711', '1.000'],
            array_values($conn->fetchAssociative('SELECT text1, text2, quantity FROM fres_invoice_line WHERE invoice_id = ?', [$copy])));
        self::assertNull($conn->fetchOne('SELECT number FROM fres_invoice WHERE id = ?', [$copy]));

        // fremder Mandant
        $other = $this->createTenant('Anderer Verein');
        $this->em->persist((new ClientBilling($other->getId()))->setEnabled(true)->touchBy('test'));
        $this->em->flush();
        $this->loginAs($this->createUser($other, 'fremd', ['ROLE_SYSTEM_ADMIN']));
        self::assertSame(404, $this->get('/web/abrechnung/lieferscheine/' . $copy));
        $this->post('/web/abrechnung/lieferscheine/' . $copy . '/loeschen');
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice WHERE id = ?', [$copy]));

        // Pilot ohne Abrechnungsrecht
        $this->loginAs($this->createUser($this->tenant, 'pilot'));
        self::assertSame(403, $this->get('/web/abrechnung/lieferscheine'));

        $this->loginAs($this->admin);
        self::assertSame(302, $this->post('/web/abrechnung/lieferscheine/' . $copy . '/loeschen'));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice WHERE id = ?', [$copy]));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$copy]));
    }

    /** Positionszeilen: leere fallen weg, Menge deutsch, Text Pflicht, zweite Zeile rückt nach oben. */
    public function testReadRows(): void
    {
        [$lines, $errors] = DeliveryNotes::readRows([
            ['qty' => '1.000,5', 'unit' => 'kg', 'text1' => 'Blech'],
            ['qty' => '', 'unit' => 'Stück', 'text1' => '', 'text2' => ''],
            ['qty' => '', 'text1' => '', 'text2' => 'nur zweite Zeile'],
            ['qty' => '3', 'text1' => ''],
        ]);
        self::assertSame(1000.5, $lines[0]['qty']);
        self::assertSame('nur zweite Zeile', $lines[1]['text1']);
        self::assertNull($lines[1]['qty']);
        self::assertCount(2, $lines);
        self::assertSame(['Position 3: Bitte gib eine Bezeichnung an.'], $errors);
    }

    /** Ruft eine Seite auf und liefert den Status. */
    private function get(string $uri): int
    {
        $this->client->request('GET', $uri);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Schickt ein Formular per POST (mit Origin wie der Browser) und liefert den Status. */
    private function post(string $uri, array $fields = []): int
    {
        $this->client->request('POST', $uri, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Liefert den Inhalt der letzten Antwort. */
    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
