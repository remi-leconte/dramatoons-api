<?php

namespace App\Validator;

use App\Dto\ModificationCompteInput;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class InchangeableSurSonCompteValidator extends ConstraintValidator
{
    public function __construct(private readonly Security $security) {}

    public function validate(mixed $valeur, Constraint $constraint): void
    {
        if (!$constraint instanceof InchangeableSurSonCompte) {
            throw new UnexpectedTypeException($constraint, InchangeableSurSonCompte::class);
        }

        $modification = $this->context->getObject();
        $connecte = $this->security->getUser();
        if (!$modification instanceof ModificationCompteInput || !$connecte instanceof User || $connecte->getId() !== $modification->id) {
            return;
        }

        if ($valeur !== (new ModificationCompteInput($connecte))->{$constraint->champ}) {
            $this->context->addViolation($constraint->message);
        }
    }
}
