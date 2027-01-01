<?php

namespace App\EventListener;

use App\Entity\Webtoon;
use App\Entity\WebtoonTitle;
use App\Entity\WebtoonUser;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[AsEntityListener(event: Events::postPersist, method: 'webtoonChanged', entity: Webtoon::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'webtoonChanged', entity: Webtoon::class)]
#[AsEntityListener(event: Events::postRemove, method: 'webtoonChanged', entity: Webtoon::class)]
#[AsEntityListener(event: Events::postPersist, method: 'webtoonChanged', entity: WebtoonTitle::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'webtoonChanged', entity: WebtoonTitle::class)]
#[AsEntityListener(event: Events::postRemove, method: 'webtoonChanged', entity: WebtoonTitle::class)]
#[AsEntityListener(event: Events::postPersist, method: 'followCreatedOrRemoved', entity: WebtoonUser::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'followUpdated', entity: WebtoonUser::class)]
#[AsEntityListener(event: Events::preRemove, method: 'followCreatedOrRemoved', entity: WebtoonUser::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class WebtoonCacheInvalidatorListener
{
    /** @var array<string, true> */
    private array $tags = [];

    public function __construct(
        private readonly TagAwareCacheInterface $cache
    ) {}

    public function webtoonChanged(): void
    {
        $this->tags['webtoons_list'] = true;
    }

    public function followCreatedOrRemoved(WebtoonUser $suivi): void
    {
        $this->followChanged($suivi, null !== $suivi->getRate());
    }

    public function followUpdated(WebtoonUser $suivi, PreUpdateEventArgs $args): void
    {
        $this->followChanged($suivi, $args->hasChangedField('rate'));
    }

    // Vidé seulement une fois en base : vidé plus tôt, le cache pourrait être rempli à nouveau avec l'ancien état
    // par une requête simultanée. Un flush fait dans une transaction plus large part avant sa fin : le code qui l'ouvre
    // vide le cache à nouveau après elle
    public function postFlush(): void
    {
        if ([] === $this->tags) {
            return;
        }

        $tags = array_keys($this->tags);
        $this->tags = [];
        $this->cache->invalidateTags($tags);
    }

    private function followChanged(WebtoonUser $suivi, bool $rateChanged): void
    {
        // Suppression lue au preRemove : au postRemove, Doctrine a déjà vidé l'id d'un compte supprimé dans le même flush
        $this->tags['user_'.$suivi->getReader()?->getId()] = true;

        // La note moyenne est recalculée par une requête DQL, qui ne déclenche pas webtoonChanged() : sans ce tag,
        // les listings des autres utilisateurs triés par note garderaient l'ancien ordre
        if ($rateChanged) {
            $this->tags['webtoons_list'] = true;
        }
    }
}
