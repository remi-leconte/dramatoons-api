<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\ServeurMailsSimule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

#[TestDox('Emails d’alerte après un nouveau mot de passe ou un changement de login')]
final class AlertesChangementTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private function compte(?string $email = 'lecteur@dramatoons.test'): User
    {
        return UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => $email]);
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function modifierSonCompte(User $compte, array $donnees): void
    {
        $this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => 'secret']);
        $this->assertResponseIsSuccessful();
    }

    private function heureDeParis(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y à H:i');
    }

    private function assertAlerteSansMotDePasse(Email $alerte, string $motDePasse): void
    {
        $this->assertEmailHtmlBodyNotContains($alerte, $motDePasse);
        $this->assertEmailHtmlBodyNotContains($alerte, 'secret');
    }

    #[TestDox('Un nouveau mot de passe choisi depuis le profil envoie l’alerte à l’email du compte, avec la date et l’heure du changement à l’heure de Paris, même si l’email part plus tard, sans le mot de passe, avec le conseil du mot de passe oublié')]
    public function testMotDePasseDepuisLeProfil(): void
    {
        $compte = $this->compte();
        $horloge = self::mockTime();
        $changement = $horloge->now();

        $this->modifierSonCompte($compte, ['plainPassword' => 'phrase de lecture inédite']);
        $horloge->modify('+10 minutes');

        $alerte = $this->mailEnvoye();
        $this->assertEmailAddressContains($alerte, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($alerte, 'Votre mot de passe a été modifié');
        $this->assertEmailHtmlBodyContains($alerte, 'Bonjour lecteur,');
        $this->assertEmailHtmlBodyContains($alerte, 'le '.$this->heureDeParis($changement).' (heure de Paris)');
        $this->assertEmailHtmlBodyContains($alerte, 'Si ce n\'est pas vous, choisissez tout de suite un nouveau mot de passe par le lien « Mot de passe oublié »');
        $this->assertAlerteSansMotDePasse($alerte, 'phrase de lecture inédite');
    }

    #[TestDox('Un nouveau mot de passe choisi par le lien de mot de passe oublié envoie la même alerte, avec la date et l’heure du changement')]
    public function testMotDePasseParLeLien(): void
    {
        $this->compte();
        $horloge = self::mockTime();
        $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');
        $horloge->modify('+5 minutes');
        $changement = $horloge->now();

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'phrase de lecture inédite']);
        $this->assertResponseStatusCodeSame(204);

        $alerte = $this->mailEnvoye();
        $this->assertEmailAddressContains($alerte, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($alerte, 'Votre mot de passe a été modifié');
        $this->assertEmailHtmlBodyContains($alerte, 'le '.$this->heureDeParis($changement).' (heure de Paris)');
        $this->assertEmailHtmlBodyContains($alerte, '« Mot de passe oublié »');
        $this->assertAlerteSansMotDePasse($alerte, 'phrase de lecture inédite');
    }

    #[TestDox('Un changement de login depuis le profil envoie l’alerte à l’email du compte, avec le nouveau login, la date et l’heure, et le conseil du mot de passe oublié')]
    public function testLoginDepuisLeProfil(): void
    {
        $compte = $this->compte();
        $horloge = self::mockTime();

        $this->modifierSonCompte($compte, ['login' => 'nouveau-login']);

        $alerte = $this->mailEnvoye();
        $this->assertEmailAddressContains($alerte, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($alerte, 'Votre nom d\'utilisateur a été modifié');
        $this->assertEmailHtmlBodyContains($alerte, 'Votre nouveau nom d\'utilisateur est nouveau-login');
        $this->assertEmailHtmlBodyContains($alerte, 'le '.$this->heureDeParis($horloge->now()).' (heure de Paris)');
        $this->assertEmailHtmlBodyContains($alerte, 'Si ce n\'est pas vous, choisissez tout de suite un nouveau mot de passe par le lien « Mot de passe oublié »');
        $this->assertEmailHtmlBodyNotContains($alerte, 'administrateur');
        $this->assertAlerteSansMotDePasse($alerte, 'secret');
    }

    #[TestDox('Un changement de login par un administrateur envoie l’alerte au lecteur, qui dit que c’est un administrateur et donne le nouveau login, avec la date et l’heure, sans le conseil du mot de passe oublié')]
    public function testLoginParUnAdministrateur(): void
    {
        $compte = $this->compte();
        $horloge = self::mockTime();

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['login' => 'nouveau-login']);
        $this->assertResponseIsSuccessful();

        $alerte = $this->mailEnvoye();
        $this->assertEmailAddressContains($alerte, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($alerte, 'Votre nom d\'utilisateur a été modifié');
        $this->assertEmailHtmlBodyContains($alerte, 'Un administrateur a modifié le nom d\'utilisateur de votre compte Dramatoons le '.$this->heureDeParis($horloge->now()).' (heure de Paris)');
        $this->assertEmailHtmlBodyContains($alerte, 'Votre nouveau nom d\'utilisateur est nouveau-login : utilisez-le pour vous connecter.');
        $this->assertEmailHtmlBodyNotContains($alerte, 'Mot de passe oublié');
        $this->assertAlerteSansMotDePasse($alerte, 'secret');
    }

    #[TestDox('Un administrateur qui change son propre login depuis son profil reçoit l’alerte du lecteur, sans la mention d’un administrateur')]
    public function testAdministrateurChangeSonPropreLogin(): void
    {
        $administrateur = UserFactory::new()->administrateur()->avecMotDePasse('secret')->create(['email' => 'admin@dramatoons.test']);

        $this->modifierSonCompte($administrateur, ['login' => 'nouveau-login']);

        $alerte = $this->mailEnvoye();
        $this->assertEmailAddressContains($alerte, 'To', 'admin@dramatoons.test');
        $this->assertEmailHtmlBodyContains($alerte, 'Le nom d\'utilisateur de votre compte Dramatoons a été modifié');
        $this->assertEmailHtmlBodyNotContains($alerte, 'Un administrateur a modifié');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function liensRefuses(): iterable
    {
        yield 'lien expiré' => ['expire', 400];
        yield 'lien inconnu' => ['inconnu', 404];
        yield 'mot de passe trop court' => ['court', 422];
    }

    #[DataProvider('liensRefuses')]
    #[TestDox('Un nouveau mot de passe refusé par le lien de mot de passe oublié ($_dataName) n’envoie aucune alerte')]
    public function testLienRefuse(string $cas, int $code): void
    {
        $this->compte();
        $horloge = self::mockTime();
        $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');
        if ('expire' === $cas) {
            $horloge->modify('+61 minutes');
        }

        $this->post(null, '/users/reset-password', [
            'token' => 'inconnu' === $cas ? 'jetoninconnu' : $jeton,
            'password' => 'court' === $cas ? 'court' : 'phrase de lecture inédite',
        ]);

        $this->assertResponseStatusCodeSame($code);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Un nouveau mot de passe et un nouveau login enregistrés ensemble envoient deux alertes, une par changement')]
    public function testChangementGroupe(): void
    {
        $compte = $this->compte();

        $this->modifierSonCompte($compte, ['plainPassword' => 'phrase de lecture inédite', 'login' => 'nouveau-login']);

        $mails = $this->mailsEnvoyes();
        $this->assertCount(2, $mails);
        $sujets = array_map(fn (Email $mail) => $mail->getSubject(), $mails);
        sort($sujets);
        $this->assertSame(['Votre mot de passe a été modifié', 'Votre nom d\'utilisateur a été modifié'], $sujets);
        foreach ($mails as $mail) {
            $this->assertEmailAddressContains($mail, 'To', 'lecteur@dramatoons.test');
        }
    }

    #[TestDox('Un nouveau mot de passe et un nouveau login enregistrés avec une nouvelle adresse : les alertes partent à l’email du compte, et l’adresse en attente ne reçoit que le lien')]
    public function testAlertesALAdresseValidee(): void
    {
        $compte = $this->compte();

        $this->modifierSonCompte($compte, ['email' => 'nouvelle@dramatoons.test', 'plainPassword' => 'phrase de lecture inédite', 'login' => 'nouveau-login']);

        $mails = $this->mailsEnvoyes();
        $this->assertCount(4, $mails);
        $this->assertEmailSubjectContains($this->mailA('nouvelle@dramatoons.test'), 'Validez votre adresse email');
        $sujets = array_map(fn (Email $mail) => $mail->getSubject(), array_values(array_filter($mails, fn (Email $mail) => 'lecteur@dramatoons.test' === $mail->getTo()[0]->getAddress())));
        sort($sujets);
        $this->assertSame(['Demande de changement de votre adresse email', 'Votre mot de passe a été modifié', 'Votre nom d\'utilisateur a été modifié'], $sujets);
    }

    #[TestDox('Un administrateur qui change en une fois le login et l’email d’un compte : l’alerte part à l’email du compte, pas à l’adresse en attente')]
    public function testAlerteDeLAdministrateurALAdresseValidee(): void
    {
        $compte = $this->compte();

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'email' => 'nouvelle@dramatoons.test']);
        $this->assertResponseIsSuccessful();

        $this->assertEmailSubjectContains($this->mailA('nouvelle@dramatoons.test'), 'Validez votre adresse email');
        $this->assertCount(3, $this->mailsEnvoyes());
        $alertes = array_values(array_filter($this->mailsEnvoyes(), fn (Email $mail) => 'Votre nom d\'utilisateur a été modifié' === $mail->getSubject()));
        $this->assertCount(1, $alertes);
        $this->assertEmailAddressContains($alertes[0], 'To', 'lecteur@dramatoons.test');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function changementsRefuses(): iterable
    {
        yield 'mot de passe trop court' => [['plainPassword' => 'court', 'currentPassword' => 'secret'], false];
        yield 'mot de passe actuel incorrect' => [['plainPassword' => 'phrase de lecture inédite', 'login' => 'nouveau-login', 'currentPassword' => 'faux'], false];
        yield 'login déjà pris' => [['login' => 'deja-pris', 'currentPassword' => 'secret'], false];
        yield 'login déjà pris, par un administrateur' => [['login' => 'deja-pris'], true];
    }

    /**
     * @param array<string, mixed> $donnees
     */
    #[DataProvider('changementsRefuses')]
    #[TestDox('Un changement refusé ($_dataName) n’envoie aucune alerte')]
    public function testChangementRefuse(array $donnees, bool $parUnAdministrateur): void
    {
        $compte = $this->compte();
        UserFactory::createOne(['login' => 'deja-pris']);

        $this->patch($parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $compte, '/users/'.$compte->getId(), $donnees);

        $this->assertResponseStatusCodeSame(422);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function enregistrementsSansAlerte(): iterable
    {
        yield 'le lecteur garde son login' => [['login' => 'lecteur', 'currentPassword' => 'secret'], false];
        yield 'un administrateur change le rôle' => [['login' => 'lecteur', 'roles' => ['ROLE_MODO']], true];
        yield 'un administrateur désactive le compte' => [['publish' => false], true];
    }

    /**
     * @param array<string, mixed> $donnees
     */
    #[DataProvider('enregistrementsSansAlerte')]
    #[TestDox('Un enregistrement qui ne change ni le mot de passe ni le login ($_dataName) n’envoie aucune alerte')]
    public function testEnregistrementSansAlerte(array $donnees, bool $parUnAdministrateur): void
    {
        $compte = $this->compte();

        $this->patch($parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $compte, '/users/'.$compte->getId(), $donnees);

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Un changement d’email seul envoie le lien et l’avis de changement d’adresse comme avant, sans alerte')]
    public function testChangementDEmailSansAlerte(): void
    {
        $compte = $this->compte();

        $this->modifierSonCompte($compte, ['email' => 'nouvelle@dramatoons.test']);

        $sujets = array_map(fn (Email $mail) => $mail->getSubject(), $this->mailsEnvoyes());
        sort($sujets);
        $this->assertSame(['Demande de changement de votre adresse email', 'Validez votre adresse email'], $sujets);
    }

    #[TestDox('Un nouveau mot de passe enregistré avec le retrait de l’email n’envoie pas d’alerte : seule l’adresse retirée reçoit l’avis de retrait')]
    public function testRetraitDeLEmailSansAlerte(): void
    {
        $compte = $this->compte();

        $this->modifierSonCompte($compte, ['plainPassword' => 'phrase de lecture inédite', 'email' => null]);

        $avis = $this->mailEnvoye();
        $this->assertEmailAddressContains($avis, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($avis, 'Votre adresse email a été retirée de votre compte');
    }

    #[TestDox('Pendant une panne de l’envoi, le nouveau mot de passe est enregistré, la réponse est sans erreur, et l’alerte est gardée pour de nouveaux essais')]
    public function testPanneDeLEnvoi(): void
    {
        $compte = $this->compte();
        ServeurMailsSimule::panne();

        $this->modifierSonCompte($compte, ['plainPassword' => 'phrase de lecture inédite']);

        $this->assertResponseStatusCodeSame(200);
        $this->assertMailsGardesDeCote(1);
        $this->assertSame(200, $this->connexion('lecteur', 'phrase de lecture inédite')->getStatusCode());
    }

    #[TestDox('Pendant une panne courte de l’envoi, l’alerte arrive aux nouveaux essais')]
    public function testAlerteApresUnePanneCourte(): void
    {
        $compte = $this->compte();
        ServeurMailsSimule::panne(3);

        $this->modifierSonCompte($compte, ['login' => 'nouveau-login']);

        $this->assertEmailSubjectContains($this->mailEnvoye(), 'Votre nom d\'utilisateur a été modifié');
    }

    #[TestDox('Un compte sans email change son mot de passe et son login, ou voit son login changé par un administrateur : les changements sont faits, sans aucune alerte')]
    public function testCompteSansEmail(): void
    {
        $compte = $this->compte(null);

        $this->modifierSonCompte($compte, ['plainPassword' => 'phrase de lecture inédite', 'login' => 'nouveau-login']);
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(200, $this->connexion('nouveau-login', 'phrase de lecture inédite')->getStatusCode());

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['login' => 'autre-login']);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());
    }
}
