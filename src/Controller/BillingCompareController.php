<?php

namespace App\Controller;

use App\Billing\LegacyComparison;
use App\Security\Voter\BillingVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Vergleich Altsystem: Probelauf vor der Umstellung. Zeigt, wie FlyRes die vom Altsystem abgerechneten
 * Flüge eines Zeitraums mit den heutigen Preisen berechnen würde – Summen, Ursachen, Kunden und Flüge mit Abweichung.
 */
final class BillingCompareController extends AbstractController
{
    /** Bekommt den Vergleich. */
    public function __construct(private readonly LegacyComparison $comparison)
    {
    }

    /** Zeigt den Vergleich (Vorgabe: die beiden letzten vollen Monate); ?ursache= bzw. ?kunde= filtert die Flugliste. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $from = self::date((string) $request->query->get('von', ''), new \DateTimeImmutable('first day of -2 month'));
        $to   = self::date((string) $request->query->get('bis', ''), new \DateTimeImmutable('last day of previous month'));
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $cause  = (string) $request->query->get('ursache', '');
        $result = $this->comparison->compare((int) $this->getUser()->getClientid(), $from, $to);
        $customer = (int) $request->query->get('kunde', 0);
        $flights  = array_values(array_filter($result['flights'], static fn ($f) =>
            ($cause === '' || in_array($cause, array_column($f['causes'], 'why'), true)) && ($customer === 0 || $f['account'] === $customer)));
        $customerName = null;
        foreach ($result['customers'] as $x) {
            if ($x['account'] === $customer) {
                $customerName = $x['name'];
            }
        }

        $response = $this->render('modern/billing/compare.html.twig', ['r' => $result, 'from' => $from, 'to' => $to, 'cause' => $cause,
            'customer' => $customerName !== null ? $customer : 0, 'customerName' => $customerName, 'flights' => $flights]);
        $response->setExpires(new \DateTime());

        return $response;
    }

    /** Liest ein Datum JJJJ-MM-TT, sonst die Vorgabe. */
    private static function date(string $v, \DateTimeImmutable $default): \DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $d ?: $default->setTime(0, 0);
    }
}
