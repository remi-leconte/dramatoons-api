<?php

namespace App\Tests;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\RawMessage;

/**
 * Serveur de mails des tests, qui simule une panne (panne()) devant le transport du Mailer. L'état est statique, car
 * le noyau recrée ce service à chaque requête ; ApiTestCase le remet à zéro.
 */
final class ServeurMailsSimule implements TransportInterface
{
    private static int $echecs = 0;

    public function __construct(private readonly Transports $transport)
    {
    }

    public static function reinitialiser(): void
    {
        self::$echecs = 0;
    }

    /**
     * Les $echecs prochains envois échouent ; sans nombre, tous.
     */
    public static function panne(int $echecs = \PHP_INT_MAX): void
    {
        self::$echecs = $echecs;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (self::$echecs > 0) {
            --self::$echecs;

            throw new TransportException('Serveur de mails injoignable');
        }

        return $this->transport->send($message, $envelope);
    }

    /**
     * Appelée à l'arrêt du noyau, comme sur les transports décorés (étiquette kernel.reset).
     */
    public function close(): void
    {
        $this->transport->close();
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
