<?php

namespace App\Validator;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Étape de préparation de l'email facultatif (changement en parallèle, fiche 0008 du workspace) : un compte sans email,
 * créé par la version suivante, doit rester modifiable si l'on revient à celle-ci. À retirer avec dramatoons-api#218.
 */
final class EmailExigeValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    public function validate(mixed $compte, Constraint $constraint): void
    {
        if (!$constraint instanceof EmailExige) {
            throw new UnexpectedTypeException($constraint, EmailExige::class);
        }

        if (!$compte instanceof User || null !== $compte->getEmail()) {
            return;
        }

        $enregistre = null === $compte->getId() ? [] : $this->entityManager->getUnitOfWork()->getOriginalEntityData($compte);
        if (\array_key_exists('email', $enregistre) && null === $enregistre['email']) {
            return;
        }

        $this->context->buildViolation($constraint->message)->atPath('email')->addViolation();
    }
}
