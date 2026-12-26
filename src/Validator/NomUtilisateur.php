<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * Règles d'un login choisi (inscription, modification d'un compte).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class NomUtilisateur extends Compound
{
    /**
     * @param array<string, mixed> $options
     *
     * @return list<Constraint>
     */
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\NotBlank(message: 'Le login est obligatoire.'),
            // \z et non $, qui laisserait passer un saut de ligne final
            new Assert\Regex(pattern: '/^[A-Za-z0-9_-]{4,30}\z/', message: "Le nom d'utilisateur doit faire de 4 à 30 caractères : lettres sans accent, chiffres, tiret (-) et tiret bas (_)."),
        ];
    }
}
