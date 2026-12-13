<?php

namespace App\Entities;


class Functions
{
  /**
   * Funktions-IDs (Rollen) eines Nutzers, aufsteigend sortiert – ueber die Verknuepfung am Konto
   * (FresAccounts::function). Die Tabelle FRes_user2Functions ist nur noch dort beschrieben.
   * Konto und Verknuepfung kommen aus Identity Map / Second-Level-Cache (vorher eine DQL-Abfrage
   * je Aufruf, z. B. je Fluglehrer im Vergleich).
   */
  private static function GetFunctionIdsForUser ($em, $userid): array
  {
    $account = $userid ? $em->find('App\Entity\FresAccounts', (int) $userid) : null;
    if ($account === null) {
      return array();
    }
    $ids = array();
    foreach ($account->getFunction() as $f) {
      $ids[] = (int) $f->getId();
    }
    sort($ids);
    return $ids;
  }

  /** @var array<int, array<int, \App\Entity\FresFunction>> Funktionen je EntityManager (6 Zeilen, einmal pro Request) */
  private static array $functionsByEm = array();

  /** Alle Funktionen, Schluessel = ID. */
  private static function AllFunctions ($em): array
  {
    $key = spl_object_id($em);
    if (!isset(self::$functionsByEm[$key])) {
      $map = array();
      foreach ($em->createQuery("SELECT f FROM App\Entity\FresFunction f ORDER BY f.id ASC")->setCacheable(true)->getResult() as $f) {
        $map[(int) $f->getId()] = $f;
      }
      self::$functionsByEm[$key] = $map;
    }
    return self::$functionsByEm[$key];
  }

  public static function GetMaxRoleForUserId ($em, $user)
  {
    // höchste Berechtigung für den übergeben User ermitteln
    // Zunächst alle Elemente ermitteln die zu dem Nutzer gehören
    if(!$user) return '';
    $functions = self::GetFunctionIdsForUser($em, $user->getId());
    $priority = 0;
    if ($functions) 
    {
      // Jetzt die höchste Priorität aus den Elementen ermitteln
      foreach ($functions as $functionId) 
      {
        $int = Functions::GetPriority($em, $functionId);
        if ($int > $priority) $priority = $int;
      }
    }
    // Zum Abschuß die Rolle für die die höchste Priorität ermittelt wurde zurückgeben
    if ($priority != 0) return Functions::GetRoleforPriority ($em, $priority);
      else return '';
  }
  
  public static function GetAllRolesForUserId ($em, $userid)
  {
    // alle Berechtigungen für den übergeben User ermitteln
    // Zunächst alle Elemente ermitteln die zu dem Nutzer gehören
    $roles = array();
    $functions = self::GetFunctionIdsForUser($em, $userid);
    if ($functions) 
    {
      foreach ($functions as $functionId) 
      {
        $priority = Functions::GetPriority($em, $functionId);
        $roles[] = Functions::GetRoleforPriority ($em, $priority);
      }
    }
    return $roles;
  }
      
  public static function GetFunctionsForUser ($em, $id)
  {
    $functionlist = array();
    $functions = self::GetFunctionIdsForUser($em, $id);
    if ($functions) 
    {
      foreach ($functions as $functionId) 
      {
        $functionlist[$functionId] = Functions::GetFunctionName ($em, $functionId);
      }
    }
    return $functionlist;
  }

  public static function GetFunctionName ($em, $id)
  {
    $function = self::AllFunctions($em)[(int) $id] ?? null;
    return $function ? $function->getFunction() : '';
  }
  
  public static function GetRoleForPriority ($em, $priority)
  {
    foreach (self::AllFunctions($em) as $function) {
      if ((string) $function->getPriority() === (string) $priority) {
        return $function->getRole();
      }
    }
    return '';
  }
  
  public static function GetPriority ($em, $id)
  {
    // Die Function ermittelt die Priorität (Zahlenwert) einer Function basierend auf der Funktionsnummer
    $function = self::AllFunctions($em)[(int) $id] ?? null;
    return $function ? $function->getPriority() : '';
  }
  
}