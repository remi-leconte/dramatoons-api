<?php

namespace App\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Dto\ModificationCompteInput;
use App\Entity\User;
use App\Security\EmailValideVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

#[AsDecorator(decorates: 'api_platform.serializer.context_builder')]
final class UserContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $inner,
        private Security $security
    ) {}

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->inner->createFromRequest($request, $normalization, $extractedAttributes);

        if (isset($context['groups'])) {
            
            $currentUser = $this->security->getUser();

            // Seulement en complément de webtoon:write : une autre écriture d'un webtoon (couverture) ne doit pas toucher à publish
            if ($this->security->isGranted(EmailValideVoter::MODO) && \in_array('webtoon:write', (array) $context['groups'], true)) {
                $this->addGroupIfMissing($context, 'webtoon:write:modo'); // publish
            }

            $targetUser = $request->attributes->get('data');

            // user:read:owner contient des champs que personne ne doit écrire (roles, verified, lastLogin…) :
            // il ne sert qu'en lecture, et chaque profil a son propre groupe d'écriture
            if ($this->security->isGranted(EmailValideVoter::ADMIN)) {
                if ($normalization) {
                    $this->addGroupIfMissing($context, 'user:read:owner');
                } elseif ($targetUser instanceof User) {
                    // Seulement sur un compte existant : un compte créé, même par un admin, est un utilisateur actif
                    $this->addGroupIfMissing($context, 'user:patch:admin');
                }
            }

            // Dans la réponse à une modification, « data » est encore ce qui a été reçu
            $targetId = match (true) {
                $targetUser instanceof User => $targetUser->getId(),
                $targetUser instanceof ModificationCompteInput => $targetUser->id,
                default => null,
            };
            if ($currentUser instanceof User && null !== $targetId && $currentUser->getId() === $targetId) {
                $this->addGroupIfMissing($context, $normalization ? 'user:read:owner' : 'user:patch:owner');
            }

            if (!$normalization && $targetUser instanceof User && ModificationCompteInput::class === ($context['input']['class'] ?? null)) {
                $context[self::ASSIGN_OBJECT_TO_POPULATE] = false;
                $context[AbstractNormalizer::OBJECT_TO_POPULATE] = new ModificationCompteInput($targetUser);
            }
        }

        return $context;
    }

    private function addGroupIfMissing(array &$context, string $group): void
    {
        if (!in_array($group, $context['groups'], true)) {
            $context['groups'][] = $group;
        }
    }
}