<?php

namespace App\Controller;

use App\Billing\FormInput;
use App\Billing\MasterData;
use App\Billing\PriceTimeline;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\PriceGroup;
use App\Entity\Billing\TaxiRule;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Stammdaten (Stufe 1b, docs/stufe1-stammdaten-plan.md): Einstellungen, Preisgruppen,
 * Flugarten, Flugzeugpreise, Lehrerpreise, Rollzeit. Eine Seite mit Reitern; jede Aenderung landet im
 * Audit-Log. Preise werden nie ueberschrieben, sondern mit neuem "gueltig ab" ergaenzt.
 * Rechte: Einstellungen = BILLING_SETUP (System-Admin), alles andere = BILLING (zusaetzlich Abrechnung an).
 * Schreibende Aktionen sind POST und damit vom CsrfOriginSubscriber geschuetzt.
 */
final class BillingMasterDataController extends AbstractController
{
    /** Reiter der Seite: Schluessel in der URL => [Titel, Icon]. */
    public const TABS = [
        'einstellungen' => ['Einstellungen', 'edit'],
        'preisgruppen'  => ['Preisgruppen', 'users'],
        'flugarten'     => ['Flugarten', 'list'],
        'flugzeuge'     => ['Flugzeuge', 'plane'],
        'lehrer'        => ['Lehrer', 'award'],
        'rollzeit'      => ['Rollzeit', 'clock'],
    ];

    /** Bekommt Datenbank, Stammdaten-Zugriff, Audit-Log und Rechteprüfung. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly AuditLogger $audit,
        private readonly BillingVoter $voter,
    ) {
    }

    /** Zeigt einen Reiter der Stammdaten-Seite (GET); ?neu=1 bzw. ?bearbeiten=<id> blendet das Formular ein. */
    public function index(Request $request, string $tab): Response
    {
        $this->denyAccessUnlessGranted($tab === 'einstellungen' ? BillingVoter::BILLING_SETUP : BillingVoter::BILLING);

        return $this->renderTab($tab, $request->query->all());
    }

    // ------------------------------------------------------------------ Einstellungen

    /** Speichert die Abrechnungs-Einstellungen des Mandanten (an/aus, Absender, Bank, Zahlungsziel …). */
    public function settingsSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING_SETUP);
        $in = new FormInput($request->request->all());
        $s  = $this->data->settings($this->clientid());

        $values = [
            'enabled'      => $in->flag('enabled'),
            'senderName'   => $in->text('sender_name', 'Der Name des Absenders', 120),
            'senderStreet' => $in->text('sender_street', 'Die Straße', 100),
            'senderZip'    => $in->text('sender_zip', 'Die PLZ', 10),
            'senderCity'   => $in->text('sender_city', 'Der Ort', 60),
            'senderEmail'  => $in->text('sender_email', 'Die Mail-Adresse', 254),
            'senderPhone'  => $in->text('sender_phone', 'Die Telefonnummer', 40),
            'vatId'        => $in->text('vat_id', 'Die USt-IdNr.', 20),
            'taxNumber'    => $in->text('tax_number', 'Die Steuernummer', 30),
            'bankName'     => $in->text('bank_name', 'Der Name der Bank', 80),
            'iban'         => $in->text('iban', 'Die IBAN', 42),
            'bic'          => $in->text('bic', 'Die BIC', 11),
            'terms'        => $in->int('payment_terms_days', 'das Zahlungsziel', 0, 365, true),
            'format'       => $in->text('number_format', 'das Format der Rechnungsnummer', 30, true),
            'vat'          => $in->decimal('default_vat_rate', 'den Standard-MwSt-Satz', 2, '0', '99'),
            'footer'       => $in->text('footer_text', 'Der Fußtext', 2000),
        ];
        if ($values['iban'] !== null && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', strtoupper(str_replace(' ', '', $values['iban'])))) {
            $in->errors[] = 'Die IBAN sieht nicht gültig aus (z. B. DE12 3456 7890 1234 5678 90).';
        }
        if ($values['format'] !== null && !str_contains($values['format'], '{n')) {
            $in->errors[] = 'Das Format der Rechnungsnummer braucht einen Zähler, z. B. {yy}{nnnn}.';
        }
        if ($values['senderEmail'] !== null && !filter_var($values['senderEmail'], FILTER_VALIDATE_EMAIL)) {
            $in->errors[] = 'Die Mail-Adresse des Absenders ist ungültig.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('einstellungen', [], $in->errors, $request->request->all());
        }

        $wasEnabled = $s->isEnabled();
        $s->setEnabled($values['enabled'])->setSenderName($values['senderName'])->setSenderStreet($values['senderStreet'])
          ->setSenderZip($values['senderZip'])->setSenderCity($values['senderCity'])->setSenderEmail($values['senderEmail'])
          ->setSenderPhone($values['senderPhone'])->setVatId($values['vatId'])->setTaxNumber($values['taxNumber'])
          ->setBankName($values['bankName'])->setIban($values['iban'])->setBic($values['bic'])
          ->setPaymentTermsDays($values['terms'])->setNumberFormat($values['format'])
          ->setDefaultVatRate($values['vat'])->setFooterText($values['footer'])
          ->touchBy($this->username());
        $this->em->persist($s);
        $this->em->flush();
        $this->voter->reset();
        $this->audit->log('billing.settings.save', ['enabled' => $values['enabled'], 'was_enabled' => $wasEnabled]);

        $this->addFlash('billing', $values['enabled'] && !$wasEnabled
            ? 'Die Abrechnung ist jetzt eingeschaltet. Die weiteren Reiter sind freigegeben.'
            : 'Einstellungen gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'einstellungen']);
    }

    // ------------------------------------------------------------------ Preisgruppen

    /** Legt eine Preisgruppe an oder ändert sie (Name, Sortierung, aktiv). */
    public function priceGroupSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $in  = new FormInput($request->request->all());
        $id  = (int) $request->request->get('id', 0);

        $g = $id ? $this->data->findPriceGroup($cid, $id) : null;
        if ($id && !$g) {
            throw $this->createNotFoundException('Preisgruppe nicht gefunden.');
        }
        $name = $in->text('name', 'einen Namen', 60, true);
        $sort = $in->int('sort', 'die Sortierung', 0, 999) ?? 0;
        if ($name !== null && $this->data->priceGroupNameTaken($cid, $name, $g?->getId())) {
            $in->errors[] = "Die Preisgruppe „{$name}“ gibt es schon.";
        }
        if ($in->hasErrors()) {
            return $this->renderTab('preisgruppen', $id ? ['bearbeiten' => $id] : ['neu' => 1], $in->errors, $request->request->all());
        }

        $g ??= new PriceGroup($cid, $name);
        $g->setName($name)->setSort($sort)->setActive($in->flag('active'))->touchBy($this->username());
        $this->em->persist($g);
        $this->em->flush();
        $this->audit->log('billing.price_group.save', ['id' => $g->getId(), 'name' => $name, 'active' => $g->isActive()]);
        $this->addFlash('billing', "Preisgruppe „{$name}“ gespeichert.");

        return $this->redirectToRoute('modern_billing', ['tab' => 'preisgruppen']);
    }

    // ------------------------------------------------------------------ Flugarten

    /** Legt eine Flugart an oder ändert sie (Kürzel, Name, Preisart, Lehrer, Landegebühr, Flugzweck, aktiv). */
    public function flightTypeSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $in  = new FormInput($request->request->all());
        $id  = (int) $request->request->get('id', 0);

        $t = $id ? $this->data->findFlightType($cid, $id) : null;
        if ($id && !$t) {
            throw $this->createNotFoundException('Flugart nicht gefunden.');
        }
        $code    = $in->text('code', 'ein Kürzel', 4, true);
        $name    = $in->text('name', 'einen Namen', 60, true);
        $kind    = $in->choice('rate_kind', 'eine Preisart', BillingConst::FLIGHT_RATE_KINDS);
        $sort    = $in->int('sort', 'die Sortierung', 0, 999) ?? 0;
        $purpose = (int) $request->request->get('flight_purpose_id', 0);
        if ($purpose && !array_key_exists($purpose, $this->data->flightPurposes())) {
            $in->errors[] = 'Bitte wähle einen gültigen Flugzweck.';
        }
        if ($code !== null && $this->data->flightTypeCodeTaken($cid, $code, $t?->getId())) {
            $in->errors[] = 'Das Kürzel „' . strtoupper($code) . '“ ist schon vergeben.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('flugarten', $id ? ['bearbeiten' => $id] : ['neu' => 1], $in->errors, $request->request->all());
        }

        $t ??= new FlightType($cid, $code, $name);
        $t->setCode($code)->setName($name)->setRateKind($kind)->setWithInstructor($in->flag('with_instructor'))
          ->setNoLandingFee($in->flag('no_landing_fee'))->setFlightPurposeId($purpose ?: null)
          ->setSort($sort)->setActive($in->flag('active'))->touchBy($this->username());
        $this->em->persist($t);
        $this->em->flush();
        $this->audit->log('billing.flight_type.save', ['id' => $t->getId(), 'code' => $t->getCode()]);
        $this->addFlash('billing', "Flugart {$t->getCode()} gespeichert.");

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugarten']);
    }

    // ------------------------------------------------------------------ Flugzeuge

    /** Legt einen neuen Flugzeugpreis ab einem Datum an (alter Preis gilt bis zum Vortag weiter). */
    public function aircraftRateSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $in  = new FormInput($request->request->all());

        $aircraft = $this->data->findAircraft($cid, (int) $request->request->get('aircraft_id', 0));
        if (!$aircraft) {
            $in->errors[] = 'Bitte wähle ein Flugzeug.';
        }
        $groupId = (int) $request->request->get('price_group_id', 0);
        $group   = $groupId ? $this->data->findPriceGroup($cid, $groupId) : null;
        if ($groupId && !$group) {
            $in->errors[] = 'Bitte wähle eine gültige Preisgruppe.';
        }
        $kind  = $in->choice('rate_kind', 'eine Preisart (Charter oder Schule)', BillingConst::RATE_KINDS);
        $from  = $in->date('valid_from', 'das Datum „gültig ab“');
        $price = $in->decimal('price_per_min', 'den Preis pro Minute', 5, '0', '1000');
        $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        $basis = $in->choice('billing_basis', 'die Abrechnungsgrundlage', BillingConst::BILLING_BASES);
        if ($aircraft && $kind && $from && $this->data->aircraftRateExists($cid, $aircraft->getId(), $kind, $group, $from)) {
            $in->errors[] = 'Für dieses Flugzeug, diese Preisart und Preisgruppe gibt es ab ' . $from->format('d.m.Y')
                . ' schon einen Preis. Lösche ihn zuerst, wenn er falsch ist.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('flugzeuge', ['neu' => 1], $in->errors, $request->request->all());
        }

        $r = new AircraftRate($cid, $aircraft->getId(), $group, $kind, $from, $price, $vat);
        $r->setBillingBasis($basis)->setRemark($in->text('remark', 'Die Bemerkung', 255))->touchBy($this->username());
        $this->em->persist($r);
        $this->em->flush();
        $this->audit->log('billing.aircraft_rate.create', [
            'id' => $r->getId(), 'aircraft' => $aircraft->getKennung(), 'kind' => $kind,
            'group' => $group?->getName(), 'valid_from' => $from->format('Y-m-d'), 'price_per_min' => $price,
        ]);
        $this->addFlash('billing', sprintf('Neuer Preis für %s ab %s gespeichert.', $aircraft->getKennung(), $from->format('d.m.Y')));

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge']);
    }

    /** Speichert MTOW und Lärmschutzklasse eines Flugzeugs (für die Landegebühren). */
    public function aircraftDataSave(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $aircraft = $this->data->findAircraft($this->clientid(), $id);
        if (!$aircraft) {
            throw $this->createNotFoundException('Flugzeug nicht gefunden.');
        }
        $in    = new FormInput($request->request->all());
        $mtow  = $in->int('mtow_kg', 'das MTOW', 1, 100000);
        $noise = $in->text('noise_class', 'Die Lärmschutzklasse', 10);
        if ($in->hasErrors()) {
            return $this->renderTab('flugzeuge', [], $in->errors);
        }
        $aircraft->setMtowKg($mtow)->setNoiseClass($noise);
        $this->em->flush();
        $this->audit->log('billing.aircraft_data.save', ['aircraft' => $aircraft->getKennung(), 'mtow_kg' => $mtow, 'noise_class' => $noise]);
        $this->addFlash('billing', "Daten von {$aircraft->getKennung()} gespeichert.");

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge']);
    }

    // ------------------------------------------------------------------ Lehrer

    /** Legt einen neuen Lehrerpreis ab einem Datum an (für alle Lehrer oder einen bestimmten). */
    public function instructorRateSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $in  = new FormInput($request->request->all());

        $instructor = (int) $request->request->get('instructor_account_id', 0) ?: null;
        if ($instructor !== null && !array_key_exists($instructor, $this->data->instructors($cid))) {
            $in->errors[] = 'Bitte wähle einen Fluglehrer aus der Liste.';
        }
        $from  = $in->date('valid_from', 'das Datum „gültig ab“');
        $price = $in->decimal('price_per_min', 'den Preis pro Minute', 5, '0', '1000');
        $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        if ($from && $this->data->instructorRateExists($cid, $instructor, $from)) {
            $in->errors[] = 'Für diesen Lehrer gibt es ab ' . $from->format('d.m.Y') . ' schon einen Preis. Lösche ihn zuerst, wenn er falsch ist.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('lehrer', ['neu' => 1], $in->errors, $request->request->all());
        }

        $r = new InstructorRate($cid, $instructor, $from, $price, $vat);
        $r->setRemark($in->text('remark', 'Die Bemerkung', 255))->touchBy($this->username());
        $this->em->persist($r);
        $this->em->flush();
        $this->audit->log('billing.instructor_rate.create', [
            'id' => $r->getId(), 'instructor' => $instructor, 'valid_from' => $from->format('Y-m-d'), 'price_per_min' => $price,
        ]);
        $this->addFlash('billing', 'Neuer Lehrerpreis ab ' . $from->format('d.m.Y') . ' gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'lehrer']);
    }

    // ------------------------------------------------------------------ Rollzeit

    /** Legt eine neue Rollzeit-Regel ab einem Datum an (optional nur für einen Platz oder ein Flugzeug). */
    public function taxiRuleSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $in  = new FormInput($request->request->all());

        $from   = $in->date('valid_from', 'das Datum „gültig ab“');
        $before = $in->int('minutes_before', 'die Minuten vor dem Start', 0, 60, true);
        $after  = $in->int('minutes_after', 'die Minuten nach der Landung', 0, 60, true);
        $icao   = $in->icao('airport_icao', 'Der Flugplatz');
        $acId   = (int) $request->request->get('aircraft_id', 0) ?: null;
        if ($acId !== null && !$this->data->findAircraft($cid, $acId)) {
            $in->errors[] = 'Bitte wähle ein gültiges Flugzeug.';
        }
        if ($from && $this->data->taxiRuleExists($cid, $from, $icao, $acId)) {
            $in->errors[] = 'Ab ' . $from->format('d.m.Y') . ' gibt es für diese Auswahl schon eine Regel. Lösche sie zuerst, wenn sie falsch ist.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('rollzeit', ['neu' => 1], $in->errors, $request->request->all());
        }

        $r = new TaxiRule($cid, $from, $before, $after, $icao, $acId);
        $r->setRemark($in->text('remark', 'Die Bemerkung', 255))->touchBy($this->username());
        $this->em->persist($r);
        $this->em->flush();
        $this->audit->log('billing.taxi_rule.create', [
            'id' => $r->getId(), 'valid_from' => $from->format('Y-m-d'), 'before' => $before, 'after' => $after,
            'airport' => $icao, 'aircraft' => $acId,
        ]);
        $this->addFlash('billing', 'Neue Rollzeit-Regel ab ' . $from->format('d.m.Y') . ' gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'rollzeit']);
    }

    // ------------------------------------------------------------------ Löschen

    /**
     * Löscht einen falsch erfassten Preis bzw. eine Regel (Flugzeugpreis, Lehrerpreis, Rollzeit).
     * Solange es noch keine Rechnungen gibt, ist das gefahrlos; sobald Rechnungen entstehen
     * (Stufe 3), dürfen nur noch nie benutzte Einträge gelöscht werden.
     */
    public function entryDelete(string $kind, int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        [$entry, $tab] = match ($kind) {
            'flugzeugpreis' => [$this->data->findAircraftRate($cid, $id), 'flugzeuge'],
            'lehrerpreis'   => [$this->data->findInstructorRate($cid, $id), 'lehrer'],
            'rollzeit'      => [$this->data->findTaxiRule($cid, $id), 'rollzeit'],
            default         => [null, null],
        };
        if (!$entry) {
            throw $this->createNotFoundException('Eintrag nicht gefunden.');
        }
        $this->audit->log('billing.' . $kind . '.delete', [
            'id' => $id, 'valid_from' => $entry->getValidFrom()->format('Y-m-d'),
            'price_per_min' => method_exists($entry, 'getPricePerMin') ? $entry->getPricePerMin() : null,
        ]);
        $this->em->remove($entry);
        $this->em->flush();
        $this->addFlash('billing', 'Eintrag gelöscht.');

        return $this->redirectToRoute('modern_billing', ['tab' => $tab]);
    }

    // ------------------------------------------------------------------ intern

    /**
     * Baut die Daten eines Reiters zusammen und zeigt die Seite.
     *
     * @param array $query  Anzeige-Parameter (neu, bearbeiten, anzeige)
     * @param list<string> $errors Fehlermeldungen des letzten Speicherns
     * @param array $posted Eingaben des fehlgeschlagenen Formulars (werden wieder angezeigt)
     */
    private function renderTab(string $tab, array $query, array $errors = [], array $posted = []): Response
    {
        $cid     = $this->clientid();
        $enabled = $this->voter->isEnabled($cid);
        $today   = new \DateTimeImmutable('today');
        $vars    = [
            'tab'      => $tab,
            'tabs'     => self::TABS,
            'enabled'  => $enabled,
            'errors'   => $errors,
            'posted'   => $posted,
            'neu'      => !empty($query['neu']) || ($errors && empty($query['bearbeiten'])),
            'editId'   => (int) ($query['bearbeiten'] ?? 0),
            'showAll'  => ($query['anzeige'] ?? '') === 'alle',
            'settings' => $this->data->settings($cid),
            'today'    => $today,
        ];

        $groups = $this->data->priceGroups($cid);
        $vars['groups'] = $groups;

        switch ($tab) {
            case 'flugarten':
                $vars['types']    = $this->data->flightTypes($cid);
                $vars['purposes'] = $this->data->flightPurposes();
                break;
            case 'flugzeuge':
                $aircraft = $this->data->aircraft($cid);
                $byPlane  = [];
                foreach ($this->data->aircraftRates($cid) as $r) {
                    $byPlane[$r->getAircraftId()][] = $r;
                }
                $vars['aircraft']     = $aircraft;
                $vars['aircraftList'] = $aircraft;
                $vars['rates']        = [];
                foreach ($aircraft as $a) {
                    $vars['rates'][$a->getId()] = PriceTimeline::build(
                        $byPlane[$a->getId()] ?? [],
                        static fn (AircraftRate $r) => $r->getRateKind() . '|' . ($r->getPriceGroup()?->getName() ?? ''),
                        $today,
                    );
                }
                break;
            case 'lehrer':
                $vars['instructors'] = $this->data->instructors($cid);
                $vars['rates']       = PriceTimeline::build(
                    $this->data->instructorRates($cid),
                    static fn (InstructorRate $r) => (string) ($r->getInstructorAccountId() ?? 0),
                    $today,
                );
                break;
            case 'rollzeit':
                $vars['aircraftList'] = $this->data->aircraft($cid);
                $vars['rules']        = PriceTimeline::build(
                    $this->data->taxiRules($cid),
                    static fn (TaxiRule $r) => ($r->getAirportIcao() ?? '') . '|' . ($r->getAircraftId() ?? 0),
                    $today,
                );
                break;
        }
        $response = $this->render('modern/billing/masterdata.html.twig', $vars);
        $response->setExpires(new \DateTime());

        return $response;
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }

    /** Liefert den Benutzernamen des angemeldeten Nutzers (für "angelegt/geändert von"). */
    private function username(): string
    {
        return (string) $this->getUser()->getUsername();
    }
}
