<?php

namespace App\Repository;

use App\Entity\Webtoon;
use App\Entity\WebtoonTitle;
use App\Entity\WebtoonUser;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Webtoon>
 */
final class WebtoonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Webtoon::class);
    }

    public function findFilteredIdsForUser(User $user, array $params): array
    {
        $qb = $this->createQueryBuilder('w')->select('DISTINCT w.id');

        if (!empty($params['id'])) {
            $qb->andWhere('w.id = :id')
               ->setParameter('id', $params['id']);
        }

        if ($params['mode'] === 'bibliotheque') {
            $this->addLibraryCondition($qb, $user);

            if (!empty($params['status']) && is_array($params['status'])) {
                $qb->andWhere('wu.state IN (:includedStatuses)')
                   ->setParameter('includedStatuses', $params['status']);
            }

            if (!empty($params['exclude_status']) && is_array($params['exclude_status'])) {
                $qb->andWhere(
                    $qb->expr()->orX(
                        'wu.state NOT IN (:excludedStatuses)',
                        'wu.state IS NULL'
                    )
                )->setParameter('excludedStatuses', $params['exclude_status']);
            }
        } elseif ($params['mode'] === 'catalogue' || $params['mode'] === 'search') {
            $qb->andWhere('w.publish = :publish')
               ->setParameter('publish', true);

            $hasStatusFilters = (!empty($params['status']) && is_array($params['status'])) 
                             || (!empty($params['exclude_status']) && is_array($params['exclude_status']));

            if ($hasStatusFilters) {
                $qb->leftJoin('w.readers', 'wu', 'WITH', 'wu.reader = :user')
                   ->setParameter('user', $user);

                if (!empty($params['status']) && is_array($params['status'])) {
                    $qb->andWhere('wu.state IN (:includedStatuses)')
                       ->setParameter('includedStatuses', $params['status']);
                }

                if (!empty($params['exclude_status']) && is_array($params['exclude_status'])) {
                    $qb->andWhere('(wu.state NOT IN (:excludedStatuses) OR wu.state IS NULL)')
                       ->setParameter('excludedStatuses', $params['exclude_status']);
                }
            }
        } elseif ($params['mode'] === 'admin') {
            if (!$params['publish']) {
                $qb->andWhere('w.publish = :publish')
                   ->setParameter('publish', false);
            }
        } elseif ($params['mode'] === 'ext') {
            $this->addLibraryCondition($qb, $user);
        }

        if (!empty($params['title'])) {
            $qb->leftJoin('w.title', 'main_title')
               ->leftJoin('w.secondaryTitles', 'sec_titles')
               ->andWhere(
                   $qb->expr()->orX(
                       'main_title.title LIKE :searchTitle',
                       'sec_titles.title LIKE :searchTitle'
                   )
               )
               ->setParameter('searchTitle', '%' . $params['title'] . '%');
        }

        if (!empty($params['statusWebtoon'])) {
            $qb->andWhere('w.status LIKE :status')
                ->setParameter('status', $params['statusWebtoon']);
        }

        match ($params['sortBy']) {
            'id' => $qb->orderBy('w.id', $params['sortOrder']),
            'title' => $qb->leftJoin('w.title', 'sort_title')->orderBy('sort_title.title', $params['sortOrder']),
            'status' => $qb->orderBy('w.status', $params['sortOrder']),
            'publish' => $qb->orderBy('w.publish', $params['sortOrder']),
            'updated' => $qb->orderBy('w.updated', $params['sortOrder']),
            'rating' => $qb->orderBy('w.averageRating', $params['sortOrder']),
            'user_rating' => $qb->leftJoin('w.readers', 'wu_user', 'WITH', 'wu_user.reader = :user')
                                ->addSelect('wu_user.rate AS HIDDEN user_rate')
                                ->setParameter('user', $user)
                                ->orderBy('user_rate', $params['sortOrder']),
            // La bibliothèque (et l'extension) joint le suivi de l'utilisateur sous l'alias wu ; sans date de suivi,
            // le webtoon est rangé par sa propre date de modification
            'user_updated' => \in_array($params['mode'], ['bibliotheque', 'ext'], true)
                ? $qb->addSelect('COALESCE(wu.updated, w.updated) AS HIDDEN sort_user_updated')->orderBy('sort_user_updated', $params['sortOrder'])
                : $qb->orderBy('w.created', $params['sortOrder']),
            default => $qb->orderBy('w.created', $params['sortOrder']),
        };
        // Départage les égalités (statut, publication…) : sans ordre total, MariaDB peut ranger
        // différemment les ex aequo d'une page à l'autre, et la pagination répéter ou omettre un webtoon
        $qb->addOrderBy('w.id', $params['sortOrder']);

        $countQb = clone $qb;
        $totalItems = (int) $countQb->select('COUNT(DISTINCT w.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        if ($params['limit'] !== null) {
            $qb->setMaxResults($params['limit'])
               ->setFirstResult(($params['page'] - 1) * $params['limit']);
        }

        $ids = $qb->getQuery()->getSingleColumnResult();

        return ['ids' => $ids, 'totalItems' => $totalItems];
    }

    public function findByIdsWithUserProgress(array $ids, User $user): array
    {
        if (empty($ids)) {
            return [];
        }

        $fetched = $this->createQueryBuilder('w')
            ->where('w.id IN (:ids)') // ne respectera pas forcement l'ordre lors de la récupération
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        // Le suivi de l'utilisateur est lu à part : chargé par une jointure filtrée, la collection readers
        // ne contiendrait que lui, et Webtoon::isEditableByCreator() ne verrait pas les suivis des autres
        /** @var list<WebtoonUser> $progressions */
        $progressions = $this->getEntityManager()->createQueryBuilder()
            ->select('wu')
            ->from(WebtoonUser::class, 'wu')
            ->where('wu.webtoon IN (:ids)')
            ->andWhere('wu.reader = :user')
            ->setParameter('ids', $ids)
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
        $progressionParWebtoon = [];
        foreach ($progressions as $progress) {
            $progressionParWebtoon[$progress->getWebtoon()->getId()] = $progress;
        }

        // Rétablissement de l'ordre exact demandé par $ids
        $indexed = [];
        /** @var Webtoon $w */
        foreach ($fetched as $w) {
            if (isset($progressionParWebtoon[$w->getId()])) {
                $w->setUserProgress($progressionParWebtoon[$w->getId()]);
            }
            $indexed[$w->getId()] = $w;
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($indexed[$id])) {
                $ordered[] = $indexed[$id];
            }
        }

        return $ordered;
    }

    /**
     * Webtoons qui ont un titre en commun avec celui-ci, principal ou secondaire : bloqués s'il ne l'est pas, non
     * bloqués s'il l'est. La collation de la base ignore les majuscules et les accents.
     *
     * @return list<Webtoon>
     */
    public function findHomonymesDeBlocageInverse(Webtoon $webtoon): array
    {
        return $this->createQueryBuilder('w')
            ->distinct()
            // Le titre principal fait partie de secondaryTitles en base
            ->join('w.secondaryTitles', 't')
            ->join(WebtoonTitle::class, 'commun', 'WITH', 'commun.title = t.title AND commun.webtoon = :webtoon')
            ->where('w != :webtoon')
            ->andWhere(null === $webtoon->getCoverBlockedAt() ? 'w.coverBlockedAt IS NOT NULL' : 'w.coverBlockedAt IS NULL')
            ->setParameter('webtoon', $webtoon)
            ->orderBy('w.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Même condition que le listing de la bibliothèque (et de l'extension).
     */
    public function countLibrary(User $user): int
    {
        $qb = $this->createQueryBuilder('w')->select('COUNT(DISTINCT w.id)');
        $this->addLibraryCondition($qb, $user);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function addLibraryCondition(QueryBuilder $qb, User $user): void
    {
        $qb->leftJoin('w.readers', 'wu', 'WITH', 'wu.reader = :user')
            ->andWhere(
                $qb->expr()->orX(
                    'wu.state IS NOT NULL',
                    'wu.bookmark IS NOT NULL and wu.bookmark != 0',
                    'wu.rate IS NOT NULL',
                    'w.creator = :user AND w.publish = :unpublished'
                )
            )
            ->setParameter('user', $user)
            ->setParameter('unpublished', false);
    }
}
