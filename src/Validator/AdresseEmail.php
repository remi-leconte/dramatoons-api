<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * Règles d'une adresse email saisie (inscription, modification d'un compte, mot de passe oublié).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class AdresseEmail extends Compound
{
    private const LONGUEUR_MAX = 180;
    private const MESSAGE = 'L\'adresse email n\'est pas valide.';

    /**
     * @param array<string, mixed> $options
     *
     * @return list<Assert\Sequentially>
     */
    protected function getConstraints(array $options): array
    {
        // La longueur de la colonne, vérifiée en premier : l'analyse du mode strict est coûteuse sur une longue saisie.
        // Le mode strict refuse les adresses auxquelles Symfony ne peut pas envoyer de mail. Seul, il accepterait des adresses
        // non ASCII, dont plusieurs écritures mènent à la même boîte : chacune aurait sa propre limite d'envoi
        return [new Assert\Sequentially([
            new Assert\Length(max: self::LONGUEUR_MAX, maxMessage: self::MESSAGE),
            new Assert\Email(message: self::MESSAGE, mode: Assert\Email::VALIDATION_MODE_HTML5),
            new Assert\Email(message: self::MESSAGE, mode: Assert\Email::VALIDATION_MODE_STRICT),
        ])];
    }
}
