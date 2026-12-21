<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Security\CoupureSessions;
use App\Service\UserMailer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private UserPasswordHasherInterface $passwordHasher,
        private UserMailer $userMailer,
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private CoupureSessions $coupureSessions
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $isNew = null === $data->getId();
        $previousData = $context['previous_data'] ?? null;

        // Le mot de passe en clair n'est écrit que par le désérialiseur, qui respecte les groupes :
        // un administrateur ne peut pas changer celui d'un autre compte
        $plainPassword = $data->getPlainPassword();
        $passwordChanged = !$isNew && null !== $plainPassword;
        if (null !== $plainPassword) {
            $data->setPassword($this->passwordHasher->hashPassword($data, $plainPassword));
            $data->setPlainPassword(null);
        }

        // Vérification du changement d'email
        $emailChanged = false;
        if (!$isNew && $previousData instanceof User) {
            if ($previousData->getEmail() !== $data->getEmail()) {
                $emailChanged = true;
            }
        }

        $deactivated = $previousData instanceof User && $previousData->isPublish() && !$data->isPublish();
        $loginChanged = $previousData instanceof User && $previousData->getLogin() !== $data->getLogin();
        $roleChanged = $previousData instanceof User && $previousData->getRole() !== $data->getRole();

        // Une adresse enregistrée directement remplace celle en attente, dont le lien ne doit plus la valider
        if ($emailChanged) {
            $data->setPendingEmail(null);
        }

        // Ici et non à l'envoi du lien : une adresse retirée n'en reçoit aucun, et le compte ne doit pas rester validé
        if ($isNew || $emailChanged) {
            $data->setVerified(false);
        }

        // On persiste en BDD via le processeur d'API Platform
        try {
            $result = $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        } catch (UniqueConstraintViolationException $exception) {
            // Deux requêtes simultanées passent toutes deux UniqueEntity, et l'index refuse la seconde.
            // Le message de la base, qui cite la requête, ne doit pas partir dans la réponse
            throw new ConflictHttpException('Ce login ou cet email vient d’être pris par un autre compte.', $exception);
        }

        // Un lien de mot de passe oublié déjà envoyé, peut-être à l'ancienne adresse, ne doit plus permettre de prendre le compte
        if ($emailChanged || $passwordChanged) {
            $this->resetPasswordRequestRepository->removeRequests($data);
        }

        // Sous l'ancien login : un compte qui le reprendrait hériterait sinon de ces sessions
        if ($loginChanged) {
            $this->coupureSessions->couperExtension($previousData);
        }

        if ($passwordChanged || $deactivated) {
            $this->coupureSessions->couperToutes($data);
        } elseif ($loginChanged || $roleChanged) {
            // Pour un rôle, l'extension garde sa session : son jeton relit les rôles à chaque requête
            $this->coupureSessions->couperSite($data);
        }

        // En dernier : une erreur de mise en file ne doit empêcher ni l'invalidation des liens ni la coupure des sessions
        if (($isNew || $emailChanged) && null !== $data->getEmail()) {
            $this->userMailer->sendVerificationEmail($data);
        }

        return $result;
    }
}