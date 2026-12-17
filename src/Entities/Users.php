<?php

namespace App\Entities;

use Symfony\Component\Security\Core\Exception\AuthenticationException;
//use Symfony\Component\Security\Core\Encoder\UserPasswordEncoderInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use App\Entities\Clients;
use App\Logging;
use App\Entity\FresApiToken;

class Users
{
  /** Mindestlaenge fuer neu gesetzte Passwoerter (bestehende bleiben gueltig). */
  public const PASSWORD_MIN_LENGTH = 8;

  const const_NoMailCheck = "0";
  const const_Buchungsmail = "1";
  const const_Lizenzmail = "2";

  // Altes Loeschmodell (bis 12/2026) benannte den Login beim Loeschen um:
  // geloescht_TT.MM.JJJJ_HH:MM_<Originallogin>. Gruppe 1 = Originallogin.
  const OLD_DELETED_LOGIN_REGEX = '/^geloescht_\d{2}\.\d{2}\.\d{4}_\d{2}:\d{2}_(.+)$/';

  /** Wurde der Login nach altem Modell umbenannt? (Lizenzen/Buchungen wurden damals mit ueberschrieben) */
  public static function HasOldDeletedLogin ($user): bool
  {
    return preg_match(self::OLD_DELETED_LOGIN_REGEX, (string) $user->getUsername()) === 1;
  }

  /** Urspruenglicher Login – bei alten Loeschungen aus dem Muster zurueckgeholt. */
  public static function GetOriginalUsername ($user): string
  {
    $username = (string) $user->getUsername();
    return preg_match(self::OLD_DELETED_LOGIN_REGEX, $username, $m) === 1 ? $m[1] : $username;
  }

  /** Geloeschte Nutzer eines Mandanten, zuletzt geloeschte zuerst (unbekanntes Datum am Ende). */
  public static function GetAllDeletedUsers ($em, $clientid)
  {
    $querystring = "SELECT b FROM App\Entity\FresAccounts b WHERE b.clientid = :clientID and b.isDeleted = true "
                 . "ORDER BY b.deletedAt DESC, b.lastname ASC";
    return $em->createQuery($querystring)->setParameters(array('clientID' => $clientid))->getResult();
  }

  /**
   * Geloeschten Nutzer wiederherstellen. $username = gewuenschter Login (vorher auf Konflikte pruefen).
   * Buchungen und Lizenzen werden nicht angefasst (alte Loeschungen: dort bleibt die Historie).
   */
  public static function RestoreUser ($em, $clientid, $id, string $username)
  {
    $user = $em->getRepository('App\Entity\FresAccounts')->findOneBy(array('clientid' => $clientid, 'id' => $id));
    if ($user && $user->isDeleted())
    {
      $user->restoreDeleted();
      $user->setStatus('0');
      $user->setUsername($username);
      $em->persist($user);
      $em->flush();
    }
    return $user;
  }

  protected static function RecieveBookingMails($user)
  {
    // Wenn der Nutzer angegebene hat, dass er 
    // nur Mails für eigene Buchungen bekommen möchte (getGetbookingmails == 1) oder,dass
    // er alle Mails bekommen möchte (getGetbookingmails == 2) 
    if ($user->getGetbookingmails() == 1 || $user->getGetbookingmails() == 2) return TRUE;
      else return FALSE;
  }
  
  protected static function ReceiveLicenceMails($user)
  {
    // Wenn der Nutzer angegebene hat, dass er 
    // nur Mails für eigene Buchungen bekommen möchte (getGetbookingmails == 1) oder,dass
    // er alle Mails bekommen möchte (getGetbookingmails == 2) 
    if ($user->getGetlicencemails() == 1 || $user->getGetlicencemails() == 2) return TRUE;
      else return FALSE;
  }
  
  protected static function RecieveAllBookingMails($user)
  {
    if ($user->getGetbookingmails() == 2) return TRUE;
      else return FALSE;
  }
  
  protected static function ReceiveAllLicenceMails($user)
  {
    if ($user->getGetlicencemails() == 2) return TRUE;
      else return FALSE;
  }
  
  public static function UserWantsToReceiveMailsForMailtype($user, $mailtype)
  {
    if ($mailtype == self::const_Buchungsmail && self::RecieveBookingMails($user)) return TRUE;
    if ($mailtype == self::const_Lizenzmail && self::ReceiveLicenceMails($user)) return TRUE;
    if ($mailtype == self::const_NoMailCheck) return TRUE;
    return FALSE;
  }
  
  public static function UserWantsToReceiveAllMailsForMailtype($user, $mailtype)
  {
    if ($mailtype == self::const_Buchungsmail && self::RecieveAllBookingMails($user)) return TRUE;
    if ($mailtype == self::const_Lizenzmail && self::ReceiveAllLicenceMails($user)) return TRUE;
    if ($mailtype == self::const_NoMailCheck) return TRUE;
    return FALSE;
  }
  
  public static function CreateNewPassword ($user, UserPasswordHasherInterface $passwordEncoder, $pass)
  {
    if (isset($pass))
    {  
      // Das Passwort wurde  geändert daher Passwort codieren
      $encoded = $passwordEncoder->hashPassword($user, trim($pass));
      return $encoded;
    }  
    return NULL;  
  }
  
  public static function DeleteUser ($em, $clientid, $id, ?int $byUserId = null)
  {
    $user = $em->getRepository('App\Entity\FresAccounts')->findOneBy(array('clientid' => $clientid, 'id' => $id));
    if ($user)
    {
      // Loeschmodell (docs/loeschmodell-plan.md): NICHTS mehr ueberschreiben.
      // Buchungen, Lizenzen und Login bleiben unveraendert -> Nutzer ist wiederherstellbar.
      // Der Login bleibt reserviert (Unique-Index clientid+username).
      // Anmeldung/Sitzung sperrt der FresUserProvider ueber is_deleted.
      $user->markDeleted($byUserId);
      $user->setStatus('geloescht');   // uebergangsweise mitpflegen (Rueckfall auf alten Code)

      $em->persist($user);
      $em->flush();

      // FK-loses Schema: Tokens des Nutzers aktiv entfernen (ersetzt ON DELETE CASCADE).
      // Bewusst best-effort/nicht-transaktional nach dem Flush: der Bearer-Authenticator
      // weist geloeschte Nutzer ohnehin bei jedem Request ab, daher ist die Bereinigung
      // Hygiene, kein Sicherheits-Gate. Nicht in die Soft-Delete-Transaktion ziehen.
      $em->getRepository(FresApiToken::class)->deleteAllForUser((int) $id);
    }
  }
  
  public static function GetUserName ($em, $clientid, $id)
  {
    if (!empty($id))
    {  
      $user = Lookup::ById($em, 'App\Entity\FresAccounts', $clientid, $id);
      if ($user) return trim($user->getfirstname() . ' ' . $user->getlastname());
        else return "Nutzer nicht gefunden";
    }
    else return '';
  }
  
  public static function GetUserMailaddress ($em, $clientid, $userid, $mailcheck = Users::const_NoMailCheck)
  {
    if (!empty($userid))
    {  
      $user = Users::GetUserObject($em, $clientid, $userid);
      if ($user)
      {
        // Unbestätigte Hauptadresse (neues Konto, Link noch nicht angeklickt): noch keine Mails
        if (Users::UserWantsToReceiveMailsForMailtype($user, $mailcheck) && !\App\Mail\MailAddresses::isMainUnverified($em, (int) $user->getId()))
          return $user->getEmail();
      }  
      return '';
    }
    else return '';
  }
  
  public static function GetUserReplyToMailaddress ($user, &$user_mail, &$user_name, $checktype = Users::const_NoMailCheck)
  {
    // Absender der Mail festlegen
    // Vorbelegung der leeren Variablen
    $user_mail = '';
    $user_name = '';
    if ($user)
    {
    if ($checktype == Users::const_NoMailCheck || Users::UserWantsToReceiveMailsForMailtype($user, $checktype))
      {
        if (Users::IsMailAdressValid($user->getEmail()))
        {
          $user_mail = $user->getEmail();
          $user_name = $user->getFirstname() . ' ' . $user->getLastname();
          return;
        }
        else 
        {
          $user_mail = 'info@flugschule-worms.de';
          $user_name = $user->getFirstname() . ' ' . $user->getLastname() . ' (hat keine gültige Mailadresse hinterlegt)';
          return;
        }
      }
      // der Nutzer möchte keine Mails
      else return;
    } 
  }
  
  public static function GetAllAdminMailaddresses ($em, $clientid, $mailtype)
  {
    $userlist = array();
    
    $querystring = "
      SELECT a, f FROM App\Entity\FresAccounts a 
      INNER JOIN a.function f
      WHERE 
       (f.id = 3 OR f.id = 6 OR f.id = 7) AND
       a.clientid = :clientID AND 
       " . SoftDelete::notDeleted('a');    
     
    $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
    $query->setCacheable(true);
    $users = $query->getResult();
    
    foreach ($users as $user) 
    {
      if (Users::UserWantsToReceiveAllMailsForMailtype($user, $mailtype))
      {
        // Mail wird nur hinzugefügt wenn User explizit alle Mails angefodert hat
        if (trim($user->getEmail()) != '') $userlist[$user->getId()] = $user->getEmail();
      }
    }
    return $userlist;
  }
  
  public static function GetAllUsersForMailListbox ($em, $clientid, $mailtype)
  {
    $userlist = array();
    $querystring = "SELECT b FROM App\Entity\FresAccounts b WHERE b.clientid = :clientID and " . SoftDelete::notDeleted('b') . " AND " . AccountAccess::withLogin('b') . " ORDER BY b.lastname ASC";
    $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
    $query->setCacheable(true);
    $users = $query->getResult();
    foreach ($users as $user) 
    {
      if (Users::UserWantsToReceiveMailsForMailtype($user, $mailtype))
      {
        if (trim($user->getEmail()) == '') $mail = ' (ohne Mailadresse)'; else $mail = ''; 
      }
      else $mail = ' (ohne Mailadresse)'; 
      $userlist[$user->getlastname() . ', ' . $user->getfirstname() . $mail] =  $user->getId();
    }
    return $userlist;
  }
  
  public static function IsMailAdressValid ($mail)
  {
    if ($mail && $mail != '')
    {
      // ebenfalls prüfen, ob die Domain existiert
      $host = explode('@', trim($mail));  
      if (!filter_var(trim($mail), FILTER_VALIDATE_EMAIL) || !isset($host[1]) || !checkdnsrr($host[1])) 
      {
        return FALSE;
      }
      else return TRUE;
    }
    else return FALSE;
  }
  
  public static function IsMailListValid ($mails)
  {
    if ($mails)
    {  
      $arr_emailinfoi = explode ("," , $mails );
      if (count($arr_emailinfoi) > 0)
      {
        for ( $y = 0 ; $y < count($arr_emailinfoi) ; $y++ )
        {
          if (!Users::IsMailAdressValid($arr_emailinfoi[$y])) return FALSE;
        }  
      }
    }
    return TRUE;
  }
  
  public static function GetAllMailsadressesByUserlist ($em, $userlist, $clientid)
  {
    // Diese Funktion formatiert die Nutzerauswahl in eine EmailAdressliste um, die dann gespeichert wird
    $mailadresses = '';
    if ($userlist)
    {
      $querystring = "SELECT b FROM App\Entity\FresAccounts b WHERE b.clientid = :clientID and " . SoftDelete::notDeleted('b');
      $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
      $query->setCacheable(true);
      $users = $query->getResult();

      foreach ($users as $user) 
      {
        if (in_array($user->getId(), $userlist)) 
        {        
          if (trim($user->getEmail() != '')) $mailadresses .= trim($user->getEmail()) . ',';
        }  
      }
    }
    //echo 'Mailadresses: ' . $mailadresses . '<br>';
    return $mailadresses;
  }

  /**
   * Reverse zu GetAllMailsadressesByUserlist: aus einer gespeicherten Adressliste
   * (kommagetrennt) die zugehoerigen Nutzer-IDs des Mandanten ermitteln – zum
   * Vorbefuellen der Mitglieder-Auswahl beim Bearbeiten einer Buchung.
   */
  public static function GetUserlistByMailadresses ($em, $mailadresses, $clientid)
  {
    $ids = array();
    $addr = array_filter(array_map('trim', explode(',', (string) $mailadresses)));
    if ($addr)
    {
      $addrLower = array_map('strtolower', $addr);
      $users = $em->createQuery(
        "SELECT b FROM App\Entity\FresAccounts b WHERE b.clientid = :cid AND " . SoftDelete::notDeleted('b') . " AND " . AccountAccess::withLogin('b')
      )->setParameter('cid', $clientid)->getResult();
      foreach ($users as $user)
      {
        $mail = strtolower(trim((string) $user->getEmail()));
        if ($mail !== '' && in_array($mail, $addrLower, true)) $ids[] = (int) $user->getId();
      }
    }
    return $ids;
  }

  public static function GetAllUsersForListbox ($em, $clientid)
  {
    $userlist = array();
    $querystring = "SELECT b FROM App\Entity\FresAccounts b WHERE b.clientid = :clientID and " . SoftDelete::notDeleted('b') . " AND " . AccountAccess::withLogin('b') . " ORDER BY b.lastname ASC";
    $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
    $query->setCacheable(true);
    $users = $query->getResult();
      foreach ($users as $user) 
      {
        $userlist[$user->getlastname() . ', ' . $user->getfirstname()] = $user->getId();
      }
      return $userlist;
  }
  
  public static function GetAllUsers ($em, $clientid)
  {
    
    $userlist = array();
    // Funktionen per Fetch-Join in derselben Abfrage laden (vorher je Nutzer eigene Abfragen)
    $querystring = "SELECT b, f FROM App\Entity\FresAccounts b LEFT JOIN b.function f WHERE b.clientid = :clientID and " . SoftDelete::notDeleted('b') . " AND " . AccountAccess::withLogin('b') . " ORDER BY b.lastname ASC";
    $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
    $users = $query->getResult();
    foreach ($users as $user)
    {
      $functions = array();
      foreach ($user->getFunction() as $f) {
        $functions[(int) $f->getId()] = $f->getFunction();
      }
      ksort($functions);
      $userlist[] = array(
                          'id' => $user->getId(),
                          'firstname' => $user->getFirstname(), 
                          'lastname' => $user->getLastname(),
                          'username' => $user->getUsername(),
                          'email' => $user->getEmail(),
                          'function' => $functions,
                          'roles' => $user->getRoles(),
                          'islocked' => $user->getIslocked(),
                          'phoneNumberHome' => $user->getPhoneNumberHome(),
                          'phoneNumberOffice' => $user->getPhoneNumberOffice(),
                          'phoneNumberMobile' => $user->getPhoneNumberMobile(),
                          'clientid' => $user->getClientid(),
                          'status' => $user->getStatus(),
                         );
    }
    return $userlist;
 
  }
  
  public static function GetAllFlightinstructorsAsObject ($em, $clientid)
  {
    $resultlist = array();
    
    $querystring = "
      SELECT a, f FROM App\Entity\FresAccounts a 
      INNER JOIN a.function f
      WHERE f.id = 1 AND
       a.clientid = :clientID AND 
       " . SoftDelete::notDeleted('a') . "
       ORDER BY a.lastname ASC";    
     
    $query = $em->createQuery($querystring)->setParameters(array('clientID' =>  $clientid));
    $query->setCacheable(true);
    $resultlist = $query->getResult();
    return $resultlist;
  }
  
  public static function GetAllFlightinstructorsForListbox ($em, $clientid)
  {
    
    $userlist = array();
    $users = Users::GetAllFlightinstructorsAsObject($em, $clientid);
    foreach ($users as $user) {
      $userlist[$user->getfirstname() . ' ' . $user->getlastname()] = $user->getId();
    }
    return $userlist;
  }

  /**
   * Liefert die ID des Platzhalter-Fluglehrers (z. B. "Fluglehrer offen" /
   * frueher "Fluglehrer zuweisen") fuer den Mandanten (oder 0). Merkmal:
   * aktiver Fluglehrer (function 1), fuer JEDEN immer verfuegbar
   * (fiallwaysavailable = 1) und Nachname beginnt mit "Fluglehrer" – das
   * ueberlebt eine Umbenennung des Suffixes. Eine Buchung mit diesem
   * Fluglehrer = "Fluglehrer noch offen".
   */
  public static function GetAssignInstructorId ($em, $clientid)
  {
    $r = $em->createQuery(
      "SELECT a.id FROM App\Entity\FresAccounts a INNER JOIN a.function f "
      . "WHERE f.id = 1 AND a.clientid = :cid AND " . SoftDelete::notDeleted('a') . " "
      . "AND a.fiallwaysavailable = 1 AND a.lastname LIKE 'Fluglehrer%'"
    )->setParameter('cid', $clientid)->getResult();
    return $r ? (int) $r[0]['id'] : 0;
  }

  // Hier muss nochmals die Mandantenfähigkeit geklärt werden
  public static function GetUserObject ($em, $clientid, $id)
  {
    return Lookup::ById($em, 'App\Entity\FresAccounts', $clientid, $id);
  }
  
  // Hier muss nochmals die Mandantenfähigkeit geklärt werden
  public static function GetUserObject2 ($em, $id)
  {
    return $em->getRepository('App\Entity\FresAccounts')->findOneBy(array('id' => $id));
  }
  
  public static function GetUserObjectByName ($em, $username, $clientid)
  {
    $user = $em->getRepository('App\Entity\FresAccounts')->findOneBy(array('username' => $username, 'clientid' => $clientid));
    return $user;    
  }
  
  public static function isAdmin($em, $user)
  {
    $roles = Functions::GetMaxRoleForUserId($em, $user);
    if (in_array($roles, array('ROLE_ADMIN', 'ROLE_SYSTEM_ADMIN', 'ROLE_GLOBAL_ADMIN'))) return TRUE;
      else return FALSE;
  } 
  
  public static function isFlightinstructor($em, $userid)
  {
    // Die Rolle Fluglehrer muss explizit gesetzt sein und wird nicht über die Rollen-Hierarchy vergeben
    $roles = Functions::GetAllRolesForUserId($em, $userid);
    if (in_array('ROLE_FI', $roles)) return TRUE;
      else return FALSE;
  } 
  
  public static function AllowDoubleBookingsforFlightinstructor($em, $userid)
  {
    if (Users::isFlightinstructor($em, $userid))
    {
      $user = Users::GetUserObject2($em, $userid);
      if($user->getFiparallelbookings() == TRUE) return TRUE;
    }
    return FALSE;
  } 
  
  public static function GetFlightinstructorAvailabilities($em, $userid)
  {
    return array('Niemanden' => 0, 'Jeden' => 1, 'mich selbst' => 2, 'Administratoren' => 3);
  }
  
  public static function IsFlightinstructorAlwaysAvailable($em, $userid, $user_auth = NULL)
  {
    if (Users::isFlightinstructor($em, $userid))
    {
      $user = Users::GetUserObject2($em, $userid);
      if($user->getFiallwaysavailable() == 1) return TRUE;
      if ($user_auth != NULL)
      {
        if($user->getFiallwaysavailable() == 2 && $userid == $user_auth->getId()) return TRUE;
        if($user->getFiallwaysavailable() == 3 && Users::isAdmin($em, $user_auth)) return TRUE;
      }
    }
    return FALSE;
  } 
  
  public static function IsFlightinstructorBookableOnRequest($em, $userid)
  {
    if (Users::isFlightinstructor($em, $userid))
    {
      $user = Users::GetUserObject2($em, $userid);
      if($user->getFibookableifonrequest() == 1) return true;
        else return false;
    }  
    return FALSE;
  } 
  
  public static function isLocked ($user)
  {
    if($user->getIslocked() == 1) return TRUE;
      else return FALSE;
  }

  /**
   * True, wenn ein Nutzer beim Speichern von "entsperrt" auf "gesperrt"
   * wechselt. Verhindert wiederholtes Aufraeumen bei jedem Save eines
   * bereits gesperrten Nutzers.
   */
  public static function isNewlyLocked(bool $wasLocked, bool $isNowLocked): bool
  {
    return !$wasLocked && $isNowLocked;
  }

  public static function isDeleted ($user)
  {
    // Loeschmodell: is_deleted ist die Wahrheit (nicht mehr der Status-Text)
    return $user->isDeleted();
  }
  
  
}