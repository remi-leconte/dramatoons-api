<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\ResetPasswordRequest;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\ServeurMailsSimule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

#[TestDox('Mot de passe oublié : lien valable 1 h (POST /users/forgot-password, /users/reset-password et /users/reset-password/verification)')]
final class MotDePasseOublieTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private function demanderLien(string $email): string
    {
        $this->rechargerLimiteDuMotDePasseOublie();
        $this->post(null, '/users/forgot-password', ['email' => $email]);
        $this->assertResponseIsSuccessful();

        return $this->jetonDuMail('/reset-password', $email);
    }

    #[TestDox('L’utilisateur saisit son email et reçoit un lien valable 1 h, dans un mail qui le salue par son login et l’avertit s’il n’a rien demandé')]
    public function testDemandeDeLien(): void
    {
        $utilisateur = UserFactory::createOne(['login' => 'lecteur']);

        $this->demanderLien($utilisateur->getEmail());
        $mail = $this->mailEnvoye();
        $this->assertEmailHtmlBodyContains($mail, 'Bonjour lecteur,');
        $this->assertEmailHtmlBodyContains($mail, 'Si vous n\'avez pas demandé à changer votre mot de passe, ignorez cet email.');

        $demande = static::getContainer()->get('doctrine')->getRepository(ResetPasswordRequest::class)->findOneBy(['user' => $utilisateur->getId()]);
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+1 hour'))->getTimestamp(), $demande->getExpiresAt()->getTimestamp(), 60);
    }

    #[TestDox('Un email inconnu n’est pas signalé : même réponse que pour un email connu, et aucun email envoyé')]
    public function testEmailInconnu(): void
    {
        $connu = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => UserFactory::createOne()->getEmail()]));
        $this->assertCount(1, $this->mailsEnvoyes());

        $this->rechargerLimiteDuMotDePasseOublie();
        $inconnu = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => 'inconnu@dramatoons.test']));
        $this->assertCount(0, $this->mailsEnvoyes());

        $this->assertResponseIsSuccessful();
        $this->assertSame($connu, $inconnu);
    }

    #[TestDox('Le lien permet de choisir un nouveau mot de passe, qui sert ensuite à se connecter ; le lien ne sert qu’une fois')]
    public function testNouveauMotDePasse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful();

        $this->connexion($utilisateur->getLogin(), 'nouveau mot de passe');
        $this->assertResponseIsSuccessful();
        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseStatusCodeSame(401);

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'encore un autre mot de passe']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Un lien expiré est refusé : 400, le mot de passe ne change pas')]
    public function testLienExpire(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $horloge = self::mockTime();
        $jeton = $this->demanderLien($utilisateur->getEmail());
        $horloge->modify('+61 minutes');

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseStatusCodeSame(400);

        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Vérifier un lien valable répond 204, sans contenu, autant de fois qu’on l’ouvre, et ne l’use pas')]
    public function testVerificationDUnLienValable(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        foreach (['ouverture', 'rechargement'] as $essai) {
            $reponse = $this->post(null, '/users/reset-password/verification', ['token' => $jeton]);
            $this->assertResponseStatusCodeSame(204, $essai);
            $this->assertSame('', $reponse->getContent());
        }

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful();
        $this->connexion($utilisateur->getLogin(), 'nouveau mot de passe');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Vérifier un lien expiré est refusé : 400')]
    public function testVerificationDUnLienExpire(): void
    {
        $utilisateur = UserFactory::createOne();
        $horloge = self::mockTime();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $horloge->modify('+59 minutes');
        $this->post(null, '/users/reset-password/verification', ['token' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $horloge->modify('+2 minutes');
        $this->post(null, '/users/reset-password/verification', ['token' => $jeton]);
        $this->assertResponseStatusCodeSame(400);
    }

    #[TestDox('Vérifier un lien déjà utilisé, ou rendu inutilisable par un autre, est refusé : 400')]
    public function testVerificationDUnLienDejaUtilise(): void
    {
        $utilisateur = UserFactory::createOne();
        $horloge = self::mockTime();
        $premier = $this->demanderLien($utilisateur->getEmail());
        $horloge->modify('+20 minutes');
        $second = $this->demanderLien($utilisateur->getEmail());
        $this->post(null, '/users/reset-password', ['token' => $second, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful();

        foreach ([$premier, $second] as $jeton) {
            $this->post(null, '/users/reset-password/verification', ['token' => $jeton]);
            $this->assertResponseStatusCodeSame(400);
        }
    }

    #[TestDox('Vérifier un lien inconnu est refusé : 400 ; sans jeton (absent ou vide) : 422 sur token')]
    public function testVerificationDUnLienInconnuOuSansJeton(): void
    {
        foreach (['inconnu', str_repeat('a', 40)] as $jeton) {
            $this->post(null, '/users/reset-password/verification', ['token' => $jeton]);
            $this->assertResponseStatusCodeSame(400);
        }

        foreach ([[], ['token' => '']] as $donnees) {
            $reponse = $this->post(null, '/users/reset-password/verification', $donnees);
            $this->assertResponseStatusCodeSame(422);
            $this->assertSame(['token'], array_column($reponse->toArray(false)['violations'], 'propertyPath'));
        }
    }

    #[TestDox('Le lien de mot de passe oublié et celui de vérification de l’email sont indépendants')]
    public function testLiensIndependants(): void
    {
        // Lien de vérification puis lien de mot de passe oublié
        $premier = UserFactory::createOne(['pendingEmail' => 'attente-1@dramatoons.test']);
        $this->renvoyerLien($premier);
        $verification = $this->lienDeVerification('attente-1@dramatoons.test');
        $reinitialisation = $this->demanderLien($premier->getEmail());

        parse_str($verification, $parametres);
        $this->post(null, '/users/reset-password', ['token' => $parametres['token'], 'password' => 'mot de passe du pirate']);
        $this->assertResponseStatusCodeSame(404, 'Un lien de vérification ne change pas le mot de passe');
        $this->verifier(http_build_query(['id' => $premier->getId(), 'token' => $reinitialisation]));
        $this->assertResponseStatusCodeSame(404, 'Un lien de mot de passe oublié ne vérifie pas l’email');
        $this->verifier($verification);
        $this->assertResponseIsSuccessful('Demander un lien de mot de passe oublié n’invalide pas le lien de vérification');

        // Lien de mot de passe oublié puis lien de vérification
        $second = UserFactory::createOne(['pendingEmail' => 'attente-2@dramatoons.test']);
        $reinitialisation = $this->demanderLien($second->getEmail());
        $this->renvoyerLien($second);
        $this->lienDeVerification('attente-2@dramatoons.test');

        $this->post(null, '/users/reset-password', ['token' => $reinitialisation, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful('Redemander un lien de vérification n’invalide pas le lien de mot de passe oublié');
    }

    #[TestDox('Un lien inconnu est refusé : 404')]
    public function testLienInconnu(): void
    {
        $this->post(null, '/users/reset-password', ['token' => 'inconnu', 'password' => 'nouveau mot de passe']);

        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Une seule demande de lien toutes les 20 minutes par compte : avant, même réponse et aucun email')]
    public function testDemandesTropRapprochees(): void
    {
        $email = UserFactory::createOne()->getEmail();
        $horloge = self::mockTime();
        $premiere = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => $email]));
        $this->assertCount(1, $this->mailsEnvoyes());

        $horloge->modify('+19 minutes');
        $this->rechargerLimiteDuMotDePasseOublie();
        $seconde = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => $email]));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());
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

        $this->post(null, '/users/reset-password', ['token' => $second, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $premier, 'password' => 'encore un autre mot de passe']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Un compte avec une demande de lien en cours peut être supprimé')]
    public function testSuppressionDuCompteAvecDemandeEnCours(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->demanderLien($utilisateur->getEmail());

        $this->post($utilisateur, '/users/'.$utilisateur->getId().'/suppression', ['currentPassword' => 'secret']);

        $this->assertResponseStatusCodeSame(204);
    }

    /**
     * @return iterable<string, array{bool, array<string, ?string>}>
     */
    public static function modificationsDuCompte(): iterable
    {
        yield 'le titulaire retire son email' => [false, ['email' => null, 'currentPassword' => 'secret']];
        yield 'le titulaire change son mot de passe' => [false, ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret']];
        yield 'un administrateur retire l’email' => [true, ['email' => null]];
    }

    /**
     * @param array<string, ?string> $modification
     */
    #[DataProvider('modificationsDuCompte')]
    #[TestDox('Quand $_dataName, les liens de mot de passe oublié déjà envoyés deviennent inutilisables : 404')]
    public function testModificationDuCompteInvalideLesLiens(bool $parUnAdministrateur, array $modification): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->patch($parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $utilisateur, '/users/'.$utilisateur->getId(), $modification);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, mixed> $modification
     */
    #[DataProvider('changementsAvecEmail')]
    #[TestDox('Pendant une panne de l’envoi des mails, quand $_dataName, les liens de mot de passe oublié suivent la règle : un nouveau mot de passe les rend inutilisables (404), une nouvelle adresse les garde jusqu’à sa validation')]
    public function testPanneDesMailsInvalideLesLiens(bool $parUnAdministrateur, array $modification, bool $extensionCoupee): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());
        ServeurMailsSimule::panne();

        $this->patch($parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $utilisateur, '/users/'.$utilisateur->getId(), $parUnAdministrateur ? $modification : $modification + ['currentPassword' => 'secret']);
        $this->assertResponseIsSuccessful();
        $this->assertMailsGardesDeCote(self::mailsDuChangement($modification));

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'autre mot de passe']);
        $this->assertResponseStatusCodeSame(isset($modification['plainPassword']) ? 404 : 204);
    }

    #[TestDox('Un changement de login seul garde valables les liens de mot de passe oublié')]
    public function testChangementDeLoginGardeLesLiens(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $jeton = $this->demanderLien($utilisateur->getEmail());

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login', 'currentPassword' => 'secret']);
        $this->assertResponseIsSuccessful();

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('La demande de lien et le choix du nouveau mot de passe répondent 204, sans contenu')]
    public function testReponsesSansContenu(): void
    {
        $utilisateur = UserFactory::createOne();

        $reponse = $this->post(null, '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('', $reponse->getContent());

        $reponse = $this->post(null, '/users/reset-password', ['token' => $this->jetonDuMail('/reset-password', $utilisateur->getEmail()), 'password' => 'nouveau mot de passe']);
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
            $this->assertCount(0, $this->mailsEnvoyes());
        }
    }

    #[TestDox('Un nouveau mot de passe sans jeton est refusé : 422 sur token, et l’ancien reste valable')]
    public function testNouveauMotDePasseSansJeton(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        foreach ([['password' => 'nouveau mot de passe'], ['token' => '', 'password' => 'nouveau mot de passe']] as $donnees) {
            $reponse = $this->post(null, '/users/reset-password', $donnees);

            $this->assertResponseStatusCodeSame(422);
            $this->assertSame(['token'], array_column($reponse->toArray(false)['violations'], 'propertyPath'));
        }

        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
    }
}
