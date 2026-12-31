<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Sur un champ de la modification d'un compte : seul un autre que son propriétaire peut le changer.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class InchangeableSurSonCompte extends Constraint
{
    /** @param 'roles'|'publish' $champ Le champ qui la porte : dans un Sequentially, Symfony ne donne pas son nom au validateur */
    public function __construct(public readonly string $champ, public readonly string $message, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(groups: $groups, payload: $payload);
    }
}
