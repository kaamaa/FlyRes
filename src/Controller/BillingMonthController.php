<?php

namespace App\Controller;

use App\Billing\InvoiceCloser;
use App\Billing\MonthActions;
use App\Billing\MonthOverview;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\MonthCheck;
use App\Security\Voter\BillingVoter;
use App\Service\OpenTabs;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Monatsabrechnung: der Monatsablauf in vier Schritten auf einer Seite – Flugzeuge und Shop, Flugplätze
 * (Landegebühren), Rechnungen, Versand – dazu der Abgleich der Landegebühren eines Platzes. Recht BILLING; POSTs sind
 * über den CsrfOriginSubscriber geschützt.
 */
final class BillingMonthController extends AbstractController
{
    /** Bekommt Monatsstand, Änderungen und Datenbank. */
    public function __construct(
        private readonly MonthOverview $overview,
        private readonly MonthActions $actions,
        private readonly EntityManagerInterface $em,
        private readonly BillingVoter $voter,
        private readonly OpenTabs $tabs,
    ) {
    }

    /** Zeigt die Monatsübersicht (GET ?monat=JJJJ-MM, vorgeschlagen: Vormonat). */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid       = $this->clientid();
        $month     = self::monthFrom($request);
        $aircraft  = $this->overview->aircraft($cid, $month);
        $shop      = $this->overview->shop($cid, $month);
        $airfields = $this->overview->airfields($cid, $month);
        $invoices  = $this->overview->invoices($cid, $month);
        $steps     = MonthOverview::steps($aircraft, $shop, $airfields, $invoices);
        $s         = $this->em->find(ClientBilling::class, $cid);
        $cand      = in_array(2, $steps['done'], true) ? array_filter($this->overview->candidates($cid, $month), static fn ($c) => $c['ok'] || $c['items']) : [];

        return $this->render('modern/billing/month.html.twig', [
            'enabled' => $this->voter->isEnabled($cid), 'settings' => $s, 'missing' => $s ? InvoiceCloser::missingSettings($s) : [],
            'month' => $month, 'years' => range((int) date('Y') - 4, (int) date('Y')), 'openTabs' => self::tabItems($this->tabs, null),
            'aircraft' => $aircraft, 'shop' => $shop, 'airfields' => $airfields, 'invoices' => $invoices, 'steps' => $steps,
            'candidates' => $cand, 'drafts' => array_filter($invoices, static fn ($i) => $i['status'] === 'entwurf'),
            'ready' => array_filter($invoices, static fn ($i) => $i['status'] === 'entwurf' && !$i['problems']),
            'unsent' => array_filter($invoices, static fn ($i) => $i['status'] === 'abgeschlossen' && $i['sent_at'] === null),
        ]);
    }

    /** Shop für den Monat bestätigen bzw. Bestätigung aufheben (POST monat, aktion=bestaetigen|aufheben). */
    public function shop(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $month = MonthOverview::parseMonth($request->request->get('monat'));
        $on    = $request->request->get('aktion') !== 'aufheben';
        $this->actions->confirmShop($this->clientid(), $month, $on, $this->user());
        $this->addFlash('billing', $on ? sprintf('Shop für %s als vollständig bestätigt.', self::monthName($month)) : 'Bestätigung des Shops aufgehoben.');

        return $this->redirectToRoute('modern_month', ['monat' => $month->format('Y-m')]);
    }

    /** Abgleich der Landegebühren eines Platzes: alle Landungen des Monats chronologisch (GET ?monat=). */
    public function airfield(string $icao, Request $request, ?array $posted = null, array $errors = []): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid   = $this->clientid();
        $month = MonthOverview::parseMonth((string) ($request->query->get('monat') ?? $request->request->get('monat')));
        $icao  = strtoupper($icao);
        $info  = null;
        foreach ($this->overview->airfields($cid, $month) as $a) {
            $info = $a['icao'] === $icao ? $a : $info;
        }
        if (!$info) {
            $this->addFlash('billing_error', sprintf('Am Platz %s gibt es im %s keine Landungen.', $icao, self::monthName($month)));

            return $this->redirectToRoute('modern_month', ['monat' => $month->format('Y-m')]);
        }
        $check = $info['check'] ?? $this->overview->check($cid, $month, MonthCheck::AREA_AIRFIELD, $icao);
        $key   = self::tabKey('P', $icao, $month);
        $this->tabs->touch('monat', $key, $icao . ' · ' . self::monthName($month), $this->generateUrl('modern_month_airfield', ['icao' => $icao, 'monat' => $month->format('Y-m')]));

        return $this->render('modern/billing/month_airfield.html.twig', [
            'month' => $month, 'icao' => $icao, 'info' => $info, 'check' => $check,
            'landings' => $this->overview->landings($cid, $month, $icao), 'accounts' => $this->accounts($cid), 'planes' => $this->planes($cid),
            'posted' => $posted, 'errors' => $errors, 'openTabs' => self::tabItems($this->tabs, $key),
            'docNumber' => $posted['doc_number'] ?? $check?->getDocNumber(), 'docAmount' => $posted['doc_amount'] ?? ($check?->getDocAmount() !== null ? number_format((float) $check->getDocAmount(), 2, ',', '.') : ''),
        ]);
    }

    /** Speichert den Abgleich eines Platzes; „pruefen" markiert ihn zusätzlich als geprüft, „aufheben" nimmt das zurück. */
    public function airfieldSave(string $icao, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid    = $this->clientid();
        $post   = $request->request->all();
        $month  = MonthOverview::parseMonth((string) ($post['monat'] ?? ''));
        $action = (string) ($post['aktion'] ?? 'speichern');
        $icao   = strtoupper($icao);
        $back   = $this->redirectToRoute('modern_month_airfield', ['icao' => $icao, 'monat' => $month->format('Y-m')]);

        if ($action === 'aufheben') {
            $this->actions->confirmAirfield($cid, $month, $icao, false, $this->user());
            $this->addFlash('billing', sprintf('Prüfung von %s aufgehoben.', $icao));

            return $back;
        }
        $res = $this->actions->saveAirfield($cid, $month, $icao, (array) ($post['betrag'] ?? []), $post['doc_number'] ?? null, $post['doc_amount'] ?? null, $this->user());
        if ($res['errors']) {
            return $this->airfield($icao, $request, $post, array_merge(['Nichts gespeichert – bitte prüfe die Eingaben:'], $res['errors']));
        }
        if ($action !== 'pruefen') {
            $this->addFlash('billing', $res['changed'] ? sprintf('Gespeichert: %d %s geändert.', $res['changed'], $res['changed'] === 1 ? 'Betrag' : 'Beträge') : 'Gespeichert.');

            return $back;
        }
        $c = $this->actions->confirmAirfield($cid, $month, $icao, true, $this->user());
        $this->addFlash($c['ok'] ? 'billing' : 'billing_error', $c['message']);

        return $c['ok'] ? $this->redirectToRoute('modern_month', ['monat' => $month->format('Y-m')]) : $back;
    }

    /** Erstellt die Rechnungsentwürfe des Monats für alle abrechenbaren Kunden (POST monat). */
    public function createInvoices(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid   = $this->clientid();
        $month = MonthOverview::parseMonth($request->request->get('monat'));
        $s     = $this->em->find(ClientBilling::class, $cid);
        if (!$s || !$s->isEnabled()) {
            $this->addFlash('billing_error', 'Die Abrechnung ist noch nicht eingeschaltet (Stammdaten → Einstellungen).');
        } else {
            $r = $this->actions->createInvoices($cid, $month, $this->user());
            $this->addFlash($r['run'] ? 'billing' : 'billing_error', $r['run']
                ? sprintf('%d %s mit %d %s erstellt. Unten siehst du, wo noch etwas fehlt.', $r['invoices'], $r['invoices'] === 1 ? 'Rechnung' : 'Rechnungen',
                    $r['flights'], $r['flights'] === 1 ? 'Flug' : 'Flügen')
                : 'Es gab nichts abzurechnen.');
        }

        return $this->redirectToRoute('modern_month', ['monat' => $month->format('Y-m'), '_fragment' => 'rechnungen']);
    }

    /** Schließt alle Rechnungen des Monats ohne Problem ab (POST monat; Recht BILLING_CHECK). */
    public function closeReady(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING_CHECK);
        $month = MonthOverview::parseMonth($request->request->get('monat'));
        $r     = $this->actions->closeReady($this->clientid(), $month, $this->user());
        if ($r['closed']) {
            $this->addFlash('billing', sprintf('%d %s abgeschlossen.%s', $r['closed'], $r['closed'] === 1 ? 'Rechnung' : 'Rechnungen',
                $r['skipped'] ? sprintf(' %d mit Problem %s noch offen.', $r['skipped'], $r['skipped'] === 1 ? 'bleibt' : 'bleiben') : ''));
        }
        foreach ($r['failed'] as $f) {
            $this->addFlash('billing_error', $f);
        }
        if (!$r['closed'] && !$r['failed']) {
            $this->addFlash('billing_error', 'Keine Rechnung ohne Problem zum Abschließen.');
        }

        return $this->redirectToRoute('modern_month', ['monat' => $month->format('Y-m'), '_fragment' => 'rechnungen']);
    }

    /** Monat aus ?jahr=&mon= (Auswahlboxen) oder ?monat=JJJJ-MM, sonst der vorgeschlagene. */
    private static function monthFrom(Request $request): \DateTimeImmutable
    {
        $y = (int) $request->query->get('jahr');
        $m = (int) $request->query->get('mon');
        if ($y >= 2000 && $y <= 2100 && $m >= 1 && $m <= 12) {
            return new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m));
        }

        return MonthOverview::parseMonth($request->query->get('monat'));
    }

    /** Schlüssel eines Reiters der Monatsabrechnung: F = Bordbuch eines Flugzeugs, P = Landegebühren eines Platzes. */
    public static function tabKey(string $kind, string|int $id, \DateTimeImmutable $month): string
    {
        return $kind . $id . '-' . $month->format('Y-m');
    }

    /** Geöffnete Reiter der Monatsabrechnung (Bordbücher, Plätze) für die Kopfzeile, mit × zum Schließen. */
    public static function tabItems(OpenTabs $tabs, ?string $active): array
    {
        return array_map(static fn (array $t) => $t + ['icon' => str_starts_with($t['key'], 'P') ? 'pin' : 'plane', 'close' => ['area' => 'monat', 'key' => $t['key']]],
            $tabs->items('monat', $active));
    }

    /** Monatsname wie „November 2026". */
    public static function monthName(\DateTimeImmutable $m): string
    {
        return ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'][(int) $m->format('n') - 1] . ' ' . $m->format('Y');
    }

    /** Namen der Konten (ID => „Vorname Nachname"). */
    private function accounts(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, firstname, lastname FROM FRes_accounts WHERE clientid = ?', [$cid]) as $r) {
            $out[(int) $r['id']] = trim($r['firstname'] . ' ' . $r['lastname']);
        }

        return $out;
    }

    /** Kennzeichen der Flugzeuge (ID => Kennung). */
    private function planes(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, kennung FROM FRes_aircraft WHERE clientid = ?', [$cid]) as $r) {
            $out[(int) $r['id']] = (string) $r['kennung'];
        }

        return $out;
    }

    /** Liefert den Benutzernamen. */
    private function user(): string
    {
        return $this->getUser()->getUserIdentifier();
    }

    /** Liefert die Mandanten-ID. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
