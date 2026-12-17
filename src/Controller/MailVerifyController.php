<?php

namespace App\Controller;

use App\Mail\MailAddresses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bestätigung einer Mailadresse über den Link aus der Mail (ohne Anmeldung). Der Link zeigt erst eine Seite mit Knopf;
 * bestätigt wird per POST, damit Link-Vorschauen von Mailprogrammen nichts auslösen.
 */
final class MailVerifyController extends AbstractController
{
    /** Bekommt die Mailadressen-Logik. */
    public function __construct(private readonly MailAddresses $mails)
    {
    }

    /** Zeigt die Bestätigungsseite (GET) bzw. bestätigt die Adresse (POST). */
    public function confirm(Request $request, string $token): Response
    {
        $result = $request->isMethod('POST') ? $this->mails->confirm($token) : null;
        $response = $this->render('login/mail_verify.html.twig', ['token' => $token, 'result' => $result]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
