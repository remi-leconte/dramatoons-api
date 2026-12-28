<?php

namespace App\Tests;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Suivi des erreurs des tests : garde les événements au lieu de les envoyer. L'état est statique, car le noyau recrée ce
 * service à chaque requête ; ApiTestCase le remet à zéro.
 */
final class SuiviErreursSimule implements TransportInterface
{
    /** @var list<Event> */
    private static array $evenements = [];

    public static function reinitialiser(): void
    {
        self::$evenements = [];
    }

    /**
     * @return list<Event>
     */
    public static function evenements(): array
    {
        return self::$evenements;
    }

    public function send(Event $event): Result
    {
        self::$evenements[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
