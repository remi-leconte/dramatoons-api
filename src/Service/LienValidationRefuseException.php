<?php

namespace App\Service;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Lien de validation refusé par une limite : le renvoi répond 429 avec ce `type` (RFC 9457), qui dit au site laquelle.
 */
final class LienValidationRefuseException extends TooManyRequestsHttpException implements ProblemExceptionInterface
{
    public const TYPE_ADRESSE = 'lien-deja-envoye';
    public const TYPE_SITE = 'trop-de-liens';

    private function __construct(private readonly string $type, string $message, RateLimit $limite)
    {
        parent::__construct(max(1, $limite->getRetryAfter()->getTimestamp() - time()), $message);
    }

    public static function parAdresse(RateLimit $limite): self
    {
        return new self(self::TYPE_ADRESSE, 'Un lien a déjà été envoyé récemment à cette adresse.', $limite);
    }

    public static function surLeSite(RateLimit $limite): self
    {
        return new self(self::TYPE_SITE, 'Trop de demandes de liens en ce moment.', $limite);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTitle(): string
    {
        return 'Lien de validation refusé';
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
