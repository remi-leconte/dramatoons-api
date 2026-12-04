<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Webtoon;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;

/**
 * @implements ProcessorInterface<Webtoon, Webtoon>
 */
final class WebtoonCoverProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly UploadHandlerInterface $uploadHandler
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // VichUploader n'enregistre le fichier que si Doctrine voit `updated` changer, et Doctrine compare les dates
        // à la seconde, comme en base : un envoi dans la même seconde qu'une modification du webtoon serait ignoré
        $this->uploadHandler->clean($data, 'imageFile');
        $this->uploadHandler->upload($data, 'imageFile');

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
