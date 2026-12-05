<?php

namespace App\State;

use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ParameterNotFound;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Repository\WebtoonRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class WebtoonProvider implements ProviderInterface
{
    public const MODES = ['bibliotheque', 'catalogue', 'search', 'ext', 'admin'];
    public const SORTS = ['added', 'title', 'rating', 'user_rating', 'user_updated', 'id', 'status', 'publish', 'updated'];

    public function __construct(
        private WebtoonRepository $webtoonRepository,
        private Security $security,
        private TagAwareCacheInterface $cache,
        private Pagination $pagination
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        /** @var User|null $user */
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return [];
        }

        // Valeurs validées par API Platform ; les défauts sont ceux des paramètres de l'opération GetCollection de
        // Webtoon, et un filtre absent vaut null
        $parametres = $operation->getParameters();
        $valeur = static function (string $cle) use ($parametres): mixed {
            $valeur = $parametres?->get($cle)?->getValue();

            return $valeur instanceof ParameterNotFound ? null : $valeur;
        };

        $paginationEnabled = $this->pagination->isEnabled($operation, $context);
        [$page, , $limit] = $this->pagination->getPagination($operation, $context);

        $queryParams = [
            'mode' => $valeur('mode'),
            'title' => $valeur('title'),
            'status' => $valeur('status'),
            'exclude_status' => $valeur('exclude_status'),
            'statusWebtoon' => $valeur('statusWebtoon'),
            'id' => $valeur('id'),
            'publish' => $valeur('publish'),
            'page' => $page,
            'limit' => $paginationEnabled ? $limit : null,
            'sortBy' => $valeur('sortBy'),
            'sortOrder' => strtoupper($valeur('sortOrder')),
        ];
        
        $cacheKey = sprintf('webtoons_u%d_%s', $user->getId(), md5(json_encode($queryParams)));

        $cachedData = $this->cache->get($cacheKey, function (ItemInterface $item) use ($user, $queryParams) {
            $item->expiresAfter(new \DateInterval('P10D'));
            $item->tag(['webtoons_list', 'user_' . $user->getId()]);

            return $this->webtoonRepository->findFilteredIdsForUser($user, $queryParams);
        });

        $webtoons = [];
        if (!empty($cachedData['ids'])) {
            $webtoons = $this->webtoonRepository->findByIdsWithUserProgress($cachedData['ids'], $user);
        }

        if (!$paginationEnabled) {
            return $webtoons;
        }

        return new TraversablePaginator(
            new \ArrayIterator($webtoons),
            (float) $page,
            (float) $limit,
            (float) $cachedData['totalItems']
        );
    }
}