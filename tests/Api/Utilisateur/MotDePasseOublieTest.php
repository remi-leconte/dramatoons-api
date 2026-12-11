<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\ResetPasswordRequest;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

#[TestDox('Mot de passe oublié : lien valable 1 h (POST /users/forgot-password et /users/reset-password)')]
final class MotDePasseOublieTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private function demanderLien(string $email): string
    {
        $this->post(null, '/users/forgot-password', ['email' => $email]);
        $this->assertResponseIsSuccessful();

        return $this->jetonDuMail('/reset-password', $email);
    }

    #[TestDox('L’utilisateur saisit son email et reçoit un lien valable 1 h, dans un mail qui le salue par son login et l’avertit s’il n’a rien demandé')]
    public function testDemandeDeLien(): void
    {
        $utilisateur = UserFactory::createOne(['login' => 'lecteur']);

        $this->demanderLien($utilisateur->getEmail());
        $mail = $this->getMailerMessage();
        $this->assertEmailHtmlBodyContains($mail, 'Bonjour lecteur,');
        $this->assertEmailHtmlBodyContains($mail, 'Si vous n\'avez pas demandé à changer votre mot de passe, ignorez cet email.');

        $demande = static::getContainer()->get('doctrine')->getRepository(ResetPasswordRequest::class)->findOneBy(['user' => $utilisateur->getId()]);
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+1 hour'))->getTimestamp(), $demande->getExpiresAt()->getTimestamp(), 60);
    }

    #[TestDox('Un email inconnu n’est pas signalé : même réponse que pour un email connu, et aucun email envoyé')]
    public function testEmailInconnu(): void
    {
        $connu = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => UserFactory::createOne()->getEmail()]));
        $this->assertEmailCount(1);

        $inconnu = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => 'inconnu@dramatoons.test']));
        $this->assertEmailCount(0);

        $this->assertResponseIsSuccessful();
        $this->assertSame($connu, $inconnu);
    }

    #[TestDox('Le lien permet de choisir un nouveau mot de passe, qui sert ensuite à se connecter ; le lien ne sert qu’une fois')]
    public function testNouveauMotDePasse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau']);
        $this->assertResponseIsSuccessful();

        $this->connexion($utilisateur->getLogin(), 'nouveau');
        $this->assertResponseIsSuccessful();
        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseStatusCodeSame(401);

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'encore1']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Le nouveau mot de passe doit faire au moins 6 caractères : 422 pour 5')]
    public function testMotDePasseTropCourt(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => '12345']);
        $this->assertResponseStatusCodeSame(422);

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => '123456']);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Un lien expiré est refusé : 400, le mot de passe ne change pas')]
    public function testLienExpire(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $horloge = self::mockTime();
        $jeton = $this->demanderLien($utilisateur->getEmail());
        $horloge->modify('+61 minutes');

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau']);
        $this->assertResponseStatusCodeSame(400);

        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Le lien de mot de passe oublié et celui de vérification de l’email sont indépendants')]
    public function testLiensIndependants(): void
    {
        // Lien de vérification puis lien de mot de passe oublié
        $premier = UserFactory::createOne(['verified' => false]);
        $this->post(null, '/users/resend-verification', ['email' => $premier->getEmail()]);
        $verification = $this->lienDeVerification($premier->getEmail());
        $reinitialisation = $this->demanderLien($premier->getEmail());

        parse_str($verification, $parametres);
        $this->post(null, '/users/reset-password', ['token' => $parametres['token'], 'password' => 'pirate']);
        $this->assertResponseStatusCodeSame(404, 'Un lien de vérification ne change pas le mot de passe');
        $this->verifier(http_build_query(['id' => $premier->getId(), 'token' => $reinitialisation]));
        $this->assertResponseStatusCodeSame(404, 'Un lien de mot de passe oublié ne vérifie pas l’email');
        $this->verifier($verification);
        $this->assertResponseIsSuccessful('Demander un lien de mot de passe oublié n’invalide pas le lien de vérification');

        // Lien de mot de passe oublié puis lien de vérification
        $second = UserFactory::createOne(['verified' => false]);
        $reinitialisation = $this->demanderLien($second->getEmail());
        $this->post(null, '/users/resend-verification', ['email' => $second->getEmail()]);
        $this->lienDeVerification($second->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $reinitialisation, 'password' => 'nouveau']);
        $this->assertResponseIsSuccessful('Redemander un lien de vérification n’invalide pas le lien de mot de passe oublié');
    }

    #[TestDox('Un lien inconnu est refusé : 404')]
    public function testLienInconnu(): void
    {
        $this->post(null, '/users/reset-password', ['token' => 'inconnu', 'password' => 'nouveau']);

        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Une seule demande de lien toutes les 20 minutes par compte : avant, même réponse et aucun email')]
    public function testDemandesTropRapprochees(): void
    {
        $email = UserFactory::createOne()->getEmail();
        $horloge = self::mockTime();
        $premiere = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => $email]));
        $this->assertEmailCount(1);

        $horloge->modify('+19 minutes');
        $seconde = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => $email]));
        $this->assertResponseIsSuccessful();
        $this->assertEmailCount(0);
        $this->assertSame($premiere, $seconde);

        $horloge->modify('+1 minute');
        $this->demanderLien($email);
    }

    #[TestDox('Choisir un nouveau mot de passe rend inutilisables tous les liens déjà envoyés')]
    public function testNouveauMotDePasseInvalideLesAutresLiens(): void
    {
        $utilisateur = UserFactory::createOne();
        $horloge = self::mockTime();
        $premier = $this->demanderLien($utilisateur->getEmail());
        $horloge->modify('+20 minutes');
        $second = $this->demanderLien($utilisateur->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $second, 'password' => 'nouveau']);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $premier, 'password' => 'encore1']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Un compte avec une demande de lien en cours peut être supprimé')]
    public function testSuppressionDuCompteAvecDemandeEnCours(): void
    {
        $utilisateur = UserFactory::createOne();
        $this->demanderLien($utilisateur->getEmail());

        $this->client($utilisateur)->request('DELETE', '/users/'.$utilisateur->getId());

        $this->assertResponseStatusCodeSame(204);
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function modificationsDuCompte(): iterable
    {
        yield 'le titulaire change son email' => [false, ['email' => 'nouvelle@dramatoons.test']];
        yield 'le titulaire change son mot de passe' => [false, ['plainPassword' => 'change']];
        yield 'un administrateur change l’email' => [true, ['email' => 'nouvelle@dramatoons.test']];
    }

    /**
     * @param array<string, string> $modification
     */
    #[DataProvider('modificationsDuCompte')]
    #[TestDox('Quand $_dataName, les liens de mot de passe oublié déjà envoyés deviennent inutilisables : 404')]
    public function testModificationDuCompteInvalideLesLiens(bool $parUnAdministrateur, array $modification): void
    {
        $utilisateur = UserFactory::createOne();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->patch($parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $utilisateur, '/users/'.$utilisateur->getId(), $modification);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Un changement de login seul garde valables les liens de mot de passe oublié')]
    public function testChangementDeLoginGardeLesLiens(): void
    {
        $utilisateur = UserFactory::createOne();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login']);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau']);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('La demande de lien et le choix du nouveau mot de passe répondent 204, sans contenu')]
    public function testReponsesSansContenu(): void
    {
        $utilisateur = UserFactory::createOne();

        $reponse = $this->post(null, '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('', $reponse->getContent());

        $reponse = $this->post(null, '/users/reset-password', ['token' => $this->jetonDuMail('/reset-password', $utilisateur->getEmail()), 'password' => 'nouveau']);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('', $reponse->getContent());
    }

    #[TestDox('Une demande de lien sans email valide est refusée : 422 sur email, et aucun email envoyé')]
    public function testDemandeEmailInvalide(): void
    {
        foreach (['', 'pas-un-email'] as $email) {
            $reponse = $this->post(null, '/users/forgot-password', ['email' => $email]);

            $this->assertResponseStatusCodeSame(422);
            $this->assertSame(['email'], array_column($reponse->toArray(false)['violations'], 'propertyPath'));
            $this->assertEmailCount(0);
        }
    }

    #[TestDox('Un nouveau mot de passe sans jeton est refusé : 422 sur token, et l’ancien reste valable')]
    public function testNouveauMotDePasseSansJeton(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        foreach ([['password' => 'nouveau'], ['token' => '', 'password' => 'nouveau']] as $donnees) {
            $reponse = $this->post(null, '/users/reset-password', $donnees);

            $this->assertResponseStatusCodeSame(422);
            $this->assertSame(['token'], array_column($reponse->toArray(false)['violations'], 'propertyPath'));
        }

        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
    }
}
