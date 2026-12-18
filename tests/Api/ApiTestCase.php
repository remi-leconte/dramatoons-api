<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase as BaseApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Tests\BaseDesFuitesSimulee;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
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
        BaseDesFuitesSimulee::reinitialiser();
    }

    protected function client(?User $utilisateur = null): Client
    {
        $options = ['headers' => ['Accept' => 'application/ld+json']];

        if (null !== $utilisateur) {
            // Foundry relit l'utilisateur dans le noyau de la requête précédente, dont une modification refusée (422)
            // reste en mémoire sans être enregistrée : un noyau neuf le relit tel qu'il est en base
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
     * Jeton du lien `$chemin?token=…` contenu dans le seul mail envoyé par la dernière requête, après avoir vérifié son destinataire.
     */
    protected function jetonDuMail(string $chemin, string $destinataire): string
    {
        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        $this->assertInstanceOf(Email::class, $mail);
        $this->assertEmailAddressContains($mail, 'To', $destinataire);
        $this->assertSame(1, preg_match('#'.preg_quote($chemin, '#').'\?token=([0-9A-Za-z]+)#', (string) $mail->getHtmlBody(), $lien), 'Le mail ne contient pas de lien '.$chemin);

        return $lien[1];
    }

    /**
     * Paramètres du lien `FRONTEND_URL/verify?…` contenu dans le seul mail envoyé par la dernière requête, après avoir vérifié son destinataire.
     */
    protected function lienDeVerification(string $destinataire): string
    {
        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        $this->assertInstanceOf(Email::class, $mail);
        $this->assertEmailAddressContains($mail, 'To', $destinataire);
        // Le lien mène au front, pas à /users/verify de l'API
        $front = preg_quote((string) ($_SERVER['FRONTEND_URL'] ?? $_ENV['FRONTEND_URL']), '#');
        $this->assertSame(1, preg_match('#href="'.$front.'/verify\?([^"]+)"#', (string) $mail->getHtmlBody(), $lien), 'Le mail ne contient pas de lien vers /verify du front');

        return html_entity_decode($lien[1]);
    }

    /**
     * Appel du front à l'ouverture du lien de vérification : POST /users/verify avec les paramètres du lien, sans corps.
     */
    protected function verifier(string $parametres): ResponseInterface
    {
        return $this->client()->request('POST', '/users/verify?'.$parametres);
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
