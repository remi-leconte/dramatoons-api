<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Webtoon;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;
use Vich\UploaderBundle\Storage\StorageInterface;

/**
 * @implements ProcessorInterface<Webtoon, Webtoon>
 */
final class BlocageCouvertureProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly UploadHandlerInterface $uploadHandler,
        private readonly StorageInterface $storage
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $chemin = $this->storage->resolvePath($data, 'imageFile');
        $this->uploadHandler->remove($data, 'imageFile');

        // VichUploader ne signale pas un fichier qu'il n'a pas pu effacer
        if (null !== $chemin && is_file($chemin)) {
            throw new \RuntimeException('La couverture n\'a pas pu être effacée du disque.');
        }

        if (null === $data->getCoverBlockedAt()) {
            $data->setCoverBlockedAt(new \DateTimeImmutable());
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
