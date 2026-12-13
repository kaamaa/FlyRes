<?php

namespace App\Entities;

class Licensetype
{
  const const_geloescht = 'geloescht';
  
  public static function SetLicensetypeToInactive ($em, int $id, ?int $byUserId = null)
  {
    $querystring = "SELECT b FROM App\Entity\FresLicencetype b WHERE b.id = :id";
    $query = $em->createQuery($querystring)->setParameter('id', $id);
    $licenseType = $query->getSingleResult();
    if ($licenseType)
    {
      $licenseType->markDeleted($byUserId);
      $licenseType->setStatus(Licensetype::const_geloescht);   // uebergangsweise mitpflegen
      $em->persist($licenseType);
      $em->flush();
    }
  }
}