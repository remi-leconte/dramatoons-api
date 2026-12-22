<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\ResetPasswordInput;
use App\Entity\User;
use App\Security\CoupureSessions;
use App\Security\LimiteurConnexion;
use App\Service\UserMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * @implements ProcessorInterface<ResetPasswordInput, null>
 */
final class ResetPasswordProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly CoupureSessions $coupureSessions,
        #[Autowire(service: 'app.limiteur_connexion')]
        private readonly LimiteurConnexion $limiteurConnexion,
        private readonly UserMailer $userMailer,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        try {
            /** @var User $user */
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser((string) $data->token);
        } catch (ExpiredResetPasswordTokenException) {
            throw new BadRequestHttpException("Ce jeton de réinitialisation a expiré.");
        } catch (ResetPasswordExceptionInterface) {
            throw new NotFoundHttpException("Ce jeton de réinitialisation est invalide.");
        }

        // Supprime toutes les demandes du compte : aucun autre lien envoyé ne reste valable
        $this->resetPasswordHelper->removeResetRequest((string) $data->token);
        $user->setPassword($this->passwordHasher->hashPassword($user, (string) $data->password));
        // Comme depuis le profil : une adresse demandée par quelqu'un qui aurait eu accès au compte ne doit plus se valider
        $user->setPendingEmail(null);

        $this->entityManager->flush();
        $this->coupureSessions->couperToutes($user);
        $this->limiteurConnexion->debloquerLogin($user->getUserIdentifier());
        $this->userMailer->sendAlerteMotDePasse($user);

        return null;
    }
}
