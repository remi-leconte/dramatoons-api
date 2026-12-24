<?php

namespace App\Tests\Api\Utilisateur;

use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;

#[TestDox('Présentation commune des mails : expéditeur, phrase d’aperçu, logo, phrase de fin, liens du pied, version texte, bouton')]
final class PresentationDesMailsTest extends ApiTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mails(): iterable
    {
        yield 'validation de l’adresse' => ['verification', 'Confirmez cette adresse pour l\'utiliser sur votre compte Dramatoons.'];
        yield 'mot de passe oublié' => ['motDePasseOublie', 'Choisissez un nouveau mot de passe avec le lien de ce message.'];
        yield 'demande de changement d’adresse' => ['changementAdresse', 'Une nouvelle adresse a été demandée pour votre compte : vérifiez que c\'est bien vous.'];
        yield 'adresse retirée' => ['retraitAdresse', 'Cette adresse ne recevra plus d\'email de Dramatoons.'];
        yield 'adresse déjà utilisée' => ['tentativeAdresse', 'Quelqu\'un a voulu utiliser cette adresse pour un autre compte ; le vôtre n\'a pas changé.'];
        yield 'mot de passe modifié' => ['alerteMotDePasse', 'Le mot de passe de votre compte vient d\'être modifié : vérifiez que c\'est bien vous.'];
        yield 'nom d’utilisateur modifié' => ['alerteLogin', 'Votre nom d\'utilisateur a changé : utilisez le nouveau pour vous connecter.'];
    }

    /**
     * Fait la requête qui met le mail en file, et rend son destinataire.
     */
    private function declencher(string $mail): string
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $modifier = fn (array $donnees) => $this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => 'secret']);

        match ($mail) {
            'verification' => $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']),
            'motDePasseOublie' => $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']),
            'changementAdresse' => $modifier(['email' => 'nouvelle@dramatoons.test']),
            'retraitAdresse' => $modifier(['email' => null]),
            'tentativeAdresse' => $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'lecteur@dramatoons.test', 'plainPassword' => 'mon secret de lecture']),
            'alerteMotDePasse' => $modifier(['plainPassword' => 'phrase de lecture inédite']),
            'alerteLogin' => $modifier(['login' => 'lectrice']),
            default => throw new \LogicException('Mail inconnu : '.$mail),
        };
        $this->assertResponseIsSuccessful();

        return 'verification' === $mail ? 'nouveau@dramatoons.test' : 'lecteur@dramatoons.test';
    }

    private function envoyer(string $mail): Email
    {
        return $this->mailA($this->declencher($mail));
    }

    private function frontend(): string
    {
        return (string) ($_SERVER['FRONTEND_URL'] ?? $_ENV['FRONTEND_URL']);
    }

    #[DataProvider('mails')]
    #[TestDox('Le mail $_dataName part de Dramatoons <contact@dramatoons.ovh>, avec sa phrase d’aperçu, le logo, la phrase de fin et les liens du pied vers le site')]
    public function testPresentation(string $mail, string $apercu): void
    {
        $email = $this->envoyer($mail);

        $this->assertSame([['Dramatoons', 'contact@dramatoons.ovh']], array_map(fn ($adresse) => [$adresse->getName(), $adresse->getAddress()], $email->getFrom()));
        $html = html_entity_decode((string) $email->getHtmlBody(), \ENT_QUOTES);
        $this->assertMatchesRegularExpression('#<body[^>]*>\s*<div style="display: none;[^"]*">'.preg_quote($apercu, '#').'#', $html);
        $this->assertMatchesRegularExpression('#<span[^>]*color: \#ffffff;[^>]*>DRAMA<span[^>]*color: \#e50914;[^>]*>TOONS</span>#', $html);
        $this->assertMatchesRegularExpression('#<body[^>]*background-color: \#181818;#', $html);
        $this->assertMatchesRegularExpression('#<table[^>]*class="colonne"[^>]*background-color: \#1a1a1a;#', $html);
        $this->assertStringContainsString('Vous recevez cet email parce que cette adresse a été indiquée pour un compte Dramatoons.', $html);
        $front = $this->frontend();
        $this->assertStringContainsString('<a href="'.$front.'"', $html);
        $this->assertStringContainsString('<a href="'.$front.'/profile"', $html);
        $this->assertStringContainsString('<a href="'.$front.'/privacy"', $html);
        $this->assertStringContainsString('border-top: 2px solid #e50914', $html);
    }

    #[DataProvider('mails')]
    #[TestDox('Le mail $_dataName part dans la file avec son expéditeur, pour qu’un worker d’une version précédente puisse l’envoyer')]
    public function testExpediteurEnFile(string $mail, string $apercu): void
    {
        $this->declencher($mail);

        $expediteurs = [];
        $enFile = [...static::getContainer()->get('messenger.transport.async_liens')->get(), ...static::getContainer()->get('messenger.transport.async')->get()];
        foreach ($enFile as $enveloppe) {
            $message = $enveloppe->getMessage();
            $this->assertInstanceOf(SendEmailMessage::class, $message);
            $email = $message->getMessage();
            $this->assertInstanceOf(Email::class, $email);
            $expediteurs[] = array_map(fn ($adresse) => [$adresse->getName(), $adresse->getAddress()], $email->getFrom());
        }
        $this->assertNotEmpty($expediteurs);
        $this->assertSame(array_fill(0, \count($expediteurs), [['Dramatoons', 'contact@dramatoons.ovh']]), $expediteurs);
    }

    #[DataProvider('mails')]
    #[TestDox('Le mail $_dataName a une version texte qui reprend le message, la phrase de fin et les liens du pied écrits en entier')]
    public function testVersionTexte(string $mail, string $apercu): void
    {
        $texte = (string) $this->envoyer($mail)->getTextBody();

        $this->assertStringContainsString('Bonjour', $texte);
        $this->assertStringContainsString('Vous recevez cet email parce que cette adresse a été indiquée pour un compte Dramatoons.', $texte);
        $this->assertStringContainsString('[Dramatoons]('.$this->frontend().')', $texte);
        $this->assertStringContainsString('[Gérer mon compte]('.$this->frontend().'/profile)', $texte);
        $this->assertStringContainsString('[Politique de confidentialité]('.$this->frontend().'/privacy)', $texte);
        $this->assertDoesNotMatchRegularExpression('#</?(p|a|td|tr|table|span|div|br)\b#i', $texte);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function boutons(): iterable
    {
        yield 'validation de l’adresse' => ['verification', 'Valider mon adresse', '/verify?'];
        yield 'mot de passe oublié' => ['motDePasseOublie', 'Changer mon mot de passe', '/reset-password?token='];
    }

    #[DataProvider('boutons')]
    #[TestDox('Le mail de $_dataName présente un bouton rouge, et sous lui le même lien écrit en clair, aussi dans la version texte')]
    public function testBouton(string $mail, string $texteDuBouton, string $chemin): void
    {
        $email = $this->envoyer($mail);

        $html = html_entity_decode((string) $email->getHtmlBody(), \ENT_QUOTES);
        $prefixe = preg_quote($this->frontend().$chemin, '#');
        $this->assertSame(1, preg_match('#<td[^>]*background-color: \#e50914;[^>]*><a href="('.$prefixe.'[^"]+)"[^>]*>'.preg_quote($texteDuBouton, '#').'</a>#', $html, $bouton));
        $this->assertMatchesRegularExpression('#<p class="secours" style="[^"]*font-size: 13px;[^"]*color: \#888888;[^"]*">Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br><a href="'.preg_quote($bouton[1], '#').'"#', $html);
        $this->assertStringContainsString('>'.$bouton[1].'</a>', $html);
        $texte = (string) $email->getTextBody();
        $this->assertStringContainsString('['.$texteDuBouton.']('.$bouton[1].')', $texte);
        $this->assertStringContainsString('<'.$bouton[1].'>', $texte);
    }
}
