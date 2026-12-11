<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Security\CoupureSessions;
use App\Service\UserMailer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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

        // On prépare le drapeau avant la persistance
        $shouldSendEmail = $isNew || $emailChanged;

        // On persiste en BDD via le processeur d'API Platform
        $result = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        // Si la BDD a accepté l'entité, on délègue l'envoi et la génération des tokens au service
        if ($shouldSendEmail) {
            $this->userMailer->sendVerificationEmail($data);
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

        return $result;
    }
}