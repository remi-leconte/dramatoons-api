<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\WebtoonUser;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * @implements ProcessorInterface<WebtoonUser, WebtoonUser>
 */
final class WebtoonUserCreateProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        try {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        } catch (UniqueConstraintViolationException $exception) {
            // Deux créations simultanées passent toutes deux UniqueEntity, et l'index refuse la seconde. Le message de la
            // base, qui cite la requête, ne doit pas partir dans la réponse
            throw new ConflictHttpException('Vous suivez déjà ce webtoon.', $exception);
        }
    }
}
