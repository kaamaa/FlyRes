<?php

namespace App\Entities;


class Functions
{
  /**
   * Funktions-IDs (Rollen) eines Nutzers, aufsteigend sortiert – ueber die Verknuepfung am Konto
   * (FresAccounts::function). Die Tabelle FRes_user2Functions ist nur noch dort beschrieben.
   */
  private static function GetFunctionIdsForUser ($em, $userid): array
  {
    return array_map('intval', array_column($em->createQuery(
      "SELECT f.id FROM App\Entity\FresAccounts a JOIN a.function f WHERE a.id = :id ORDER BY f.id ASC"
    )->setParameter('id', (int) $userid)->getScalarResult(), 'id'));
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
    $function = $em->getRepository('App\Entity\FresFunction')->findOneByid($id);
    if ($function) 
    {
      return $function->getFunction();
    }
    return '';
  }
  
  public static function GetRoleForPriority ($em, $priority)
  {
    $function = $em->getRepository('App\Entity\FresFunction')->findOneBypriority($priority);
    if ($function) 
    {
      return $function->getRole();
    }
    return '';
  }
  
  public static function GetPriority ($em, $id)
  {
    // Die Function ermittelt die Priorität (Zahlenwert) einer Function basierend auf der Funktionsnummer
    $function = $em->getRepository('App\Entity\FresFunction')->findOneByid($id);
    if ($function) 
    {
      return $function->getPriority();
    }
    return '';
  }
  
}