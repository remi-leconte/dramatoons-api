<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\ModificationCompteInput;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Security\CoupureSessions;
use App\Service\LienValidationRefuseException;
use App\Service\UserMailer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class UserProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private UserPasswordHasherInterface $passwordHasher,
        private UserMailer $userMailer,
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private CoupureSessions $coupureSessions,
        private UserRepository $userRepository,
        private RateLimiterFactoryInterface $tentativeAdresseLimiter,
        private RateLimiterFactoryInterface $tentativesAdresseSiteLimiter,
        private RateLimiterFactoryInterface $modificationsCompteLimiter,
        private RateLimiterFactoryInterface $inscriptionLimiter,
        private RequestStack $requestStack,
        private Security $security
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $modification = $data instanceof ModificationCompteInput ? $data : null;
        $isNew = null === $modification;
        if (null !== $modification) {
            $data = $this->userRepository->find($modification->id) ?? throw new NotFoundHttpException();
        }

        // Après la validation : une inscription refusée par elle ne compte pas. En IPv6, un client reçoit souvent tout un réseau /64
        $ip = $this->requestStack->getMainRequest()?->getClientIp();
        if ($isNew && null !== $ip) {
            $limite = $this->inscriptionLimiter->create(IpUtils::anonymize($ip, 0, 8))->consume();
            if (!$limite->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limite->getRetryAfter()->getTimestamp() - time()), 'Trop d’inscriptions depuis votre connexion. Réessayez plus tard.');
            }
        }

        // Le mot de passe en clair n'est écrit que par le désérialiseur, qui respecte les groupes :
        // un administrateur ne peut pas changer celui d'un autre compte
        $plainPassword = $isNew ? $data->getPlainPassword() : $modification->plainPassword;
        $passwordChanged = !$isNew && null !== $plainPassword;

        // L'adresse saisie ne devient l'email qu'à l'ouverture de son lien (fiche 0015) ; un retrait reste immédiat
        $adresseSaisie = $isNew ? $data->getEmail() : $modification->email;
        $ancienneAdresse = $isNew ? null : $data->getEmail();
        // Comme la base et UniqueEntity : une adresse qui ne diffère que par les majuscules reste la même, enregistrée telle quelle
        $nouvelleAdresse = null !== $adresseSaisie && (null === $ancienneAdresse || mb_strtolower($adresseSaisie) !== mb_strtolower($ancienneAdresse));
        $retrait = null === $adresseSaisie && null !== $ancienneAdresse;

        $loginChanged = !$isNew && $modification->login !== $data->getLogin();
        $roleChanged = !$isNew && $modification->roles !== [$data->getRole()];
        $deactivated = !$isNew && $data->isPublish() && !$modification->publish;

        // Le changement est limité, pas son alerte ni son avis, qui partent toujours
        $auteur = $this->security->getUser();
        $parLuiMeme = !$isNew && $auteur instanceof User && $auteur->getId() === $data->getId();
        if ($parLuiMeme && ($passwordChanged || $loginChanged || $nouvelleAdresse || $retrait)) {
            $limite = $this->modificationsCompteLimiter->create((string) $data->getId())->consume();
            if (!$limite->isAccepted()) {
                throw new TropDeModificationsException($limite);
            }
        }

        // Une adresse déjà prise n'est refusée qu'à un administrateur (GroupesValidationCompte) : les autres reçoivent la même
        // réponse que pour une adresse libre, mais aucun lien ne part, et son titulaire est prévenu
        $titulaire = $nouvelleAdresse ? $this->userRepository->findOneBy(['email' => $adresseSaisie]) : null;

        // Le compte n'est modifié qu'à partir d'ici, tous les refus passés sauf un échec de l'enregistrement (plus bas)
        $avant = clone $data;
        if (null !== $modification) {
            $data->setLogin($modification->login);
            $data->setRoles($modification->roles);
            $data->setPublish($modification->publish);
        }
        if (null !== $plainPassword) {
            $data->setPassword($this->passwordHasher->hashPassword($data, $plainPassword));
            $data->setPlainPassword(null);
        }
        if ($nouvelleAdresse) {
            $data->setEmail($ancienneAdresse);
            $data->setPendingEmail($adresseSaisie);
        } else {
            $data->setEmail($adresseSaisie);
            // Un nouveau mot de passe écarte une adresse demandée par quelqu'un qui aurait eu accès au compte
            if ($retrait || $passwordChanged) {
                $data->setPendingEmail(null);
            }
        }

        // On persiste en BDD via le processeur d'API Platform
        try {
            $result = $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        } catch (\Throwable $exception) {
            if ($parLuiMeme) {
                // Le compte de la session est déjà modifié : elle reprend celui d'avant, sinon l'échec déconnecterait
                $this->security->getToken()?->setUser($avant);
            }
            if (!$exception instanceof UniqueConstraintViolationException) {
                throw $exception;
            }

            // Deux requêtes simultanées passent toutes deux UniqueEntity, et l'index refuse la seconde (l'email n'est écrit
            // qu'à la validation). Le message de la base, qui cite la requête, ne doit pas partir dans la réponse
            throw new ConflictHttpException('Ce login vient d’être pris par un autre compte.', $exception);
        }

        // Un lien de mot de passe oublié déjà envoyé à l'adresse retirée ne doit plus permettre de prendre le compte
        if ($retrait || $passwordChanged) {
            $this->resetPasswordRequestRepository->removeRequests($data);
        }

        // Sous l'ancien login : un compte qui le reprendrait hériterait sinon de ces sessions
        if ($loginChanged) {
            $this->coupureSessions->couperExtension($avant);
        }

        if ($passwordChanged || $deactivated) {
            $this->coupureSessions->couperToutes($data);
        } elseif ($loginChanged || $roleChanged) {
            // Pour un rôle, l'extension garde sa session : son jeton relit les rôles à chaque requête
            $this->coupureSessions->couperSite($data);
        }

        // En dernier : une erreur de mise en file ne doit empêcher ni l'invalidation des liens ni la coupure des sessions
        if ($nouvelleAdresse) {
            try {
                if (null === $titulaire) {
                    $this->userMailer->sendVerificationEmail($data);
                } else {
                    $this->userMailer->limiterLienValidation($data);
                }
            } catch (LienValidationRefuseException) {
                // Même réponse : le lecteur redemande le lien depuis son profil, où le refus s'affiche
            }
        }
        if (null !== $titulaire
            && $this->tentativeAdresseLimiter->create((string) $titulaire->getId())->consume()->isAccepted()
            && $this->tentativesAdresseSiteLimiter->create()->consume()->isAccepted()) {
            $this->userMailer->sendAvisTentativeAdresse($titulaire);
        }
        if ($nouvelleAdresse && null !== $ancienneAdresse) {
            $this->userMailer->sendAvisChangementAdresse($data, $ancienneAdresse);
        }
        if ($retrait) {
            $this->userMailer->sendAvisRetraitAdresse($data, $ancienneAdresse);
        }
        if (null !== $data->getEmail()) {
            if ($passwordChanged) {
                $this->userMailer->sendAlerteMotDePasse($data);
            }
            if ($loginChanged) {
                $this->userMailer->sendAlerteLogin($data, !$parLuiMeme);
            }
        }

        return $result;
    }
}