<?php

namespace App\Controller;

use App\Billing\Customers;
use App\Billing\FormInput;
use App\Billing\LandingFeeCalculator;
use App\Billing\MasterData;
use App\Billing\PriceTimeline;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\LandingFeeRule;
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
 * Abrechnung → Stammdaten (Stufe 1b, docs/stufe1-stammdaten-plan.md): Einstellungen, Sonderpreise,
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
        'flugarten'     => ['Flugarten', 'list'],
        'flugzeuge'     => ['Flugzeuge', 'plane'],
        'lehrer'        => ['Lehrer', 'award'],
        'rollzeit'      => ['Rollzeit', 'clock'],
        'landegebuehren' => ['Landegebühren', 'pin'],
        'artikel'       => ['Artikel', 'tag'],
        'kunden'        => ['Kunden', 'user'],
    ];

    /** Wochentage fuer Formulare: Ziffer (1 = Mo) => Kurzname. */
    public const WEEKDAYS = ['1' => 'Mo', '2' => 'Di', '3' => 'Mi', '4' => 'Do', '5' => 'Fr', '6' => 'Sa', '7' => 'So'];

    /** Bekommt Datenbank, Stammdaten-Zugriff, Audit-Log und Rechteprüfung. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly AuditLogger $audit,
        private readonly BillingVoter $voter,
        private readonly Customers $customers,
        private readonly \App\Billing\Letterhead $letterhead,
        private readonly \App\Billing\DraftEditor $editor,
        private readonly \App\Billing\SpecialRates $specials,
    ) {
    }

    /** Zeigt einen Reiter der Stammdaten-Seite (GET); ?neu=1 bzw. ?bearbeiten=<id> blendet das Formular ein. */
    public function index(Request $request, string $tab): Response
    {
        $this->denyAccessUnlessGranted($tab === 'einstellungen' ? BillingVoter::BILLING_SETUP : BillingVoter::BILLING);
        // Kunden bearbeitet man auf der gemeinsamen Kundenseite (CustomerController)
        if ($tab === 'kunden' && $request->query->get('bearbeiten')) {
            return $this->redirectToRoute('modern_user_edit', ['id' => (int) $request->query->get('bearbeiten'), 'von' => 'kunden']);
        }
        if ($tab === 'kunden' && $request->query->get('neu')) {
            return $this->redirectToRoute('modern_user_new', ['login' => 0, 'von' => 'kunden']);
        }
        // Sonderpreise für einzelne Kunden stehen jetzt beim Flugzeug (alle Flugzeugpreise an einer Stelle)
        if ($tab === 'sonderpreise') {
            return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge'] + array_intersect_key($request->query->all(), ['beenden' => 1]));
        }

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
            'portal'       => $in->flag('customer_portal'),
            'senderName'   => $in->text('sender_name', 'Der Name des Absenders', 120),
            'senderStreet' => $in->text('sender_street', 'Die Straße', 100),
            'senderZip'    => $in->text('sender_zip', 'Die PLZ', 10),
            'senderCity'   => $in->text('sender_city', 'Der Ort', 60),
            'senderEmail'  => $in->text('sender_email', 'Die Mail-Adresse', 254),
            'senderPhone'  => $in->text('sender_phone', 'Die Telefonnummer', 40),
            'contactName'  => $in->text('contact_name', 'Der Ansprechpartner', 80),
            'vatId'        => $in->text('vat_id', 'Die USt-IdNr.', 20),
            'taxNumber'    => $in->text('tax_number', 'Die Steuernummer', 30),
            'bankName'     => $in->text('bank_name', 'Der Name der Bank', 80),
            'iban'         => $in->text('iban', 'Die IBAN', 42),
            'bic'          => $in->text('bic', 'Die BIC', 11),
            'terms'        => $in->int('payment_terms_days', 'das Zahlungsziel', 0, 365, true),
            'format'       => $in->text('number_format', 'das Format der Rechnungsnummer', 30, true),
            'vat'          => $in->decimal('default_vat_rate', 'den Standard-MwSt-Satz', 2, '0', '99'),
            'footer'       => $in->text('footer_text', 'Der Fußtext', 2000),
            'noise'        => $in->text('noise_classes', 'Die Liste der Lärmklassen', 255),
            'testMail'     => $in->text('test_mail', 'Die Test-Adresse', 254),
            'mailSubject'  => $in->text('mail_subject', 'Der Betreff der Rechnungs-Mail', 200),
            'mailText'     => $in->text('mail_text', 'Der Text der Rechnungs-Mail', 5000),
            'mailBcc'      => $in->text('mail_bcc', 'Die Kopie-Adresse', 254),
        ];
        if ($values['mailBcc'] !== null && !filter_var($values['mailBcc'], FILTER_VALIDATE_EMAIL)) {
            $in->errors[] = 'Die Kopie-Adresse für Rechnungs-Mails ist ungültig.';
        }
        foreach (\App\Entity\Billing\ClientBilling::splitNoiseClasses($values['noise']) as $nc) {
            if (mb_strlen($nc) > 10) {
                $in->errors[] = "Die Lärmklasse „{$nc}“ ist zu lang (höchstens 10 Zeichen).";
            }
        }
        if ($values['iban'] !== null && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', strtoupper(str_replace(' ', '', $values['iban'])))) {
            $in->errors[] = 'Die IBAN sieht nicht gültig aus (z. B. DE12 3456 7890 1234 5678 90).';
        }
        if ($values['format'] !== null && !str_contains($values['format'], '{n')) {
            $in->errors[] = 'Das Format der Rechnungsnummer braucht einen Zähler, z. B. {yy}{nnnn}.';
        }
        if ($values['testMail'] !== null && !filter_var($values['testMail'], FILTER_VALIDATE_EMAIL)) {
            $in->errors[] = 'Die Test-Adresse für den Probebetrieb ist ungültig.';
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
          ->setSenderPhone($values['senderPhone'])->setContactName($values['contactName'])->setVatId($values['vatId'])->setTaxNumber($values['taxNumber'])
          ->setBankName($values['bankName'])->setIban($values['iban'])->setBic($values['bic'])
          ->setPaymentTermsDays($values['terms'])->setNumberFormat($values['format'])
          ->setDefaultVatRate($values['vat'])->setFooterText($values['footer'])->setNoiseClasses($values['noise'])
          ->setTestMail($values['testMail'])->setCustomerPortal($values['portal'])
          ->setMailTemplate($values['mailSubject'], $values['mailText'], $values['mailBcc'])->touchBy($this->username());
        $this->em->persist($s);
        $this->em->flush();
        $this->voter->reset();
        $this->audit->log('billing.settings.save', ['enabled' => $values['enabled'], 'was_enabled' => $wasEnabled, 'customer_portal' => $values['portal']]);

        $this->addFlash('billing', $values['enabled'] && !$wasEnabled
            ? 'Die Abrechnung ist jetzt eingeschaltet. Die weiteren Reiter sind freigegeben.'
            : 'Einstellungen gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'einstellungen']);
    }

    // ------------------------------------------------------------------ Sonderpreise

    /** Legt eine Sonderpreis-Regel an: Kunde(n), Charterflugzeug, Preis €/h brutto, gültig ab. */
    public function specialRateSave(Request $request, \App\Billing\SpecialRates $specials): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $post = $request->request->all();
        $in   = new FormInput($post);
        $from  = $in->date('valid_from', 'das Datum „gültig ab“');
        $price = $in->decimal('price_per_hour', 'den Sonderpreis', 2, '0', '60000');
        $accounts = array_map('intval', (array) ($post['accounts'] ?? []));
        $errors = array_merge($in->errors, $specials->create($cid, (int) ($post['aircraft_id'] ?? 0), $from, $in->hasErrors() ? null : $price,
            $accounts, number_format((float) $this->data->settings($cid)->getDefaultVatRate(), 2, '.', ''), $this->username()));
        if ($errors) {
            $labels = array_column($specials->customerChoices($cid), 'label', 'id');
            $post['customers'] = array_values(array_filter(array_map(static fn (int $id) => isset($labels[$id]) ? ['id' => $id, 'label' => $labels[$id]] : null, $accounts)));

            return $this->renderTab('flugzeuge', ['neu' => 1, 'fuer' => 'kunden'], array_values(array_unique($errors)), $post);
        }
        $this->audit->log('billing.special_rate.create', ['aircraft' => (int) $post['aircraft_id'], 'valid_from' => $from->format('Y-m-d'),
            'price_per_hour' => $price, 'accounts' => $accounts]);
        $this->addFlash('billing', 'Sonderpreis gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge']);
    }

    /** Löscht eine Sonderpreis-Regel (Kennzeichen) – nur Fehleingaben, die auf keinem Beleg stehen. */
    public function specialRateDelete(int $id, \App\Billing\SpecialRates $specials): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $rule = $specials->find($this->clientid(), $id) ?? throw $this->createNotFoundException('Sonderpreis nicht gefunden.');
        $errors = $specials->delete($rule, $this->username());
        if ($errors) {
            return $this->renderTab('flugzeuge', ['anzeige' => 'alle'], $errors);
        }
        $this->audit->log('billing.special_rate.delete', ['id' => $id]);
        $this->addFlash('billing', 'Sonderpreis gelöscht.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge']);
    }

    /** Beendet eine Sonderpreis-Regel zum eingegebenen Tag (gilt bis einschließlich). */
    public function specialRateEnd(Request $request, int $id, \App\Billing\SpecialRates $specials): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $rule = $specials->find($this->clientid(), $id) ?? throw $this->createNotFoundException('Sonderpreis nicht gefunden.');
        $in   = new FormInput($request->request->all());
        $to   = $in->date('valid_to', 'das Datum „gilt bis“');
        $errors = $in->hasErrors() ? $in->errors : $specials->end($rule, $to, $this->username());
        if ($errors) {
            return $this->renderTab('flugzeuge', ['beenden' => $id], $errors);
        }
        $this->audit->log('billing.special_rate.end', ['id' => $id, 'valid_to' => $to->format('Y-m-d')]);
        $this->addFlash('billing', 'Sonderpreis beendet: gilt bis ' . $to->format('d.m.Y') . '.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'flugzeuge']);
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
        $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        // Preis wahlweise als €/h brutto (Preisgruppen-Reiter) – gespeichert wird immer €/Min netto
        $hour  = trim((string) $request->request->get('price_per_hour_gross', ''));
        $price = $hour !== '' ? $in->decimal('price_per_hour_gross', 'den Preis pro Stunde', 2, '0', '60000') : $in->decimal('price_per_min', 'den Preis pro Minute', 5, '0', '1000');
        if ($hour !== '' && $price !== null && $vat !== null) {
            $price = number_format((float) $price / 60 / (1 + (float) $vat / 100), 5, '.', '');
        }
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

    /** Beendet einen Gruppenpreis eines Flugzeugs zum eingegebenen Tag (gilt bis einschließlich). */
    public function aircraftRateEnd(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $rate = $this->data->findAircraftRate($cid, $id) ?? throw $this->createNotFoundException('Preis nicht gefunden.');
        $in   = new FormInput($request->request->all());
        $to   = $in->date('valid_to', 'das Datum „gilt bis“');
        $kennung = (string) $this->data->findAircraft($cid, $rate->getAircraftId())?->getKennung();
        $errors = $in->hasErrors() ? $in->errors : $this->data->endAircraftRate($rate, $to, $kennung, $this->username());
        if ($errors) {
            return $this->renderTab('flugzeuge', ['preis_beenden' => $id], $errors);
        }
        $this->audit->log('billing.aircraft_rate.end', ['id' => $id, 'valid_to' => $to->format('Y-m-d')]);
        $this->addFlash('billing', sprintf('Preis für %s (Gruppe %s) beendet: gilt bis %s, danach der Preis für alle.',
            $kennung, $rate->getPriceGroup()->getName(), $to->format('d.m.Y')));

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
        $list  = $this->data->settings($this->clientid())->noiseClassList();
        if ($noise !== null && $list && !in_array($noise, $list, true) && $noise !== $aircraft->getNoiseClass()) {
            $in->errors[] = 'Bitte wähle eine Lärmklasse aus der Liste (Einstellungen → Lärmklassen).';
        }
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
        $pilot = (int) $request->request->get('pilot_account_id', 0) ?: null;
        if ($pilot !== null && $instructor === null) {
            $in->errors[] = 'Ein Preis nur für einen Schüler braucht einen bestimmten Fluglehrer.';
        } elseif ($pilot !== null && !array_key_exists($pilot, $this->data->students($cid))) {
            $in->errors[] = 'Bitte wähle den Schüler aus der Liste.';
        }
        $from  = $in->date('valid_from', 'das Datum „gültig ab“');
        $price = $in->decimal('price_per_min', 'den Preis pro Minute', 5, '0', '1000');
        $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        if ($from && $this->data->instructorRateExists($cid, $instructor, $from, $pilot)) {
            $in->errors[] = 'Für diesen Lehrer' . ($pilot ? ' und Schüler' : '') . ' gibt es ab ' . $from->format('d.m.Y') . ' schon einen Preis. Lösche ihn zuerst, wenn er falsch ist.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('lehrer', ['neu' => 1], $in->errors, $request->request->all());
        }

        $r = new InstructorRate($cid, $instructor, $from, $price, $vat);
        $r->setPilotAccountId($pilot)->setRemark($in->text('remark', 'Die Bemerkung', 255))->touchBy($this->username());
        $this->em->persist($r);
        $this->em->flush();
        $this->audit->log('billing.instructor_rate.create', [
            'id' => $r->getId(), 'instructor' => $instructor, 'pilot' => $pilot, 'valid_from' => $from->format('Y-m-d'), 'price_per_min' => $price,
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

    // ------------------------------------------------------------------ Landegebühren

    /** Setzt den Merker „schickt uns eine Rechnung“ für einen Platz (POST platz, rechnung=1|0). */
    public function airfieldSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $icao = strtoupper(trim((string) $request->request->get('platz')));
        if (!preg_match('/^[A-Z0-9]{4}$/', $icao)) {
            $this->addFlash('billing_error', 'Bitte einen Platz mit ICAO-Kennung (4 Zeichen) wählen.');

            return $this->redirectToRoute('modern_billing', ['tab' => 'landegebuehren']);
        }
        $on = $request->request->get('rechnung') === '1';
        $this->data->setAirfieldInvoicing($this->clientid(), $icao, $on, $this->username());
        $this->addFlash('billing', $on
            ? sprintf('%s schickt eine Rechnung: Landegebühren werden berechnet und im Monatsablauf abgeglichen.', $icao)
            : sprintf('%s schickt keine Rechnung: dort zahlt der Pilot vor Ort, FlyRes berechnet keine Landegebühr.', $icao));

        return $this->redirectToRoute('modern_billing', ['tab' => 'landegebuehren', 'platz' => $icao]);
    }

    /** Legt eine neue Landegebühr-Regel an (Platz, Bedingungen, Gültigkeit, Betrag netto oder brutto). */
    public function landingFeeSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $post = $request->request->all();
        $in   = new FormInput($post);

        $icao     = $in->icao('airport_icao', 'den Flugplatz', true);
        $acId     = (int) ($post['aircraft_id'] ?? 0) ?: null;
        $mtowFrom = $in->int('mtow_from', 'MTOW von', 0, 100000);
        $mtowTo   = $in->int('mtow_to', 'MTOW bis', 0, 100000);
        $noise    = $in->text('noise_class', 'Die Lärmschutzklasse', 10);
        $kind     = (string) ($post['rate_kind'] ?? '');
        $days     = implode('', array_map('strval', (array) ($post['weekdays'] ?? [])));
        $tFrom    = $in->time('time_from', 'Uhrzeit von');
        $tTo      = $in->time('time_to', 'Uhrzeit bis');
        $from     = $in->date('valid_from', 'das Datum „gültig ab“');
        $to       = $in->date('valid_to', 'das Datum „gültig bis“', false);
        $price    = $in->decimal('price', 'die Gebühr je Landung', 5, '0', '100000');
        $flat     = !empty($post['is_flat']);
        if ($flat) {
            // Pauschale gilt für den ganzen Platz: Bedingungen werden nicht verwendet
            $acId = $mtowFrom = $mtowTo = $noise = $tFrom = $tTo = null;
            $kind = '';
            $days = '1234567';
        }
        $basis    = $in->choice('price_basis', 'netto oder brutto', BillingConst::PRICE_BASES);
        $vat      = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');

        if ($acId !== null && !$this->data->findAircraft($cid, $acId)) {
            $in->errors[] = 'Bitte wähle ein gültiges Flugzeug.';
        }
        if ($acId !== null && ($mtowFrom !== null || $mtowTo !== null)) {
            $in->errors[] = 'Bitte entweder ein Flugzeug oder eine Gewichtsklasse angeben, nicht beides.';
        }
        if ($mtowFrom !== null && $mtowTo !== null && $mtowFrom > $mtowTo) {
            $in->errors[] = 'MTOW von darf nicht größer sein als MTOW bis.';
        }
        if ($kind !== '' && !in_array($kind, BillingConst::RATE_KINDS, true)) {
            $in->errors[] = 'Bitte wähle Schule, Charter oder beide.';
        }
        if (!preg_match('/[1-7]/', $days)) {
            $in->errors[] = 'Bitte wähle mindestens einen Wochentag.';
        }
        if ($tFrom && $tTo && $tFrom >= $tTo) {
            $in->errors[] = 'Die Uhrzeit „von“ muss vor „bis“ liegen.';
        }
        if ($from && $to && $to < $from) {
            $in->errors[] = '„Gültig bis“ darf nicht vor „gültig ab“ liegen.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('landegebuehren', ['neu' => 1], $in->errors, $post);
        }

        $r = new LandingFeeRule($cid, $icao, $from, $price);
        $r->setAircraftId($acId)->setMtowRange($mtowFrom, $mtowTo)->setNoiseClass($noise)
          ->setRateKind($kind === '' ? null : $kind)->setWeekdays($days)->setTimeRange($tFrom, $tTo)
          ->setValidTo($to)->setPriceBasis($basis)->setVatRate($vat)->setFlat($flat)
          ->setRemark($in->text('remark', 'Die Bemerkung', 255))->touchBy($this->username());
        $this->em->persist($r);
        $this->em->flush();
        $this->audit->log('billing.landing_fee.create', [
            'id' => $r->getId(), 'airport' => $icao, 'aircraft' => $acId, 'valid_from' => $from->format('Y-m-d'),
            'price' => $price, 'basis' => $basis, 'flat' => $flat,
        ]);
        $this->addFlash('billing', "Landegebühr-Regel für {$icao} gespeichert.");

        return $this->redirectToRoute('modern_billing', ['tab' => 'landegebuehren', 'platz' => $icao]);
    }

    /** Formatiert einen Preis für das Formular: zwei Nachkommastellen, mehr nur wenn nötig („4,58333“). */
    private static function priceText(string $price): string
    {
        $text = rtrim(number_format((float) $price, 5, ',', ''), '0');
        [$int, $dec] = explode(',', $text) + [1 => ''];

        return $int . ',' . str_pad($dec, 2, '0');
    }

    // ------------------------------------------------------------------ Artikel

    /** Legt einen Artikel an oder ändert ihn (Kürzel, Name, Einheit, Gruppe, aktiv); beim Anlegen optional mit erstem Preis. */
    public function articleSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $post = $request->request->all();
        $in   = new FormInput($post);
        $id   = (int) ($post['id'] ?? 0);

        $a = $id ? $this->data->findArticle($cid, $id) : null;
        if ($id && !$a) {
            throw $this->createNotFoundException('Artikel nicht gefunden.');
        }
        $code  = $in->text('code', 'ein Kürzel', 25, true);
        $name  = $in->text('name', 'einen Namen', 120, true);
        $unit  = $in->text('unit', 'eine Einheit', 10, true);
        $group = $in->text('group_name', 'Die Gruppe', 40);
        if ($code !== null && $this->data->articleCodeTaken($cid, $code, $a?->getId())) {
            $in->errors[] = "Das Kürzel „{$code}“ ist schon vergeben.";
        }
        // Erster Preis nur beim Anlegen, und nur wenn ein Preis eingetragen ist
        $price = $from = $vat = null;
        if (!$a && trim((string) ($post['price_net'] ?? '')) !== '') {
            $price = $in->decimal('price_net', 'den Preis', 5, '0', '1000000');
            $from  = $in->date('valid_from', 'das Datum „gültig ab“');
            $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        }
        if ($in->hasErrors()) {
            return $this->renderTab('artikel', $id ? ['bearbeiten' => $id] : ['neu' => 1], $in->errors, $post);
        }

        $a ??= new Article($cid, $code, $name);
        $a->setCode($code)->setName($name)->setUnit($unit)->setGroupName($group)
          ->setActive((bool) ($post['active'] ?? false))->touchBy($this->username());
        $this->em->persist($a);
        if ($price !== null) {
            $this->em->persist((new ArticlePrice($a, null, $from, $price, $vat))->touchBy($this->username()));
        }
        $this->em->flush();
        $this->audit->log('billing.article.save', ['id' => $a->getId(), 'code' => $code, 'first_price' => $price]);
        $this->addFlash('billing', "Artikel „{$name}“ gespeichert.");

        return $this->redirectToRoute('modern_billing', ['tab' => 'artikel', 'bearbeiten' => $a->getId()]);
    }

    /** Legt einen neuen Artikelpreis ab einem Datum an (optional für eine Preisgruppe). */
    public function articlePriceSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $post = $request->request->all();
        $in   = new FormInput($post);

        $a = $this->data->findArticle($cid, (int) ($post['article_id'] ?? 0));
        if (!$a) {
            throw $this->createNotFoundException('Artikel nicht gefunden.');
        }
        $groupId = (int) ($post['price_group_id'] ?? 0);
        $group   = $groupId ? $this->data->findPriceGroup($cid, $groupId) : null;
        if ($groupId && !$group) {
            $in->errors[] = 'Bitte wähle eine gültige Preisgruppe.';
        }
        $from  = $in->date('valid_from', 'das Datum „gültig ab“');
        $vat   = $in->decimal('vat_rate', 'den MwSt-Satz', 2, '0', '99');
        // Preis wahlweise brutto (Preisgruppen-Reiter) – gespeichert wird immer netto
        $grossIn = trim((string) ($post['price_gross'] ?? ''));
        $price = $grossIn !== '' ? $in->decimal('price_gross', 'den Preis', 2, '0', '1000000') : $in->decimal('price_net', 'den Preis', 5, '0', '1000000');
        if ($grossIn !== '' && $price !== null && $vat !== null) {
            $price = number_format((float) $price / (1 + (float) $vat / 100), 5, '.', '');
        }
        if ($from && !$in->hasErrors() && $this->data->articlePriceExists($a, $group, $from)) {
            $in->errors[] = 'Für diesen Artikel und diese Preisgruppe gibt es ab ' . $from->format('d.m.Y') . ' schon einen Preis. Lösche ihn zuerst, wenn er falsch ist.';
        }
        if ($in->hasErrors()) {
            return $this->renderTab('artikel', ['bearbeiten' => $a->getId(), 'preis' => 1], $in->errors, $post);
        }

        $p = (new ArticlePrice($a, $group, $from, $price, $vat))->touchBy($this->username());
        $this->em->persist($p);
        $this->em->flush();
        $this->audit->log('billing.article_price.create', [
            'id' => $p->getId(), 'article' => $a->getCode(), 'group' => $group?->getName(),
            'valid_from' => $from->format('Y-m-d'), 'price_net' => $price,
        ]);
        $this->addFlash('billing', 'Neuer Preis für „' . $a->getName() . '“ ab ' . $from->format('d.m.Y') . ' gespeichert.');

        return $this->redirectToRoute('modern_billing', ['tab' => 'artikel', 'bearbeiten' => $a->getId()]);
    }

    // ------------------------------------------------------------------ Löschen

    /**
     * Löscht einen falsch erfassten Preis bzw. eine Regel (Flugzeugpreis, Lehrerpreis, Rollzeit,
     * Landegebühr-Regel, Artikelpreis).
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
            'landegebuehr'  => [$this->data->findLandingFeeRule($cid, $id), 'landegebuehren'],
            'artikelpreis'  => [$this->data->findArticlePrice($cid, $id), 'artikel'],
            default         => [null, null],
        };
        if (!$entry) {
            throw $this->createNotFoundException('Eintrag nicht gefunden.');
        }
        $this->audit->log('billing.' . $kind . '.delete', [
            'id' => $id, 'valid_from' => $entry->getValidFrom()->format('Y-m-d'),
            'price' => match (true) {
                method_exists($entry, 'getPricePerMin') => $entry->getPricePerMin(),
                method_exists($entry, 'getPriceNet')    => $entry->getPriceNet(),
                method_exists($entry, 'getPrice')       => $entry->getPrice(),
                default                                 => null,
            },
        ]);
        $back = ['tab' => $tab] + ($entry instanceof ArticlePrice ? ['bearbeiten' => $entry->getArticle()->getId()] : [])
              + ($entry instanceof LandingFeeRule ? ['platz' => $entry->getAirportIcao()] : []);
        $this->em->remove($entry);
        $this->em->flush();
        $this->addFlash('billing', 'Eintrag gelöscht.');

        return $this->redirectToRoute('modern_billing', $back);
    }

    // ------------------------------------------------------------------ Kunden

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
            'hasLetterhead' => ($lh = $this->letterhead->path($cid)) !== null,
            'letterheadSince' => $lh !== null && ($t = @filemtime($lh)) ? (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone('Europe/Berlin')) : null,
            'mailDefaults' => ['subject' => \App\Billing\InvoiceSender::DEFAULT_SUBJECT, 'text' => \App\Billing\InvoiceSender::DEFAULT_TEXT,
                'placeholders' => \App\Billing\InvoiceSender::PLACEHOLDERS],
        ];

        $groups = $this->data->priceGroups($cid);
        $vars['groups'] = $groups;
        $post = $posted;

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
                // Sonderpreise einzelner Kunden je Flugzeug (beendete nur mit „Alle Preise“ bzw. beim Beenden)
                $vars['spEnd']       = (int) ($query['beenden'] ?? 0);
                $vars['rateEnd']     = (int) ($query['preis_beenden'] ?? 0);
                $vars['specialsByPlane'] = [];
                foreach ($this->specials->list($cid, $vars['showAll'] || $vars['spEnd'] > 0) as $sp) {
                    $vars['specialsByPlane'][(int) $sp['aircraft_id']][] = $sp;
                }
                $vars['spCustomers'] = $this->specials->customerChoices($cid);
                $vars['spPost']      = $post ?? [];
                // flache Listen für die Ansicht „Für wen“ (je Personenkreis über alle Flugzeuge)
                $vars['rateRows'] = $vars['specialRows'] = [];
                foreach ($aircraft as $a) {
                    foreach ($vars['rates'][$a->getId()] as $rows) {
                        foreach ($rows as $row) {
                            $vars['rateRows'][] = ['kennung' => $a->getKennung(), 'aircraftId' => $a->getId(), 'row' => $row];
                        }
                    }
                    foreach ($vars['specialsByPlane'][$a->getId()] ?? [] as $sp) {
                        $vars['specialRows'][] = $sp;
                    }
                }
                // Auswahl „Kunden mit Sonderpreis“: nur Kunden, die bei einem Flugzeug einen Sonderpreis haben
                $labels = array_column($vars['spCustomers'], 'label', 'id');
                $spFilter = [];
                foreach ($vars['specialRows'] as $sp) {
                    foreach ($sp['customers'] as $c) {
                        $spFilter[$c['id']] ??= ['id' => $c['id'], 'label' => $labels[$c['id']] ?? $c['name'], 'planes' => []];
                        $spFilter[$c['id']]['planes'][$sp['kennung']] = $sp['kennung'];
                    }
                }
                usort($spFilter, static fn ($x, $y) => strcasecmp($x['label'], $y['label']));
                $vars['spFilterCustomers'] = array_map(static fn ($c) => ['planes' => array_values($c['planes'])] + $c, $spFilter);
                $vars['fuer']        = (string) ($query['fuer'] ?? ($post['fuer'] ?? 'alle'));
                $vars['groupSizes']  = $this->data->priceGroupSizes($cid);
                // Auswahl: Preisgruppen mit eigenen Flugzeugpreisen (z. B. Fluglehrer), mit Flugzeugen
                $grpFilter = [];
                foreach ($vars['rateRows'] as $x) {
                    $g = $x['row']['entry']->getPriceGroup();
                    if ($g && $g->isActive() && ($vars['showAll'] || !in_array($x['row']['status'], ['abgeloest', 'beendet'], true))) {
                        $grpFilter[$g->getId()] ??= ['id' => $g->getId(), 'name' => $g->getName(), 'size' => $vars['groupSizes'][$g->getId()] ?? 0, 'planes' => []];
                        $grpFilter[$g->getId()]['planes'][$x['kennung']] = $x['kennung'];
                    }
                }
                $vars['spFilterGroups'] = array_values(array_map(static fn ($g) => ['planes' => array_values($g['planes'])] + $g, $grpFilter));
                // Filter „Gruppe“: nur die Preise dieser Preisgruppe
                $gid = (int) ($query['gruppe'] ?? 0);
                $vars['gruppe'] = $gid ? (array_values(array_filter($groups, static fn ($g) => $g->getId() === $gid))[0] ?? null) : null;
                // Filter „Kunde“: nur seine Sonderregeln (seine Preisgruppe, seine Sonderpreise), nicht der Normalpreis
                $kunde = (int) ($query['kunde'] ?? 0);
                $vars['kunde'] = $kunde ? ['id' => $kunde, 'label' => array_column($vars['spCustomers'], 'label', 'id')[$kunde] ?? ('Kunde ' . $kunde),
                    'group' => $this->data->effectivePriceGroup($cid, $kunde)] : null;
                break;
            case 'lehrer':
                $vars['instructors'] = $this->data->instructors($cid);
                $vars['students']    = $this->data->students($cid);
                $vars['rates']       = PriceTimeline::build(
                    $this->data->instructorRates($cid),
                    static fn (InstructorRate $r) => ($r->getInstructorAccountId() ?? 0) . '|' . ($r->getPilotAccountId() ?? 0),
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
            case 'landegebuehren':
                $this->landingFeeVars($cid, $query, $posted, $vars);
                break;
            case 'artikel':
                $this->articleVars($cid, $query, $vars, $today);
                break;
            case 'kunden':
                $this->customerVars($cid, $query, $vars);
                break;
        }

        $response = $this->render('modern/billing/masterdata.html.twig', $vars);
        $response->setExpires(new \DateTime());

        return $response;
    }

    /**
     * Daten fuer den Reiter Landegebuehren: Regeln (optional gefiltert nach Platz), Vorlage fuer
     * "Als Vorlage", und das Ergebnis des Testfelds ("Was kostet eine Landung …?").
     */
    private function landingFeeVars(int $cid, array $query, array $posted, array &$vars): void
    {
        $icao                 = strtoupper(trim((string) ($query['platz'] ?? '')));
        $vars['platz']        = $icao;
        $vars['billingAirfields'] = $this->data->billingAirfields($cid);
        $vars['airports']     = array_values(array_unique(array_merge($this->data->landingFeeAirports($cid), array_keys($vars['billingAirfields']))));
        sort($vars['airports']);
        $all                  = $this->data->landingFeeRules($cid, $icao ?: null);
        // beendete Regeln (ersetzt durch eine Entgeltordnung oder "gueltig bis" vorbei) nur auf Wunsch zeigen
        $today                = new \DateTimeImmutable('today');
        $ended                = static fn (LandingFeeRule $r): bool => $r->isSuperseded() || ($r->getValidTo() !== null && $r->getValidTo() < $today);
        $vars['showReplaced'] = !empty($query['ersetzte']);
        $vars['replacedCount'] = count(array_filter($all, $ended));
        $vars['rules']        = $vars['showReplaced'] ? $all : array_values(array_filter($all, static fn ($r) => !$ended($r)));
        $vars['aircraftList'] = $this->data->aircraft($cid);
        $vars['weekdays']     = self::WEEKDAYS;
        // „wirkt": wann eine Regel wegen genauerer Regeln tatsächlich greift (z. B. Schule Sa ab 13:00)
        $byAirport = [];
        foreach ($this->data->landingFeeRules($cid, $icao ?: null) as $r) {
            $byAirport[$r->getAirportIcao()][] = $r;
        }
        $vars['effective'] = [];
        foreach ($vars['rules'] as $r) {
            $vars['effective'][$r->getId()] = LandingFeeCalculator::effective($r, $byAirport[$r->getAirportIcao()] ?? [], $today);
        }
        // in Rechnungen korrigierte Landegebühren (Hinweis „Regel prüfen"), optional nur für den gewählten Platz
        $vars['deviations']   = array_values(array_filter($this->editor->deviations($cid), static fn ($d) => !$icao || $d['icao'] === $icao));

        // "Als Vorlage": Formular mit den Werten einer bestehenden Regel vorbelegen
        $tpl = !$posted && !empty($query['vorlage']) ? $this->data->findLandingFeeRule($cid, (int) $query['vorlage']) : null;
        if ($tpl) {
            $vars['posted'] = [
                'airport_icao' => $tpl->getAirportIcao(), 'aircraft_id' => $tpl->getAircraftId(),
                'mtow_from' => $tpl->getMtowFrom(), 'mtow_to' => $tpl->getMtowTo(), 'noise_class' => $tpl->getNoiseClass(),
                'rate_kind' => $tpl->getRateKind() ?? '', 'weekdays' => str_split($tpl->getWeekdays()),
                'time_from' => $tpl->getTimeFrom()?->format('H:i'), 'time_to' => $tpl->getTimeTo()?->format('H:i'),
                'valid_from' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
                'price' => self::priceText($tpl->getPrice()), 'price_basis' => $tpl->getPriceBasis(), 'is_flat' => $tpl->isFlat() ? '1' : '',
                'vat_rate' => number_format((float) $tpl->getVatRate(), 2, ',', ''), 'remark' => $tpl->getRemark(),
            ];
            $vars['neu'] = true;
        }

        // Testfeld: nur rechnen, wenn ein Platz angegeben ist
        $test = ['icao' => strtoupper(trim((string) ($query['t_platz'] ?? ''))), 'aircraft' => (int) ($query['t_flugzeug'] ?? 0),
                 'kind' => (string) ($query['t_art'] ?? 'school'), 'date' => (string) ($query['t_datum'] ?? ''),
                 'time' => (string) ($query['t_zeit'] ?? '12:00'), 'result' => null, 'error' => null];
        if ($test['icao'] !== '') {
            $plane = $test['aircraft'] ? $this->data->findAircraft($cid, $test['aircraft']) : null;
            $at    = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $test['date'] . ' ' . $test['time']);
            if (!$plane) {
                $test['error'] = 'Bitte wähle ein Flugzeug.';
            } elseif ($at === false) {
                $test['error'] = 'Bitte gib Datum und Uhrzeit an.';
            } else {
                $test['result'] = LandingFeeCalculator::calculate(
                    $this->data->landingFeeRules($cid, $test['icao']), $at,
                    in_array($test['kind'], BillingConst::RATE_KINDS, true) ? $test['kind'] : null,
                    $plane->getId(), $plane->getMtowKg(), $plane->getNoiseClass(),
                );
                $test['plane'] = $plane;
                $test['at']    = $at;
            }
        }
        $vars['test'] = $test;
    }

    /** Daten fuer den Reiter Artikel: Liste mit aktuellem Standardpreis, Filter (Gruppe, Status, Suche), bearbeiteter Artikel mit Preisverlauf. */
    private function articleVars(int $cid, array $query, array &$vars, \DateTimeImmutable $today): void
    {
        $group  = (string) ($query['gruppe'] ?? '');
        $search = trim((string) ($query['q'] ?? ''));
        $vars['gruppe']        = $group;
        $vars['q']             = $search;
        $vars['articleGroups'] = $this->data->articleGroups($cid);
        $status = (string) ($query['status'] ?? '');
        $vars['status']        = in_array($status, ['aktiv', 'inaktiv'], true) ? $status : '';
        $vars['articles']      = $this->data->articles($cid, $group, $search, match ($vars['status']) {
            'aktiv' => true, 'inaktiv' => false, default => null,
        });
        $vars['showPriceForm'] = !empty($query['preis']);

        // aktueller Standardpreis je Artikel (Preis ohne Preisgruppe, heute gueltig)
        $byArticle = [];
        foreach ($this->data->articlePrices($cid) as $p) {
            if ($p->getPriceGroup() === null) {
                $byArticle[$p->getArticle()->getId()][] = $p;
            }
        }
        $vars['currentPrice'] = [];
        foreach ($byArticle as $id => $list) {
            $vars['currentPrice'][$id] = PriceTimeline::validOn($list, $today);
        }

        $edit = $vars['editId'] ? $this->data->findArticle($cid, $vars['editId']) : null;
        $vars['editArticle']  = $edit;
        $vars['articlePrices'] = $edit ? PriceTimeline::build(
            $this->data->articlePrices($cid, $edit),
            static fn (ArticlePrice $p) => $p->getPriceGroup()?->getName() ?? '',
            $today,
        ) : [];
    }

    /** Daten für den Reiter Kunden: Liste mit Suche/Filter, bearbeiteter Kunde, nächste freie Kundennummer. */
    private function customerVars(int $cid, array $query, array &$vars): void
    {
        $vars['q']        = trim((string) ($query['q'] ?? ''));
        $vars['filter']   = (string) ($query['zugang'] ?? '');
        $vars['filters']  = Customers::FILTERS;
        $vars['customerList'] = $this->customers->list($cid, $vars['q'], array_key_exists($vars['filter'], Customers::FILTERS) ? $vars['filter'] : '');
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
