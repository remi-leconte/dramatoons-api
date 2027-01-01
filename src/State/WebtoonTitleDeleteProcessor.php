<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\WebtoonTitle;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @implements ProcessorInterface<WebtoonTitle, void>
 */
final class WebtoonTitleDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
        private readonly EntityManagerInterface $em,
        private readonly TagAwareCacheInterface $cache
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $this->em->wrapInTransaction(function () use ($data, $operation, $uriVariables, $context): void {
            $webtoon = $data->getWebtoon();
            // Relu avec un verrou : une requête simultanée peut avoir fait de ce titre le titre principal
            $this->em->refresh($webtoon, LockMode::PESSIMISTIC_WRITE);

            if ($webtoon->getTitle() === $data) {
                throw new AccessDeniedHttpException('Le titre principal ne peut pas être supprimé.');
            }

            $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        });

        // WebtoonCacheInvalidatorListener vide le cache au flush, donc ici avant la fin de la transaction : une lecture
        // simultanée peut l'avoir rempli à nouveau avec le titre supprimé
        $this->cache->invalidateTags(['webtoons_list']);
    }
}
