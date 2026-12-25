<?php

namespace App\Validator;

use App\Security\EmailValideVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\GroupProviderInterface;

final class GroupesValidationCompte implements GroupProviderInterface
{
    public const ADRESSE_UNIQUE = 'user:adresse_unique';

    public function __construct(private readonly Security $security) {}

    public function getGroups(object $object): array
    {
        $groupe = (new \ReflectionClass($object))->getShortName();

        // Refuser une adresse déjà prise révélerait qu'elle a un compte ; un administrateur voit déjà toutes les adresses.
        // Une seule étape : ses violations s'ajoutent aux autres au lieu d'attendre qu'elles soient corrigées
        return $this->security->isGranted(EmailValideVoter::ADMIN) ? [[$groupe, self::ADRESSE_UNIQUE]] : [$groupe];
    }
}
