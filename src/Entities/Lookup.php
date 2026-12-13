<?php

namespace App\Entities;

/**
 * Laden per Primaerschluessel statt per DQL/findOneBy: Doctrine liefert ein im Request
 * schon geladenes Objekt ohne neue Abfrage (Identity Map) und nutzt auf Produktion den
 * Second-Level-Cache. Vorher wurde z. B. in Buchungslisten dasselbe Flugzeug pro Buchung
 * erneut abgefragt (bei entfernter Datenbank ~3 ms je Abfrage).
 * Die Mandantenpruefung bleibt erhalten.
 */
class Lookup
{
  /** Wie findOneBy(['clientid' => $clientid, 'id' => $id]). */
  public static function ById ($em, string $class, $clientid, $id)
  {
    if (!$id) {
      return null;
    }
    $entity = $em->find($class, (int) $id);
    if ($entity === null || (int) $entity->getClientid() !== (int) $clientid) {
      return null;
    }
    return $entity;
  }

  /**
   * Laedt alle angegebenen IDs in EINER Abfrage in die Identity Map; spaetere ById()/find()
   * im selben Request kosten dann keine Abfrage mehr (z. B. Nutzer einer Buchungsliste).
   */
  public static function Preload ($em, string $class, array $ids): void
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
      return;
    }
    $em->createQuery("SELECT e FROM $class e WHERE e.id IN (:ids)")->setParameter('ids', $ids)->getResult();
  }
}
