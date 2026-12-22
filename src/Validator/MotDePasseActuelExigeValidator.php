<?php

namespace App\Validator;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class MotDePasseActuelExigeValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function validate(mixed $compte, Constraint $constraint): void
    {
        if (!$constraint instanceof MotDePasseActuelExige) {
            throw new UnexpectedTypeException($constraint, MotDePasseActuelExige::class);
        }

        $connecte = $this->security->getUser();
        // Par l'id : le login de la session est peut-être celui que la même requête change
        if (!$compte instanceof User || null === $compte->getId() || !$connecte instanceof User || $connecte->getId() !== $compte->getId()) {
            return;
        }

        // Un email changé permettrait de recevoir le lien de mot de passe oublié, et donc de prendre le compte ;
        // un email retiré empêcherait le lecteur de le récupérer ; un login changé, de se connecter
        $enregistre = $this->entityManager->getUnitOfWork()->getOriginalEntityData($compte);
        if (null === $compte->getPlainPassword() && ($enregistre['email'] ?? null) === $compte->getEmail() && ($enregistre['login'] ?? null) === $compte->getLogin()) {
            return;
        }

        // Groupe explicite : celui en cours est « User », celui de la séquence de GroupesValidationCompte, que cette contrainte n'a pas
        $this->context->getValidator()->inContext($this->context)
            ->atPath('currentPassword')
            ->validate($compte->getCurrentPassword(), new MotDePasseActuel(), 'Default');
    }
}
