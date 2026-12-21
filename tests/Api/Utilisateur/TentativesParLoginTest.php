<?php

namespace App\Tests\Api\Utilisateur;

use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Tentatives de connexion : 50 échecs par heure sur un login, toutes adresses confondues, site, extension et profil ensemble')]
final class TentativesParLoginTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mot de passe actuel';
    private const NOUVELLE_IP = '192.0.2.200';

    private function compte(string $login = 'lecteur'): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => $login, 'email' => $login.'@dramatoons.test']);
    }

    private function poste(string $ip): Client
    {
        return static::createClient([], ['headers' => ['Accept' => 'application/json', 'REMOTE_ADDR' => $ip]]);
    }

    private function site(string $login, string $motDePasse, string $ip = self::NOUVELLE_IP, ?Client $poste = null): ResponseInterface
    {
        return ($poste ?? $this->poste($ip))->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function extension(string $login, string $motDePasse, string $ip = self::NOUVELLE_IP): ResponseInterface
    {
        return $this->poste($ip)->request('POST', '/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    /**
     * Des échecs répartis sur des adresses différentes, 5 au plus par adresse (sous la limite d'un login depuis une
     * adresse), une adresse sur deux par le site et l'autre par l'extension. `$serie` donne d'autres adresses.
     */
    private function echecsDepuisPlusieursAdresses(int $nombre, string $login, int $serie = 0): void
    {
        for ($i = 0; $i < $nombre; ++$i) {
            $adresse = intdiv($i, 5);
            $ip = '198.51.'.(100 + $serie).'.'.($adresse + 1);
            $reponse = 0 === $adresse % 2 ? $this->site($login, 'faux', $ip) : $this->extension($login, 'faux', $ip);
            $this->assertSame(401, $reponse->getStatusCode(), 'Échec n° '.($i + 1));
        }
    }

    private function assertBloqueUneHeure(ResponseInterface $reponse): void
    {
        $this->assertSame(429, $reponse->getStatusCode());
        $this->assertSame(429, $reponse->toArray(false)['code']);
        $this->assertArrayNotHasKey('token', $reponse->toArray(false));
        // Fenêtre glissante : la fin de l'heure en cours, plus le temps qu'un échec en sorte (1/50 d'heure), en minutes entières
        $attente = (int) ($reponse->getHeaders(false)['retry-after'][0] ?? 0);
        $this->assertGreaterThanOrEqual(3600, $attente);
        $this->assertLessThanOrEqual(3720, $attente);
    }

    #[TestDox('50 échecs depuis 10 adresses, sur le site et dans l’extension : le login est bloqué depuis une nouvelle adresse, même avec le bon mot de passe, pour environ une heure')]
    public function testBlocageDuLogin(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
        $this->assertBloqueUneHeure($this->extension('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('49 échecs depuis plusieurs adresses ne bloquent pas : la connexion passe au 50e essai')]
    public function testSeuil(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(49, 'lecteur');

        $this->assertSame(200, $this->site('lecteur', self::MOT_DE_PASSE)->getStatusCode());
    }

    #[TestDox('Le blocage ne vise que ce login : un autre login se connecte depuis les mêmes adresses')]
    public function testAutreLoginNonBloque(): void
    {
        $this->compte();
        $this->compte('autre');
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');

        $this->assertSame(200, $this->site('autre', self::MOT_DE_PASSE, '198.51.100.1')->getStatusCode());
        $this->assertSame(200, $this->extension('autre', self::MOT_DE_PASSE, '198.51.100.6')->getStatusCode());
    }

    #[TestDox('Les écritures d’un login en majuscules, avec des accents ou des espaces autour comptent pour ce login')]
    public function testEcrituresDuLogin(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(20, 'LECTEUR');
        $this->echecsDepuisPlusieursAdresses(15, ' Lecteur ', 1);
        $this->echecsDepuisPlusieursAdresses(15, 'LÉCTÈUR', 2);

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Une connexion réussie remet le compteur du login à zéro, dans l’extension comme sur le site : 45 échecs, une connexion, puis 45 échecs ne bloquent pas')]
    public function testConnexionReussieRemetAZero(): void
    {
        $this->compte();

        $this->echecsDepuisPlusieursAdresses(45, 'lecteur');
        $this->assertSame(200, $this->extension('lecteur', self::MOT_DE_PASSE)->getStatusCode());
        $this->echecsDepuisPlusieursAdresses(45, 'lecteur', 1);
        $this->assertSame(200, $this->site('lecteur', self::MOT_DE_PASSE, '192.0.2.201')->getStatusCode());
        $this->echecsDepuisPlusieursAdresses(45, 'lecteur', 2);

        $this->assertSame(200, $this->extension('lecteur', self::MOT_DE_PASSE, '192.0.2.202')->getStatusCode());
    }

    #[TestDox('Un bon mot de passe actuel dans le profil remet le compteur du login à zéro : 45 échecs, un changement réussi, puis 45 échecs ne bloquent pas')]
    public function testMotDePasseActuelJusteRemetAZero(): void
    {
        $compte = $this->compte();
        $this->echecsDepuisPlusieursAdresses(45, 'lecteur');

        $this->assertSame(200, $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE])->getStatusCode());
        $this->echecsDepuisPlusieursAdresses(45, 'lecteur', 1);

        $this->assertSame(200, $this->site('lecteur', self::MOT_DE_PASSE)->getStatusCode());
    }

    #[TestDox('Sur le site, un essai refusé pendant un blocage par adresse compte dans la limite du login : 5 échecs, 10 essais refusés, puis 35 échecs bloquent')]
    public function testEssaisRefusesDuSiteComptent(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(5, 'lecteur', 3);
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame(429, $this->site('lecteur', 'faux', '198.51.103.1')->getStatusCode());
        }
        $this->echecsDepuisPlusieursAdresses(35, 'lecteur');

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Dans l’extension aussi, un essai refusé pendant un blocage par adresse compte dans la limite du login : 5 échecs, 10 essais refusés, puis 35 échecs bloquent')]
    public function testEssaisRefusesDeLExtensionComptent(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(5, 'lecteur', 3);
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame(429, $this->extension('lecteur', 'faux', '198.51.103.1')->getStatusCode());
        }
        $this->echecsDepuisPlusieursAdresses(35, 'lecteur');

        $this->assertBloqueUneHeure($this->extension('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Dans le profil aussi, un essai refusé pendant un blocage par adresse compte dans la limite du login : 5 mots de passe actuels faux, 10 essais refusés, puis 35 échecs de connexion bloquent')]
    public function testEssaisRefusesDuProfilComptent(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(422, $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => 'faux'])->getStatusCode());
        }
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame(429, $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE])->getStatusCode());
        }
        $this->echecsDepuisPlusieursAdresses(35, 'lecteur');

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Un login inconnu est bloqué de la même façon, avec la même réponse qu’un compte existant')]
    public function testLoginInconnu(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');
        $this->echecsDepuisPlusieursAdresses(50, 'inconnu', 1);

        $existant = $this->site('lecteur', self::MOT_DE_PASSE);
        $inconnu = $this->site('inconnu', self::MOT_DE_PASSE, '192.0.2.201');

        $this->assertBloqueUneHeure($inconnu);
        $this->assertSame($existant->toArray(false), $inconnu->toArray(false));
    }

    #[TestDox('Un nouveau mot de passe choisi par le lien de mot de passe oublié débloque le login : la connexion passe aussitôt')]
    public function testNouveauMotDePasseDebloque(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');
        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));

        $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');
        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe tout neuf'])->getStatusCode());

        $this->assertSame(200, $this->site('lecteur', 'nouveau mot de passe tout neuf')->getStatusCode());
    }

    #[TestDox('Le mot de passe oublié d’un autre compte ne débloque pas ce login')]
    public function testNouveauMotDePasseDUnAutreCompte(): void
    {
        $this->compte();
        $this->compte('autre');
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');

        $this->post(null, '/users/forgot-password', ['email' => 'autre@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'autre@dramatoons.test');
        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe tout neuf'])->getStatusCode());

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Les mots de passe actuels faux du profil et de la suppression du compte comptent : 45 échecs de connexion et 5 dans le profil bloquent la connexion')]
    public function testProfilCompte(): void
    {
        $compte = $this->compte();
        $this->echecsDepuisPlusieursAdresses(45, 'lecteur');

        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame(422, $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => 'faux'])->getStatusCode());
        }
        for ($i = 0; $i < 2; ++$i) {
            $this->assertSame(422, $this->post($compte, '/users/'.$compte->getId().'/suppression', ['currentPassword' => 'faux'])->getStatusCode());
        }

        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));
    }

    #[TestDox('Login bloqué : le profil et la suppression du compte refusent le bon mot de passe actuel (429, environ une heure d’attente), et rien ne change')]
    public function testProfilBloque(): void
    {
        $compte = $this->compte();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');

        foreach ([
            $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]),
            $this->post($compte, '/users/'.$compte->getId().'/suppression', ['currentPassword' => self::MOT_DE_PASSE]),
        ] as $reponse) {
            $this->assertSame(429, $reponse->getStatusCode());
            $this->assertSame('Trop de tentatives. Réessayez plus tard.', $reponse->toArray(false)['detail'] ?? null);
            $attente = (int) ($reponse->getHeaders(false)['retry-after'][0] ?? 0);
            $this->assertGreaterThan(3500, $attente);
            $this->assertLessThanOrEqual(3720, $attente);
        }

        static::ensureKernelShutdown();
        $relu = static::getContainer()->get('doctrine')->getRepository(User::class)->find($compte->getId());
        $this->assertSame('lecteur@dramatoons.test', $relu?->getEmail());
    }

    #[TestDox('Login bloqué : la session du site et l’extension déjà connectées continuent, renouvellement du jeton compris')]
    public function testSessionsOuvertesNonBloquees(): void
    {
        $this->compte();
        $navigateur = $this->poste(self::NOUVELLE_IP);
        $this->assertSame(200, $this->site('lecteur', self::MOT_DE_PASSE, poste: $navigateur)->getStatusCode());
        $extension = $this->extension('lecteur', self::MOT_DE_PASSE)->toArray();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');
        $this->assertBloqueUneHeure($this->site('lecteur', self::MOT_DE_PASSE));

        $navigateur->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $navigateur->request('GET', '/me')->getStatusCode());
        $this->assertSame(200, $this->poste(self::NOUVELLE_IP)->request('GET', '/me', ['auth_bearer' => $extension['token']])->getStatusCode());
        $renouvellement = $this->poste(self::NOUVELLE_IP)->request('POST', '/token/refresh', ['json' => ['refresh_token' => $extension['refresh_token']]]);
        $this->assertSame(200, $renouvellement->getStatusCode());
    }

    #[TestDox('Le site, sur un autre sous-domaine que l’API, peut lire l’attente d’un refus (Retry-After exposé par CORS)')]
    public function testAttenteLisibleParLeSite(): void
    {
        $this->compte();
        $this->echecsDepuisPlusieursAdresses(50, 'lecteur');

        $reponse = $this->poste(self::NOUVELLE_IP)->request('POST', '/session/login', [
            'json' => ['login' => 'lecteur', 'password' => self::MOT_DE_PASSE],
            'headers' => ['Origin' => 'http://localhost:5173'],
        ]);

        $this->assertSame(429, $reponse->getStatusCode());
        $exposes = array_map('trim', explode(',', strtolower($reponse->getHeaders(false)['access-control-expose-headers'][0] ?? '')));
        $this->assertContains('retry-after', $exposes);
    }
}
