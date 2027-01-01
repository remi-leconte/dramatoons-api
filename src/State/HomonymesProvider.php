<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Webtoon;
use App\Repository\WebtoonRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<Webtoon>
 */
final class HomonymesProvider implements ProviderInterface
{
    public function __construct(private readonly WebtoonRepository $webtoonRepository) {}

    /**
     * @return list<Webtoon>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $webtoon = $this->webtoonRepository->find($uriVariables['id']) ?? throw new NotFoundHttpException();

        return $this->webtoonRepository->findHomonymesDeBlocageInverse($webtoon);
    }
}
