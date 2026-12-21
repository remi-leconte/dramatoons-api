<?php

namespace App\Tests;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Mailer des tests, qui simule une erreur de mise en file d'un mail (panne()) : la requête échoue à l'envoi, comme
 * si la base refusait le message. L'état est statique, car le noyau recrée ce service à chaque requête ; ApiTestCase
 * le remet à zéro.
 */
final class MiseEnFileSimulee implements MailerInterface
{
    private static bool $panne = false;

    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public static function reinitialiser(): void
    {
        self::$panne = false;
    }

    public static function panne(): void
    {
        self::$panne = true;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if (self::$panne) {
            throw new TransportException('File des mails injoignable');
        }

        $this->mailer->send($message, $envelope);
    }
}
