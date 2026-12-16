<?php

namespace App\Entity;

use Symfony\Component\Validator\ExecutionContext;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\Cache;

/**
 * App\Entity\FresBooking
 *
 *
 */
#[ORM\Table(name: 'FRes_booking')]
// Indizes wie in der Datenbank (Stand sql/2026-12-*). Fremdschluessel: src/Doctrine/SchemaForeignKeys.php
#[ORM\Index(name: 'itemstart', columns: ['itemstart'])]
#[ORM\Index(name: 'itemstop', columns: ['itemstop'])]
#[ORM\Index(name: 'flightPurposeID', columns: ['flightPurposeID'])]
#[ORM\Index(name: 'createdByUserID', columns: ['createdByUserID'])]
#[ORM\Index(name: 'idx_client_aircraft_start', columns: ['clientid', 'aircraftID', 'itemstart'])]
#[ORM\Index(name: 'idx_client_fi_start', columns: ['clientid', 'flightinstructor', 'itemstart'])]
#[ORM\Index(name: 'idx_client_owner_start', columns: ['clientid', 'owner_user_id', 'itemstart'])]
#[ORM\Index(name: 'fk_booking_aircraftid', columns: ['aircraftID'])]
#[ORM\Index(name: 'fk_booking_airfieldid', columns: ['airfieldID'])]
#[ORM\Index(name: 'fk_booking_owner_user_id', columns: ['owner_user_id'])]
#[ORM\Index(name: 'fk_booking_flightinstructor', columns: ['flightinstructor'])]
#[ORM\Index(name: 'fk_booking_created_by_user_id', columns: ['created_by_user_id'])]
#[ORM\Index(name: 'fk_booking_updated_by_user_id', columns: ['updated_by_user_id'])]
#[ORM\Index(name: 'fk_booking_cancelled_by_user_id', columns: ['cancelled_by_user_id'])]
#[ORM\Cache(usage: 'NONSTRICT_READ_WRITE')]
#[ORM\Entity]
class FresBooking
{  
    /**
     * @var string $clientid
     */
    #[ORM\Column(name: 'clientid', type: 'integer', nullable: false, options: ['default' => 1])]
    private $clientid;

    /**
     * @var integer $id
     */
    #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private $id;

    /**
     * @var datetime $changeddate
     */
    #[ORM\Column(name: 'changedDate', type: 'datetime', nullable: false, options: ['default' => new CurrentTimestamp()])]
    private $changeddate;

    /**
     * ALT – nur noch mitgepflegt (= updatedByUserId), Rueckfall auf alten Code.
     * Nicht direkt lesen/schreiben; wird ueber setUpdatedByUserId() gesetzt.
     */
    #[ORM\Column(name: 'changedByUserID', type: 'integer', nullable: true)]
    private $changedbyuserid;

    /**
     * @var datetime $createddate
     */
    #[ORM\Column(name: 'createdDate', type: 'datetime', nullable: false)]
    private $createddate;

    /**
     * ALT – enthaelt trotz des Namens den INHABER (= ownerUserId), nur noch mitgepflegt
     * fuer den Rueckfall auf alten Code. Nicht direkt lesen/schreiben; wird ueber
     * setOwnerUserId() gesetzt. Fuer "angelegt von" gilt createdByUserId.
     */
    #[ORM\Column(name: 'createdByUserID', type: 'integer', nullable: true)]
    private $createdbyuserid;

    // --- Inhaber/Ersteller/Aenderung/Storno (docs/buchung-inhaber-plan.md) ---

    /** Wem gehoert die Reservierung (fliegt/zahlt) – "Reserviert fuer". */
    #[ORM\Column(name: 'owner_user_id', type: 'integer', nullable: true)]
    private ?int $ownerUserId = null;

    /** Wer hat die Reservierung angelegt – "Angelegt von". Altdaten: NULL (unbekannt). */
    #[ORM\Column(name: 'created_by_user_id', type: 'integer', nullable: true)]
    private ?int $createdByUserId = null;

    /** Wer hat zuletzt geaendert – "Zuletzt geaendert von". */
    #[ORM\Column(name: 'updated_by_user_id', type: 'integer', nullable: true)]
    private ?int $updatedByUserId = null;

    /** Storno-Zeitpunkt (Ortszeit wie itemstart). Altstornos: NULL (unbekannt). */
    #[ORM\Column(name: 'cancelled_at', type: 'datetime', nullable: true)]
    private ?\DateTime $cancelledAt = null;

    /** Wer hat storniert. Altstornos: NULL (unbekannt). */
    #[ORM\Column(name: 'cancelled_by_user_id', type: 'integer', nullable: true)]
    private ?int $cancelledByUserId = null;

    /**
     * @var integer $aircraftid
     */
    #[ORM\Column(name: 'aircraftID', type: 'integer', nullable: false, options: ['default' => 0])]
    private $aircraftid;

    /**
     * @var integer $airfieldid
     */
    #[ORM\Column(name: 'airfieldID', type: 'integer', nullable: true)]
    private $airfieldid;

    /**
     * @var integer $flightpurposeid
     */
    #[ORM\Column(name: 'flightPurposeID', type: 'integer', nullable: true)]
    private $flightpurposeid;

    /**
     * @var datetime $itemstart
     */
    #[ORM\Column(name: 'itemstart', type: 'datetime', nullable: false)]
    private $itemstart;

    /**
     * @var datetime $itemstop
     */
    #[ORM\Column(name: 'itemstop', type: 'datetime', nullable: false)]
    private $itemstop;

    /**
     * @var text $description
     */
    #[ORM\Column(name: 'description', type: 'text', length: 16777215, nullable: true)]
    private $description;

    /**
     * @var text $emailinfoi
     */
    #[ORM\Column(name: 'emailinfoi', type: 'text', length: 16777215, nullable: true)]
    private $emailinfoi;

    /**
     * @var text $emailinfoe
     */
    #[ORM\Column(name: 'emailinfoe', type: 'text', length: 16777215, nullable: true)]
    private $emailinfoe;

    /**
     * @var string $status
     */
    #[ORM\Column(name: 'status', type: 'string', length: 30, nullable: false, options: ['default' => '0'])]
    private $status;

    /**
     * @var integer $flightinstructor
     */
    #[ORM\Column(name: 'flightinstructor', type: 'integer', nullable: true)]
    private $flightinstructor;

    /** Stand der Flugerfassung (Stufe 2): null = offen/erfasst über Flüge, 'kein_flug' = reserviert, aber nicht geflogen. */
    #[ORM\Column(name: 'capture_state', type: 'string', length: 10, nullable: true)]
    private ?string $captureState = null;

    /** Grund zu „kein Flug" (Wetter, Technik …). */
    #[ORM\Column(name: 'capture_note', type: 'string', length: 255, nullable: true)]
    private ?string $captureNote = null;

    public const CAPTURE_NO_FLIGHT = 'kein_flug';

    /** Liefert den Stand der Flugerfassung. */
    public function getCaptureState(): ?string { return $this->captureState; }
    /** Liefert den Grund zu „kein Flug“. */
    public function getCaptureNote(): ?string { return $this->captureNote; }
    /** Vermerkt „kein Flug“ mit Grund oder hebt den Vermerk auf ($state = null). */
    public function setCapture(?string $state, ?string $note = null): void
    {
        if ($state !== null && $state !== self::CAPTURE_NO_FLIGHT) {
            throw new \InvalidArgumentException("Unbekannter Erfassungsstand: {$state}");
        }
        $this->captureState = $state;
        $this->captureNote  = $state === null ? null : ($note === '' ? null : $note);
    }

    /**
     * Set clientid
     *
     * @param integer $clientid
     */
    public function setClientid($clientid)
    {
        $this->clientid = $clientid;
    }

    /**
     * Get clientid
     *
     * @return integer 
     */
    public function getClientid()
    {
        return $this->clientid;
    }

    /**
     * Get id
     *
     * @return integer 
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Set changeddate
     *
     * @param datetime $changeddate
     */
    public function setChangeddate($changeddate)
    {
        $this->changeddate = $changeddate;
    }

    /**
     * Get changeddate
     *
     * @return datetime 
     */
    public function getChangeddate()
    {
        return $this->changeddate;
    }

    /** Inhaber setzen; pflegt das alte Feld createdByUserID mit. */
    public function setOwnerUserId(?int $userId): void
    {
        $this->ownerUserId     = $userId;
        $this->createdbyuserid = $userId;   // uebergangsweise mitpflegen
    }

    public function getOwnerUserId(): ?int
    {
        return $this->ownerUserId;
    }

    public function setCreatedByUserId(?int $userId): void
    {
        $this->createdByUserId = $userId;
    }

    public function getCreatedByUserId(): ?int
    {
        return $this->createdByUserId;
    }

    /** Letzten Aenderer setzen; pflegt das alte Feld changedByUserID mit. */
    public function setUpdatedByUserId(?int $userId): void
    {
        $this->updatedByUserId = $userId;
        $this->changedbyuserid = $userId;   // uebergangsweise mitpflegen
    }

    public function getUpdatedByUserId(): ?int
    {
        return $this->updatedByUserId;
    }

    /** Storno vermerken. Ein bereits vermerktes Storno wird nicht ueberschrieben. */
    public function markCancelled(?int $byUserId): void
    {
        if ($this->cancelledAt !== null) {
            return;
        }
        $this->cancelledAt       = new \DateTime();
        $this->cancelledByUserId = $byUserId;
    }

    public function getCancelledAt(): ?\DateTime
    {
        return $this->cancelledAt;
    }

    public function getCancelledByUserId(): ?int
    {
        return $this->cancelledByUserId;
    }

    /**
     * Set createddate
     *
     * @param datetime $createddate
     */
    public function setCreateddate($createddate)
    {
        $this->createddate = $createddate;
    }

    /**
     * Get createddate
     *
     * @return datetime 
     */
    public function getCreateddate()
    {
        return $this->createddate;
    }

    /**
     * Set aircraftid
     *
     * @param integer $aircraftid
     */
    public function setAircraftid($aircraftid)
    {
        $this->aircraftid = $aircraftid;
    }

    /**
     * Get aircraftid
     *
     * @return integer 
     */
    public function getAircraftid()
    {
        return $this->aircraftid;
    }

    /**
     * Set airfieldid
     *
     * @param integer $airfieldid
     */
    public function setAirfieldid($airfieldid)
    {
        $this->airfieldid = $airfieldid;
    }

    /**
     * Get airfieldid
     *
     * @return integer 
     */
    public function getAirfieldid()
    {
        return $this->airfieldid;
    }

    /**
     * Set flightpurposeid
     *
     * @param integer $flightpurposeid
     */
    public function setFlightpurposeid($flightpurposeid)
    {
        $this->flightpurposeid = $flightpurposeid;
    }

    /**
     * Get flightpurposeid
     *
     * @return integer 
     */
    public function getFlightpurposeid()
    {
        return $this->flightpurposeid;
    }

    /**
     * Set itemstart
     *
     * @param datetime $itemstart
     */
    public function setItemstart($itemstart)
    {
        $this->itemstart = $itemstart;
    }

    /**
     * Get itemstart
     *
     * @return datetime 
     */
    public function getItemstart()
    {
        return $this->itemstart;
    }

    /**
     * Set itemstop
     *
     * @param datetime $itemstop
     */
    public function setItemstop($itemstop)
    {
        $this->itemstop = $itemstop;
    }

    /**
     * Get itemstop
     *
     * @return datetime 
     */
    public function getItemstop()
    {
        return $this->itemstop;
    }

    /**
     * Set description
     *
     * @param text $description
     */
    public function setDescription($description)
    {
        $this->description = $description;
    }

    /**
     * Get description
     *
     * @return text 
     */
    public function getDescription()
    {
        return $this->description;
    }

    /**
     * Set emailinfoi
     *
     * @param text $emailinfoi
     */
    public function setEmailinfoi($emailinfoi)
    {
        $this->emailinfoi = $emailinfoi;
    }

    /**
     * Get emailinfoi
     *
     * @return text 
     */
    public function getEmailinfoi()
    {
        return $this->emailinfoi;
    }

    /**
     * Set emailinfoe
     *
     * @param text $emailinfoe
     */
    public function setEmailinfoe($emailinfoe)
    {
        $this->emailinfoe = $emailinfoe;
    }

    /**
     * Get emailinfoe
     *
     * @return text 
     */
    public function getEmailinfoe()
    {
        return $this->emailinfoe;
    }

    /**
     * Set status
     *
     * @param string $status
     */
    public function setStatus($status)
    {
        $this->status = $status;
    }

    /**
     * Get status
     *
     * @return string 
     */
    public function getStatus()
    {
        return $this->status;
    }

    /**
     * Set flightinstructor
     *
     * @param integer $flightinstructor
     */
    public function setFlightinstructor($flightinstructor)
    {
        $this->flightinstructor = $flightinstructor;
    }

    /**
     * Get flightinstructor
     *
     * @return integer 
     */
    public function getFlightinstructor()
    {
        return $this->flightinstructor;
    }

    /*
    // Diese Funktion wird wegen eines Softwarebugs in Symfony nicht verwendet
    public function isCorrect()
    {
        if ($this->getItemstart() >= $this->getItemstop()) return FALSE;
    }
    */
}