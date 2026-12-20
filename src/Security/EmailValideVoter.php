<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Droits qui demandent un email validé. Un droit à part et non un rôle : User::isEqualTo() compare les rôles, et
 * valider son email fermerait alors la session. Le compte étant relu à chaque requête, une validation compte aussitôt.
 *
 * @extends Voter<string, mixed>
 */
final class EmailValideVoter extends Voter
{
    public const EMAIL_VALIDE = 'EMAIL_VALIDE';
    public const MODO = 'MODO_EMAIL_VALIDE';
    public const ADMIN = 'ADMIN_EMAIL_VALIDE';

    private const ROLES = [self::EMAIL_VALIDE => 'ROLE_USER', self::MODO => 'ROLE_MODO', self::ADMIN => 'ROLE_ADMIN'];

    public function __construct(
        private AccessDecisionManagerInterface $accessDecisionManager
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::ROLES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User
            && true === $user->isVerified()
            && $this->accessDecisionManager->decide($token, [self::ROLES[$attribute]]);
    }
}
