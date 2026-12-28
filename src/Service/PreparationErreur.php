<?php

namespace App\Service;

use App\Entity\User;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Dernière étape avant l'envoi d'un événement au suivi des erreurs : y ajoute le compte connecté et en retire ce qui peut
 * contenir une donnée d'un lecteur.
 */
final readonly class PreparationErreur
{
    public const string ENVOI_ABANDONNE = 'Un mail n’a pas pu partir après tous ses essais';

    public function __construct(
        #[Autowire(service: 'security.untracked_token_storage')]
        private TokenStorageInterface $tokenStorage,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
    ) {}

    public function __invoke(Event $event, ?EventHint $hint = null): ?Event
    {
        // Déjà signalée par la commande elle-même, avant que le worker la voie échouer
        if ($hint?->exception instanceof RunCommandFailedException && null !== $hint->exception->getPrevious()) {
            return null;
        }

        // La ligne de commande complète, avec ses arguments
        $event->setExtra([]);

        // Le message du serveur de mails cite souvent l'adresse du lecteur
        if (SendEmailMessage::class === ($event->getTags()['messenger.message_class'] ?? null)) {
            foreach ($event->getExceptions() as $exception) {
                $exception->setValue(self::ENVOI_ABANDONNE);
            }
        } else {
            $this->deplacerMessages($event);
        }

        $compte = null === $event->getUser() ? $this->compteConnecte() : null;
        if (null !== $compte) {
            $this->ajouterCompte($event, $compte->getLogin(), $compte);
        }

        return $event;
    }

    /**
     * Le login va dans un contexte à part : GlitchTip garde sans limite de durée ce qu'il lit dans l'utilisateur d'un événement.
     */
    public function ajouterCompte(Event $event, ?string $login, ?User $compte): void
    {
        $contexte = ['login' => $login];
        if (null !== $compte) {
            $event->setUser(UserDataBag::createFromUserIdentifier((string) $compte->getId()));
            $contexte['fiche'] = sprintf('%s/admin/users/%d', $this->frontendUrl, $compte->getId());
        }
        $event->setContext('compte', $contexte);
    }

    /**
     * GlitchTip fait du message d'une exception le titre du problème, qu'il recopie dans le mail d'alerte : ce message, qui peut
     * contenir une donnée d'un lecteur, ne se lit que dans le détail.
     */
    private function deplacerMessages(Event $event): void
    {
        $messages = [];
        foreach ($event->getExceptions() as $exception) {
            $messages[] = sprintf('%s : %s', $exception->getType(), $exception->getValue());
            $exception->setValue('');
        }
        if ([] === $messages) {
            return;
        }

        $message = implode("\n", $messages);
        $event->setContext('erreur', ['message' => $message]);
        // Sans son message, deux erreurs différentes du même type au même endroit feraient un seul problème
        $event->setFingerprint(['{{ default }}', $message]);
    }

    private function compteConnecte(): ?User
    {
        try {
            $utilisateur = $this->tokenStorage->getToken()?->getUser();
        } catch (\Throwable) {
            // Lire la session relit le compte en base, qui peut être la cause de l'erreur à envoyer
            return null;
        }

        return $utilisateur instanceof User ? $utilisateur : null;
    }
}
