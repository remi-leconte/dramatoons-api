<?php

namespace App\State;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Le site reçoit aussi un 429 pour trop d'essais du mot de passe actuel : ce `type` (RFC 9457) lui dit lequel afficher.
 */
final class TropDeModificationsException extends TooManyRequestsHttpException implements ProblemExceptionInterface
{
    public const TYPE = 'trop-de-modifications';

    public function __construct(RateLimit $limite)
    {
        parent::__construct(max(1, $limite->getRetryAfter()->getTimestamp() - time()), 'Trop de modifications de votre compte. Réessayez plus tard.');
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getTitle(): string
    {
        return 'Modification du compte refusée';
    }

    public function getStatus(): int
    {
        return $this->getStatusCode();
    }

    public function getDetail(): string
    {
        return $this->getMessage();
    }

    public function getInstance(): ?string
    {
        return null;
    }
}
