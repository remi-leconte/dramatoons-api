<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * Règles d'un mot de passe choisi (inscription, profil, mot de passe oublié). Aucune règle de composition.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class NouveauMotDePasse extends Compound
{
    /**
     * @param array<string, mixed> $options
     *
     * @return list<Assert\Sequentially>
     */
    protected function getConstraints(array $options): array
    {
        // Dans l'ordre : la base des fuites n'est interrogée que pour une longueur acceptée. Le maximum évite l'erreur
        // du hacheur de Symfony, qui refuse plus de 4 096 octets : 1 000 caractères en font au plus 4 000.
        return [new Assert\Sequentially([
            new Assert\Length(
                min: 15,
                max: 1000,
                minMessage: 'Le mot de passe doit contenir au moins 15 caractères.',
                maxMessage: 'Le mot de passe doit contenir au plus 1 000 caractères.',
            ),
            new MotDePasseNonFuite(),
        ])];
    }
}
