<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\Cache;

/**
 * App\Entity\FresAircraft
 *
 *
 */
#[ORM\Table(name: 'FRes_aircraft')]
#[ORM\Index(name: 'clients', columns: ['clientid'])]
#[ORM\Index(name: 'status', columns: ['status'])]
#[ORM\Index(name: 'aircrafttype', columns: ['aircrafttype'])]
#[ORM\Index(name: 'kennung', columns: ['kennung'])]
#[ORM\Index(name: 'idx_clientid_is_deleted', columns: ['clientid', 'is_deleted'])]
#[ORM\Entity]
#[ORM\Cache(usage: 'NONSTRICT_READ_WRITE')]
class FresAircraft
{
    use SoftDeletableTrait;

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
     * @var string $aircraft
     */
    #[ORM\Column(name: 'aircraft', type: 'string', length: 100, nullable: true)]
    private $aircraft;

    /**
     * @var string $kennung
     */
    #[ORM\Column(name: 'kennung', type: 'string', length: 100, nullable: true)]
    private $kennung;

    /**
     * @var string $adminids
     */
    #[ORM\Column(name: 'adminIDs', type: 'string', length: 100, nullable: true)]
    private $adminids;
    
    /**
     * @var string $status
     */
    #[ORM\Column(name: 'status', type: 'string', length: 30, nullable: true, options: ['default' => '0'])]
    private $status;
    
    /**
     * @var string $aircrafttype
     */
    #[ORM\Column(name: 'aircrafttype', type: 'integer', nullable: false)]
    private $aircrafttype;
    
    /**
     * @var integer $advancebooking
     */
    #[ORM\Column(name: 'advancebooking', type: 'integer', nullable: false, options: ['default' => 0])]
    private $advancebooking;  

    /** Hoechstabfluggewicht in kg – fuer Landegebuehr-Regeln nach Gewichtsklasse (Abrechnung). */
    #[ORM\Column(name: 'mtow_kg', type: 'integer', nullable: true)]
    private ?int $mtowKg = null;

    /** Laermschutzklasse/-zeugnis, frei (z. B. "Kap. 10", "A", "B") – fuer Landegebuehr-Regeln. */
    #[ORM\Column(name: 'noise_class', type: 'string', length: 10, nullable: true)]
    private ?string $noiseClass = null;

    /** Liefert das Höchstabfluggewicht (MTOW) in kg. */
    public function getMtowKg(): ?int { return $this->mtowKg; }
    /** Setzt das Höchstabfluggewicht (MTOW) in kg. */
    public function setMtowKg(?int $v): static { $this->mtowKg = $v; return $this; }
    /** Liefert die Lärmschutzklasse. */
    public function getNoiseClass(): ?string { return $this->noiseClass; }
    /** Setzt die Lärmschutzklasse (leer = keine). */
    public function setNoiseClass(?string $v): static { $this->noiseClass = $v === '' ? null : $v; return $this; }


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
     * Set id
     *
     * @param integer $id 
     */
    public function SetId($id)
    {
        $this->id = $id;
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
     * Set aircraft
     *
     * @param string $aircraft
     */
    public function setAircraft($aircraft)
    {
        $this->aircraft = $aircraft;
    }

    /**
     * Get aircraft
     *
     * @return string 
     */
    public function getAircraft()
    {
        return $this->aircraft;
    }

    /**
     * Set kennung
     *
     * @param string $kennung
     */
    public function setKennung($kennung)
    {
        $this->kennung = $kennung;
    }

    /**
     * Get kennung
     *
     * @return string 
     */
    public function getKennung()
    {
        return $this->kennung;
    }

    /**
     * Set adminids
     *
     * @param string $adminids
     */
    public function setAdminids($adminids)
    {
        $this->adminids = $adminids;
    }

    /**
     * Get adminids
     *
     * @return string 
     */
    public function getAdminids()
    {
        return $this->adminids;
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
     * Set aircrafttype
     *
     * @param string $aircrafttype
     */
    public function setAircrafttype($aircrafttype)
    {
        $this->aircrafttype = $aircrafttype;
    }
    
    /**
     * Get aircrafttype
     *
     * @return string 
     */
    public function getAircrafttype()
    {
        return $this->aircrafttype;
    }
    
    /**
     * Set advancebooking
     *
     * @param integer $advancebooking
     */
    public function setAdvancebooking($advancebooking)
    {
        $this->advancebooking = $advancebooking;
    }

    /**
     * Get advancebooking
     *
     * @return integer 
     */
    public function getAdvancebooking()
    {
        return $this->advancebooking;
    }        
    
}