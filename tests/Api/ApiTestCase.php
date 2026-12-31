<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase as BaseApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Tests\BaseDesFuitesSimulee;
use App\Tests\MiseEnFileSimulee;
use App\Tests\ServeurMailsSimule;
use App\Tests\SuiviErreursSimule;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

abstract class ApiTestCase extends BaseApiTestCase
{
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Les tentatives de connexion sont comptées par IP dans Redis, qui survit d'un test à l'autre : toutes les
        // requêtes des tests venant de la même IP, les échecs des tests précédents bloqueraient les suivants
        static::getContainer()->get('cache.limiteur_connexion')->clear();
        static::getContainer()->get('cache.limiteur_tentative_adresse')->clear();
        static::getContainer()->get('cache.limiteur_lien_validation')->clear();
        static::getContainer()->get('cache.limiteur_inscription')->clear();
        static::getContainer()->get('cache.limiteur_envoi_mails')->clear();
        static::getContainer()->get('cache.limiteur_mot_de_passe_oublie')->clear();
        static::getContainer()->get('cache.limiteur_modifications_compte')->clear();
        BaseDesFuitesSimulee::reinitialiser();
        ServeurMailsSimule::reinitialiser();
        MiseEnFileSimulee::reinitialiser();
        SuiviErreursSimule::reinitialiser();
    }

    protected function client(?User $utilisateur = null): Client
    {
        $options = ['headers' => ['Accept' => 'application/ld+json']];

        if (null !== $utilisateur) {
            // Foundry relit l'utilisateur dans le noyau de la requête précédente, où il peut être resté en mémoire
            // différent de la base : un noyau neuf le relit tel qu'il est enregistré
            static::ensureKernelShutdown();
            $options['auth_bearer'] = static::getContainer()->get(JWTTokenManagerInterface::class)->create($utilisateur);
        }

        return static::createClient([], $options);
    }

    /**
     * @param array<string, mixed> $donnees
     */
    protected function post(?User $utilisateur, string $url, array $donnees): ResponseInterface
    {
        return $this->client($utilisateur)->request('POST', $url, [
            'json' => $donnees,
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
    }

    /**
     * Redemande le lien de l'adresse en attente de ce compte, comme le bouton du profil.
     */
    protected function renvoyerLien(?User $utilisateur): ResponseInterface
    {
        return $this->post($utilisateur, '/users/resend-verification', []);
    }

    /**
     * Rend son jeton à la limite des liens de mot de passe oublié de tout le site (un d'un coup), pour un test qui en
     * demande plusieurs sans étudier cette limite (LimitesAutresEmailsTest l'étudie).
     */
    protected function rechargerLimiteDuMotDePasseOublie(): void
    {
        static::getContainer()->get('cache.limiteur_mot_de_passe_oublie')->clear();
    }

    /**
     * @param array<string, mixed> $donnees
     */
    protected function patch(?User $utilisateur, string $url, array $donnees): ResponseInterface
    {
        return $this->client($utilisateur)->request('PATCH', $url, [
            'json' => $donnees,
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
    }

    /**
     * Code et corps d'une réponse (vide pour un 204), sans le @id que JSON-LD tire au hasard pour une ressource
     * sans identifiant : deux réponses identiques pour l'utilisateur donnent le même résultat.
     *
     * @return array{int, array<string, mixed>}
     */
    protected function reponseComparable(ResponseInterface $reponse): array
    {
        $corps = '' === $reponse->getContent(false) ? [] : $reponse->toArray(false);
        unset($corps['@id']);

        return [$reponse->getStatusCode(), $corps];
    }

    /**
     * Changements d'un compte qui lui demandent une nouvelle adresse, donc envoient un lien de vérification à celle-ci et un
     * avis à l'ancienne, et coupent des sessions :
     * fait par un administrateur, changement (le titulaire y ajoute son mot de passe actuel), extension coupée (lu par
     * CoupureSessionsTest seulement, les autres tests l'ignorent).
     *
     * @return iterable<string, array{bool, array<string, mixed>, bool}>
     */
    public static function changementsAvecEmail(): iterable
    {
        yield 'le titulaire change son email et son mot de passe' => [false, ['email' => 'nouvelle@dramatoons.test', 'plainPassword' => 'nouveau mot de passe'], true];
        yield 'le titulaire change son email et son login' => [false, ['email' => 'nouvelle@dramatoons.test', 'login' => 'nouveau-login'], true];
        yield 'un administrateur change l’email et désactive le compte' => [true, ['email' => 'nouvelle@dramatoons.test', 'publish' => false], true];
        yield 'un administrateur change l’email et le rôle' => [true, ['email' => 'nouvelle@dramatoons.test', 'roles' => ['ROLE_MODO']], false];
    }

    /**
     * Mails qu'envoie un changement de changementsAvecEmail() : le lien à la nouvelle adresse, l'avis à l'ancienne, et une
     * alerte par nouveau mot de passe ou nouveau login.
     *
     * @param array<string, mixed> $modification
     */
    protected static function mailsDuChangement(array $modification): int
    {
        return 2 + \count(array_intersect_key($modification, ['plainPassword' => true, 'login' => true]));
    }

    /**
     * Mails envoyés par la dernière requête, une fois la file des mails traitée comme par le worker.
     *
     * @return list<Email>
     */
    protected function mailsEnvoyes(): array
    {
        static::traiterLesFilesDesMails();
        $mails = [];
        foreach ($this->getMailerEvents() as $evenement) {
            if (!$evenement->isQueued()) {
                $mail = $evenement->getMessage();
                $this->assertInstanceOf(Email::class, $mail);
                $mails[] = $mail;
            }
        }

        return $mails;
    }

    /**
     * Traite la file des mails pendant une panne du serveur de mails (ServeurMailsSimule::panne()) : chaque mail de la
     * dernière requête échoue à tous ses essais et finit parmi les mails gardés de côté, sans qu'aucun ne parte.
     */
    protected function assertMailsGardesDeCote(int $nombre): void
    {
        $echecs = 0;
        foreach (['async_liens', 'async'] as $file) {
            try {
                static::consumeQueuedMessages($file);
            } catch (HandlerFailedException $exception) {
                $this->assertInstanceOf(TransportException::class, $exception->getPrevious());
                ++$echecs;
            }
        }
        $this->assertGreaterThan(0, $echecs, 'Le traitement de la file aurait dû échouer');
        $this->assertQueuedMessageCount($nombre, 'failed', SendEmailMessage::class);
        $this->assertEmailCount(0);
    }

    /**
     * Dans l'ordre du worker, la file des liens d'abord ; pas les mails gardés de côté.
     */
    protected static function traiterLesFilesDesMails(): void
    {
        static::consumeQueuedMessages('async_liens');
        static::consumeQueuedMessages('async');
    }

    protected function mailEnvoye(): Email
    {
        $mails = $this->mailsEnvoyes();
        $this->assertCount(1, $mails);

        return $mails[0];
    }

    /**
     * Jeton du lien `$chemin#token=…` contenu dans le seul mail envoyé par la dernière requête, après avoir vérifié son destinataire.
     */
    protected function jetonDuMail(string $chemin, string $destinataire): string
    {
        $mail = $this->mailEnvoye();
        $this->assertEmailAddressContains($mail, 'To', $destinataire);
        $this->assertSame(1, preg_match('~'.preg_quote($chemin.'#token=', '~').'([0-9A-Za-z]+)~', (string) $mail->getHtmlBody(), $lien), 'Le mail ne contient pas de lien '.$chemin);

        return $lien[1];
    }

    /**
     * Seul mail envoyé à cette adresse par la dernière requête, qui a pu en envoyer d'autres ailleurs (avis à l'ancienne adresse).
     */
    protected function mailA(string $destinataire): Email
    {
        $mails = array_values(array_filter(
            $this->mailsEnvoyes(),
            fn (Email $mail) => \in_array(strtolower($destinataire), array_map(fn ($adresse) => strtolower($adresse->getAddress()), $mail->getTo()), true)
        ));
        $this->assertCount(1, $mails, 'Un seul mail attendu pour '.$destinataire);

        return $mails[0];
    }

    /**
     * Paramètres du lien `FRONTEND_URL/verify#…` contenu dans le seul mail envoyé à ce destinataire par la dernière requête.
     */
    protected function lienDeVerification(string $destinataire): string
    {
        $mail = $this->mailA($destinataire);
        // Le lien mène au front, pas à /users/verify de l'API
        $front = preg_quote((string) ($_SERVER['FRONTEND_URL'] ?? $_ENV['FRONTEND_URL']), '~');
        $this->assertSame(1, preg_match('~href="'.$front.'/verify\#([^"]+)"~', (string) $mail->getHtmlBody(), $lien), 'Le mail ne contient pas de lien vers /verify du front');

        return html_entity_decode($lien[1]);
    }

    /**
     * Appel du front à l'ouverture du lien de vérification : POST /users/verify avec les paramètres du lien dans le corps.
     */
    protected function verifier(string $parametres): ResponseInterface
    {
        parse_str($parametres, $valeurs);

        return $this->post(null, '/users/verify', $valeurs);
    }

    /**
     * json_login n'accepte que application/json, pas le JSON-LD envoyé par post().
     */
    protected function connexion(string $login, string $motDePasse): ResponseInterface
    {
        return $this->client()->request('POST', '/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    /**
     * Ids des webtoons renvoyés par le listing, dans l'ordre.
     *
     * @param array<string, string|list<string>> $parametres
     *
     * @return list<int>
     */
    protected function listing(?User $utilisateur, string $mode, array $parametres = []): array
    {
        $reponse = $this->client($utilisateur)->request('GET', '/webtoons', [
            'query' => ['mode' => $mode, 'pagination' => 'false'] + $parametres,
        ]);
        $this->assertResponseIsSuccessful();

        return array_map(static fn (array $webtoon): int => $webtoon['id'], $reponse->toArray()['member']);
    }
}
