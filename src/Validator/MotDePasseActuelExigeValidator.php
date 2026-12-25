<?php

namespace App\Validator;

use App\Dto\ModificationCompteInput;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class MotDePasseActuelExigeValidator extends ConstraintValidator
{
    public function __construct(private readonly Security $security) {}

    public function validate(mixed $modification, Constraint $constraint): void
    {
        if (!$constraint instanceof MotDePasseActuelExige) {
            throw new UnexpectedTypeException($constraint, MotDePasseActuelExige::class);
        }

        $connecte = $this->security->getUser();
        if (!$modification instanceof ModificationCompteInput || !$connecte instanceof User || $connecte->getId() !== $modification->id) {
            return;
        }

        // Un email changé permettrait de recevoir le lien de mot de passe oublié, et donc de prendre le compte ;
        // un email retiré empêcherait le lecteur de le récupérer ; un login changé, de se connecter
        if (null === $modification->plainPassword && $connecte->getEmail() === $modification->email && $connecte->getLogin() === $modification->login) {
            return;
        }

        // Groupe explicite : celui en cours est « ModificationCompteInput », celui de la séquence de GroupesValidationCompte, que cette contrainte n'a pas
        $this->context->getValidator()->inContext($this->context)
            ->atPath('currentPassword')
            ->validate($modification->currentPassword, new MotDePasseActuel(), 'Default');
    }
}
