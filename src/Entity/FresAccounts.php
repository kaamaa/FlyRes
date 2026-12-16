<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Entity;
use App\Entity\FresFunction;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\Security\Core\User\UserInterface;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\Cache;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * App\Entity\FresAccounts
*/
#[ORM\Table(name: 'FRes_accounts')]
#[ORM\UniqueConstraint(name: 'clientid_username', columns: ['clientid', 'username'])]
#[ORM\Index(name: 'status', columns: ['status'])]
#[ORM\Index(name: 'clientid', columns: ['clientid'])]
#[ORM\Index(name: 'firstname', columns: ['firstname'])]
#[ORM\Index(name: 'lastname', columns: ['lastname'])]
#[ORM\Index(name: 'username', columns: ['username'])]
#[ORM\Index(name: 'islocked', columns: ['islocked'])]
#[ORM\Index(name: 'email', columns: ['email'])]
#[ORM\Index(name: 'idx_clientid_is_deleted', columns: ['clientid', 'is_deleted'])]
#[ORM\Cache(usage: 'NONSTRICT_READ_WRITE')]
#[ORM\Entity(repositoryClass: \App\Repository\UserRepository::class)]
class FresAccounts implements UserInterface, PasswordAuthenticatedUserInterface
{
    use SoftDeletableTrait;


  /**
   * @var string $clientid
   **/
  #[ORM\Column(name: 'clientid', type: 'integer', nullable: true, options: ['default' => 1])]
  private $clientid;

  /**
   * @var integer $id
   */
  #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
  #[ORM\Id]
  #[ORM\GeneratedValue(strategy: 'IDENTITY')]
  private $id; 
  
  /**
   * @var string $firstname
   *
   *
   */
  #[ORM\Column(name: 'firstname', type: 'string', length: 60, nullable: true)]
  private $firstname;

  /**
   * @var string $lastname
   */
  #[ORM\Column(name: 'lastname', type: 'string', length: 80, nullable: true)]
  private $lastname;

  /**
   * @var string $username
   */
  #[ORM\Column(name: 'username', type: 'string', length: 80, nullable: false, options: ['default' => ''])]
  private $username;

  /**
   * @var string $password
   */
  #[ORM\Column(name: 'password', type: 'string', length: 255, nullable: true)]
  private $password;

  /**
   * @var string $email
   */
  #[ORM\Column(name: 'email', type: 'string', length: 254, nullable: true)]
  private $email;
  
   #[ORM\JoinTable(name: 'FRes_user2Functions')]
  #[ORM\JoinColumn(name: 'userid', referencedColumnName: 'id')]
  #[ORM\InverseJoinColumn(name: 'functionid', referencedColumnName: 'id')]
  #[ORM\Cache(usage: 'NONSTRICT_READ_WRITE')]
  #[ORM\ManyToMany(targetEntity: FresFunction::class, cascade: ['all'], fetch: 'LAZY')]
  private $function;
   
   
  /**
   * @var boolean $islocked
   */
  #[ORM\Column(name: 'islocked', type: 'boolean', nullable: false, options: ['default' => 0])]
  private $islocked;

  /**
   * @var string $phoneNumberHome
   */
  #[ORM\Column(name: 'phone_number_home', type: 'string', length: 30, nullable: true)]
  private $phoneNumberHome;

  /**
   * @var string $phoneNumberOffice
   */
  #[ORM\Column(name: 'phone_number_office', type: 'string', length: 30, nullable: true)]
  private $phoneNumberOffice;

  /**
   * @var string $phoneNumberMobile
   */
  #[ORM\Column(name: 'phone_number_mobile', type: 'string', length: 30, nullable: true)]
  private $phoneNumberMobile;

  /**
   * @var string $status
   */
  #[ORM\Column(name: 'status', type: 'string', length: 30, nullable: true, options: ['default' => '0'])]
  private $status;

  /**
   * @var integer $getbookingmails
   */
  #[ORM\Column(name: 'getbookingmails', type: 'tinyint_int', nullable: true, options: ['default' => 1])]
  private $getbookingmails;

  /**
   * @var integer $getlicencemails
   */
  #[ORM\Column(name: 'getlicencemails', type: 'tinyint_int', nullable: true, options: ['default' => 1])]
  private $getlicencemails;

  /**
   * @var integer $geticsattachment
   *
   * Ob der Nutzer an seine Buchungs-Mails einen Kalender-Termin (.ics) angehaengt
   * bekommen moechte (0 = nein/Standard, 1 = ja). Jeder entscheidet fuer sich.
   */
  #[ORM\Column(name: 'geticsattachment', type: 'integer', nullable: false, options: ['default' => 0])]
  private $geticsattachment = 0;

  /**
   * @var boolean $fiparallelbookings
   */
  #[ORM\Column(name: 'FiParallelBookings', type: 'boolean', nullable: true, options: ['default' => 0])]
  private $fiparallelbookings;
  
  /**
   * @var integer $fiallwaysavailable
   */
  #[ORM\Column(name: 'FIAllwaysAvailable', type: 'tinyint_int', nullable: true, options: ['default' => 0])]
  private $fiallwaysavailable;
  
  /**
   * @var integer $fiallwaysavailable
   */
  #[ORM\Column(name: 'FIBookableIfOnRequest', type: 'boolean', nullable: true, options: ['default' => 1])]
  private $fibookableifonrequest;
  
  
   public function __construct() 
   {
     // Initialize collection
     $this->function = new ArrayCollection();
   }

    public function __serialize(): array
    {
        return [
            'clientid' => $this->clientid,
            'id'       => $this->id,
            'username' => $this->username,
            'password' => $this->password,
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->clientid = $data['clientid'] ?? null;
        $this->id       = $data['id'] ?? null;
        $this->username = $data['username'] ?? null;
        $this->password = $data['password'] ?? null;
    }

    public function eraseCredentials(): void
    {
      // Lösche temporäre oder sensible Daten 
      //$this->temporaryData = null; 
    }
   
  /**
   * Set clientid
   *
   * @param integer $clientid
   */
  public function setClientid($clientid) {
    $this->clientid = $clientid;
  }

  /**
   * Get clientid
   *
   * @return integer 
   */
  public function getClientid() {
    return $this->clientid;
  }

  /**
   * Set id
   *
   * @param integer $id 
   */
  public function SetId($id) {
    $this->id = $id;
  }

  /**
   * Get id
   *
   * @return integer 
   */
  public function getId() {
    return $this->id;
  }
  
  /**
   * Set Item
   *
   * @param integer $item
   */
  public function setItem($item) {
    $this->item = $item;
  }

  /**
   * Get item
   *
   * @return integer 
   */
  public function getItem() {
    return $this->item;
  }

  /**
   * Set firstname
   *
   * @param string $firstname
   */
  public function setFirstname($firstname) {
    $this->firstname = $firstname;
  }

  /**
   * Get firstname
   *
   * @return string 
   */
  public function getFirstname() {
    return $this->firstname;
  }

  /**
   * Set lastname
   *
   * @param string $lastname
   */
  public function setLastname($lastname) {
    $this->lastname = $lastname;
  }

  /**
   * Get lastname
   *
   * @return string 
   */
  public function getLastname() {
    return $this->lastname;
  }

  /**
   * Set username
   *
   * @param string $username
   */
  public function setUsername($username) {
    $this->username = $username;
  }

  /**
   * Get username
   *
   * @return string 
   */
  public function getUsername() {
    return $this->username;
  }
  
  /**
  * The public representation of the user (e.g. a username, an email address, etc.)
  *
  * @see UserInterface
  */
  public function getUserIdentifier(): string
  {
      // Mandantenfaehig: global eindeutige Identitaet "clientid:username".
      // Verhindert, dass Remember-Me/Provider einen gleichnamigen Nutzer eines
      // ANDEREN Mandanten laedt (sonst "Sprung" zwischen Clients).
      return $this->clientid . ':' . $this->username;
  }

  /**
   * Set password
   *
   * @param string $password
   */
  public function setPassword($password) {
    $this->password = $password;
  }

  /**
   * Get password
   *
   * @return string 
   */
  public function getPassword(): ?string {
    return $this->password;
  }

  /**
   * Set email
   *
   * @param string $email
   */
  public function setEmail($email) {
    $this->email = $email;
  }

  /**
   * Get email
   *
   * @return string 
   */
  public function getEmail() {
    return $this->email;
  }

  /**
   * Set function
   *
   * @param integer $function
   */
  public function setFunction($function) {
    $this->function = $function;
  }

  /**
   * Get function
   *
   * @return integer 
   */
  public function getFunction() {
    return $this->function;
  }

  /**
   * Set islocked
   *
   * @param boolean $islocked
   */
  public function setIslocked($islocked) {
    $this->islocked = $islocked;
  }

  /**
   * Get islocked
   *
   * @return boolean 
   */
  public function getIslocked() {
    return $this->islocked;
  }

  /**
   * Set phoneNumberHome
   *
   * @param string $phoneNumberHome
   */
  public function setPhoneNumberHome($phoneNumberHome) {
    $this->phoneNumberHome = $phoneNumberHome;
  }

  /**
   * Get phoneNumberHome
   *
   * @return string 
   */
  public function getPhoneNumberHome() {
    return $this->phoneNumberHome;
  }

  /**
   * Set phoneNumberOffice
   *
   * @param string $phoneNumberOffice
   */
  public function setPhoneNumberOffice($phoneNumberOffice) {
    $this->phoneNumberOffice = $phoneNumberOffice;
  }

  /**
   * Get phoneNumberOffice
   *
   * @return string 
   */
  public function getPhoneNumberOffice() {
    return $this->phoneNumberOffice;
  }

  /**
   * Set phoneNumberMobile
   *
   * @param string $phoneNumberMobile
   */
  public function setPhoneNumberMobile($phoneNumberMobile) {
    $this->phoneNumberMobile = $phoneNumberMobile;
  }

  /**
   * Get phoneNumberMobile
   *
   * @return string 
   */
  public function getPhoneNumberMobile() {
    return $this->phoneNumberMobile;
  }

  /**
   * Set status
   *
   * @param string $status
   */
  public function setStatus($status) {
    $this->status = $status;
  }

  /**
   * Get status
   *
   * @return string 
   */
  public function getStatus() {
    return $this->status;
  }
  
  /**
   * Set getbookingmails
   *
   * @param integer $getbookingmails
   */
  public function setGetbookingmails($getbookingmails) {
    $this->getbookingmails = $getbookingmails;
  }

  /**
   * Get getbookingmails
   *
   * @return integer 
   */
  public function getGetbookingmails() {
    return $this->getbookingmails;
  }
  
  /**
   * Set getlicencemails
   *
   * @param integer $getlicencemails
   */
  public function setGetlicencemails($getlicencemails) {
    $this->getlicencemails = $getlicencemails;
  }

  /**
   * Get getlicencemails
   *
   * @return integer 
   */
  public function getGetlicencemails() {
    return $this->getlicencemails;
  }

  /**
   * Set geticsattachment
   *
   * @param integer $geticsattachment
   */
  public function setGeticsattachment($geticsattachment) {
    $this->geticsattachment = $geticsattachment;
  }

  /**
   * Get geticsattachment
   *
   * @return integer
   */
  public function getGeticsattachment() {
    return $this->geticsattachment;
  }

  /**
   * Set fiparallelbookings
   *
   * @param boolean $fiparallelbookings
   */
  public function setFiparallelbookings($fiparallelbookings) {
    $this->fiparallelbookings = $fiparallelbookings;
  }

  /**
   * Get fiparallelbookings
   *
   * @return boolean 
   */
  public function getFiparallelbookings() {
    return $this->fiparallelbookings;
  }
  
  /**
   * Set fiallwaysavailable
   *
   * @param integer $fiallwaysavailable
   */
  public function setFiallwaysavailable($fiallwaysavailable) {
    $this->fiallwaysavailable = $fiallwaysavailable;
  }

  /**
   * Get fiallwaysavailable
   *
   * @return integer 
   */
  public function getFiallwaysavailable() {
    return $this->fiallwaysavailable;
  }
  
  /**
   * Set fibookableifonrequest
   *
   * @param boolean $fibookableifonrequest
   */
  public function setFibookableifonrequest($fibookableifonrequest) {
    $this->fibookableifonrequest = $fibookableifonrequest;
  }

  /**
   * Get fibookableifonrequest
   *
   * @return boolean 
   */
  public function getFibookableifonrequest() {
    return $this->fibookableifonrequest;
  }
  
  
  public function getSalt()
  {
    // später zu füllen
    //return $this->salt;
  }
  
  public function getRoles(): array
  {
    $roles = array();   // leeres Array (nicht null) – Nutzer ohne Funktion ergaben sonst array_unique(null)
    $objects = $this->function;
    if ($objects) {
      foreach ($objects as $role)
      {
        $roles [] = $role->getRole();
      }
    }
    return array_unique($roles);
  }
  
  public function setRoles(array $roles) :self
  {
    // muss noch erweitert werden
    // $this->roles = $roles;
    return $this;
  }
  
  public function __toString()
  {
      return (string) $this->getId();
  }
  
}
