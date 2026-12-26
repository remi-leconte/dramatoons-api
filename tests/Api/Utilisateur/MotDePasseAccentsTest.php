<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Security\HacheurMotDePasse;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Lettres accentuées du mot de passe : tapées en un caractère ou suivies de leur accent, reconnues comme identiques')]
final class MotDePasseAccentsTest extends ApiTestCase
{
    // Toutes les lettres accentuées du français, pour vérifier chacune sous ses deux formes
    private const COMPOSE = "phrase àâäçéèêëîïôöùûüÿ ÀÂÄÇÉÈÊËÎÏÔÖÙÛÜŸ";

    private static function decompose(string $motDePasse): string
    {
        return (string) \Normalizer::normalize($motDePasse, \Normalizer::FORM_D);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formes(): iterable
    {
        yield 'choisi en un caractère, tapé suivi de l’accent' => [self::COMPOSE, self::decompose(self::COMPOSE)];
        yield 'choisi suivi de l’accent, tapé en un caractère' => [self::decompose(self::COMPOSE), self::COMPOSE];
    }

    private function natif(): PasswordHasherInterface
    {
        return static::getContainer()->get('security.password_hasher_factory')->getPasswordHasher('natif');
    }

    /**
     * Empreinte faite comme avant la normalisation : par le hacheur natif, avec le mot de passe tel que tapé. Pas
     * avecMotDePasse(), dont le bcrypt brut diffère de celui de Symfony au-delà de 72 octets.
     */
    private function empreinteAncienne(string $motDePasse): string
    {
        return $this->natif()->hash($motDePasse);
    }

    private function inscription(string $motDePasse): void
    {
        $reponse = $this->post(null, '/users', ['login' => 'lecteur', 'plainPassword' => $motDePasse]);
        $this->assertSame(201, $reponse->getStatusCode(), $reponse->getContent(false));
    }

    private function connexionSite(string $login, string $motDePasse): ResponseInterface
    {
        return $this->client()->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function empreinte(string $login): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne('SELECT password FROM user WHERE login = ?', [$login]);
    }

    #[DataProvider('formes')]
    #[TestDox('Connexion de l’extension et du site : $_dataName')]
    public function testConnexion(string $choisi, string $tape): void
    {
        $this->assertNotSame($choisi, $tape);
        $this->inscription($choisi);

        $this->assertSame(200, $this->connexion('lecteur', $tape)->getStatusCode(), 'Extension');
        $this->assertSame(200, $this->connexionSite('lecteur', $tape)->getStatusCode(), 'Site');
    }

    #[DataProvider('formesChoisies')]
    #[TestDox('Le mot de passe choisi $_dataName est enregistré sous la forme en un caractère')]
    public function testFormeEnregistree(string $choisi): void
    {
        $this->inscription($choisi);

        $empreinte = $this->empreinte('lecteur');
        $this->assertTrue($this->natif()->verify($empreinte, self::COMPOSE));
        $this->assertFalse($this->natif()->verify($empreinte, self::decompose(self::COMPOSE)));
    }

    #[DataProvider('formesChoisies')]
    #[TestDox('Le nouveau mot de passe choisi depuis le profil, $_dataName, est enregistré sous la forme en un caractère')]
    public function testFormeEnregistreeDepuisLeProfil(string $choisi): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $this->assertSame(200, $this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => $choisi, 'currentPassword' => 'secret'])->getStatusCode());

        $empreinte = $this->empreinte('lecteur');
        $this->assertTrue($this->natif()->verify($empreinte, self::COMPOSE));
        $this->assertFalse($this->natif()->verify($empreinte, self::decompose(self::COMPOSE)));
    }

    #[TestDox('Compte enregistré avant ce changement avec les accents tapés à part : il se connecte toujours en les tapant ainsi')]
    public function testAncienneEmpreinteDecomposee(): void
    {
        UserFactory::new()->create(['login' => 'ancien', 'password' => $this->empreinteAncienne(self::decompose(self::COMPOSE))]);

        $this->assertSame(200, $this->connexion('ancien', self::decompose(self::COMPOSE))->getStatusCode(), 'Extension');
        $this->assertSame(200, $this->connexionSite('ancien', self::decompose(self::COMPOSE))->getStatusCode(), 'Site');
    }

    #[TestDox('Compte enregistré avant ce changement avec les lettres en un caractère : il se connecte sous les deux formes')]
    public function testAncienneEmpreinteComposee(): void
    {
        UserFactory::new()->create(['login' => 'ancien', 'password' => $this->empreinteAncienne(self::COMPOSE)]);

        $this->assertSame(200, $this->connexion('ancien', self::COMPOSE)->getStatusCode());
        $this->assertSame(200, $this->connexion('ancien', self::decompose(self::COMPOSE))->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formesChoisies(): iterable
    {
        yield 'en un caractère' => [self::COMPOSE];
        yield 'suivi de l’accent' => [self::decompose(self::COMPOSE)];
    }

    #[DataProvider('formesChoisies')]
    #[TestDox('Une lettre accentuée et la même sans accent restent différentes : mot de passe choisi $_dataName, tapé sans accent, refusé')]
    public function testAccentCompte(string $choisi): void
    {
        $this->inscription($choisi);

        $sansAccent = (string) preg_replace('/\p{Mn}/u', '', self::decompose(self::COMPOSE));
        $this->assertSame(401, $this->connexion('lecteur', $sansAccent)->getStatusCode());
        $this->assertSame(401, $this->connexionSite('lecteur', $sansAccent)->getStatusCode());
    }

    #[TestDox('Mauvais mot de passe tapé avec ses accents à part : refusé à la connexion et comme mot de passe actuel du profil')]
    public function testMauvaisMotDePasseDecompose(): void
    {
        $utilisateur = UserFactory::new()->create(['login' => 'lecteur', 'password' => static::getContainer()->get(HacheurMotDePasse::class)->hash(self::COMPOSE)]);
        $faux = self::decompose(str_replace('é', 'è', self::COMPOSE));
        $this->assertNotSame(HacheurMotDePasse::normaliser($faux), $faux, 'Le second essai, tel que tapé, a bien lieu');

        $this->assertSame(401, $this->connexion('lecteur', $faux)->getStatusCode(), 'Extension');
        $this->assertSame(401, $this->connexionSite('lecteur', $faux)->getStatusCode(), 'Site');
        $reponse = $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login', 'currentPassword' => $faux]);
        $this->assertSame(422, $reponse->getStatusCode(), 'Profil');
    }

    #[TestDox('Mot de passe sans accent : connexion inchangée, un mauvais mot de passe toujours refusé')]
    public function testSansAccent(): void
    {
        UserFactory::new()->avecMotDePasse('phrase sans aucun accent')->create(['login' => 'lecteur']);

        $this->assertSame(200, $this->connexion('lecteur', 'phrase sans aucun accent')->getStatusCode());
        $this->assertSame(401, $this->connexion('lecteur', 'phrase sans aucun accenT')->getStatusCode());
    }

    private function assertMotDePasseActuelAccepte(User $utilisateur, string $tape): void
    {
        $reponse = $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login', 'currentPassword' => $tape]);

        $this->assertSame(200, $reponse->getStatusCode(), $reponse->getContent(false));
    }

    #[DataProvider('formes')]
    #[TestDox('Mot de passe actuel demandé par le profil, accepté : $_dataName')]
    public function testMotDePasseActuel(string $choisi, string $tape): void
    {
        $utilisateur = UserFactory::new()->create(['login' => 'lecteur', 'password' => static::getContainer()->get(HacheurMotDePasse::class)->hash($choisi)]);

        $this->assertMotDePasseActuelAccepte($utilisateur, $tape);
    }

    #[TestDox('Mot de passe actuel demandé par le profil, enregistré avant ce changement avec les accents tapés à part : accepté tapé de même')]
    public function testMotDePasseActuelAncienneEmpreinte(): void
    {
        $utilisateur = UserFactory::new()->create(['login' => 'lecteur', 'password' => $this->empreinteAncienne(self::decompose(self::COMPOSE))]);

        $this->assertMotDePasseActuelAccepte($utilisateur, self::decompose(self::COMPOSE));
    }

    #[TestDox('Un mot de passe qui n’est pas du texte valide est refusé, sans erreur du site')]
    public function testTexteInvalide(): void
    {
        $this->assertSame("\xFF", HacheurMotDePasse::normaliser("\xFF"));

        $hacheur = static::getContainer()->get(HacheurMotDePasse::class);
        $this->assertFalse($hacheur->verify($hacheur->hash(self::COMPOSE), "\xFF"));
    }
}
