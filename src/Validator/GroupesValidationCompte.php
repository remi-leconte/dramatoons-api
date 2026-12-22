<?php

namespace App\Validator;

use App\Entity\User;
use App\Security\EmailValideVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\GroupProviderInterface;

final class GroupesValidationCompte implements GroupProviderInterface
{
    public const ADRESSE_UNIQUE = 'user:adresse_unique';

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function getGroups(object $object): array
    {
        // Refuser une adresse déjà prise révélerait qu'elle a un compte ; un administrateur voit déjà toutes les adresses.
        // Une seule étape : ses violations s'ajoutent aux autres au lieu d'attendre qu'elles soient corrigées
        return $this->administrateur($object) ? [['User', self::ADRESSE_UNIQUE]] : ['User'];
    }

    private function administrateur(object $compte): bool
    {
        if (!$this->security->isGranted(EmailValideVoter::ADMIN)) {
            return false;
        }

        // Sur son propre compte, le voter lit l'adresse que la requête vient de saisir, pas encore validée : par l'id, car
        // le compte connecté est celui qu'on valide
        $connecte = $this->security->getUser();
        if ($compte instanceof User && null !== $compte->getId() && $connecte instanceof User && $connecte->getId() === $compte->getId()) {
            return null !== ($this->entityManager->getUnitOfWork()->getOriginalEntityData($compte)['email'] ?? null);
        }

        return true;
    }
}
