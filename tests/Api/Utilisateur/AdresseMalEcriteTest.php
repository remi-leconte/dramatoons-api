<?php

namespace App\Tests\Api\Utilisateur;

use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Adresse email mal écrite : refusée avant tout enregistrement et tout envoi')]
final class AdresseMalEcriteTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mon secret de lecture';
    private const NOUVEAU_MOT_DE_PASSE = 'un autre secret de lecture';

    /**
     * @return iterable<string, array{string}>
     */
    public static function adressesMalEcrites(): iterable
    {
        yield 'sans arobase' => ['adresse-sans-arobase'];
        yield 'deux points de suite' => ['a..b@exemple.fr'];
        yield 'point au début' => ['.a@exemple.fr'];
        yield 'point avant l’arobase' => ['a.@exemple.fr'];
        yield 'plus de 64 caractères avant l’arobase' => [str_repeat('a', 65).'@exemple.fr'];
        yield 'plus de 180 caractères' => [str_repeat('a', 56).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.fr'];
        yield 'saut de ligne' => ["\"a\r\nb\"@exemple.fr"];
        yield 'accent avant l’arobase' => ['rené@exemple.fr'];
        yield 'domaine accentué' => ['a@éxemple.fr'];
        yield 'domaine en caractères pleine chasse' => ["a@e\u{FF58}emple.fr"];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adressesCorrectes(): iterable
    {
        yield 'point et plus' => ['prenom.nom+lecture@sous.exemple.co.uk'];
        yield 'tiret' => ['prenom-nom@mon-exemple.fr'];
        yield '180 caractères' => [str_repeat('a', 55).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.fr'];
        yield 'apostrophe' => ["o'neil@exemple.fr"];
    }

    private function assertAdresseRefusee(ResponseInterface $reponse): void
    {
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(
            [['email', 'L\'adresse email n\'est pas valide.']],
            array_map(static fn (array $violation): array => [$violation['propertyPath'], $violation['message']], $reponse->toArray(false)['violations']),
        );
        $this->assertSame([], $this->mailsEnvoyes());
    }

    /**
     * @return array<string, mixed>|false
     */
    private function enBase(string $login): array|false
    {
        return static::getContainer()->get('doctrine')->getConnection()
            ->fetchAssociative('SELECT login, password, email, pending_email, roles FROM user WHERE login = ?', [$login]);
    }

    #[DataProvider('adressesMalEcrites')]
    #[TestDox('Inscription refusée, sans créer de compte : $_dataName')]
    public function testInscription(string $adresse): void
    {
        $this->assertAdresseRefusee($this->post(null, '/users', ['login' => 'lecteur', 'email' => $adresse, 'plainPassword' => self::MOT_DE_PASSE]));
        $this->assertFalse($this->enBase('lecteur'));
    }

    #[DataProvider('adressesMalEcrites')]
    #[TestDox('Changement par le titulaire refusé, avec le mot de passe et le login changés en même temps : $_dataName')]
    public function testChangementParLeTitulaire(string $adresse): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'lecteur', 'email' => 'titulaire@dramatoons.test']);
        $avant = $this->enBase('lecteur');

        $this->assertAdresseRefusee($this->patch($compte, '/users/'.$compte->getId(), [
            'login' => 'nouveau-login',
            'email' => $adresse,
            'plainPassword' => self::NOUVEAU_MOT_DE_PASSE,
            'currentPassword' => self::MOT_DE_PASSE,
        ]));
        $this->assertIsArray($avant);
        $this->assertSame($avant, $this->enBase('lecteur'));
    }

    #[DataProvider('adressesMalEcrites')]
    #[TestDox('Changement par un administrateur refusé, avec le rôle changé en même temps : $_dataName')]
    public function testChangementParUnAdministrateur(string $adresse): void
    {
        $compte = UserFactory::createOne(['login' => 'lecteur', 'email' => 'titulaire@dramatoons.test']);
        $avant = $this->enBase('lecteur');

        $this->assertAdresseRefusee($this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['email' => $adresse, 'roles' => ['ROLE_MODO']]));
        $this->assertIsArray($avant);
        $this->assertSame($avant, $this->enBase('lecteur'));
    }

    #[DataProvider('adressesMalEcrites')]
    #[TestDox('Demande de mot de passe oublié refusée : $_dataName')]
    public function testMotDePasseOublie(string $adresse): void
    {
        $this->assertAdresseRefusee($this->post(null, '/users/forgot-password', ['email' => $adresse]));
    }

    #[TestDox('Une demande de mot de passe oublié refusée ne compte pas dans la limite du site : la suivante envoie son lien')]
    public function testMotDePasseOublieRefuseNeComptePas(): void
    {
        UserFactory::createOne(['email' => 'titulaire@dramatoons.test']);

        $this->assertAdresseRefusee($this->post(null, '/users/forgot-password', ['email' => 'a..b@exemple.fr']));
        $this->assertSame(204, $this->post(null, '/users/forgot-password', ['email' => 'titulaire@dramatoons.test'])->getStatusCode());
        $this->assertCount(1, $this->mailsEnvoyes());
    }

    #[DataProvider('adressesCorrectes')]
    #[TestDox('Inscription acceptée, et lien de validation envoyé : $_dataName')]
    public function testAdresseCorrecte(string $adresse): void
    {
        $this->assertSame(201, $this->post(null, '/users', ['login' => 'lecteur', 'email' => $adresse, 'plainPassword' => self::MOT_DE_PASSE])->getStatusCode());

        $mails = $this->mailsEnvoyes();
        $this->assertCount(1, $mails);
        $this->assertSame($adresse, $mails[0]->getTo()[0]->getAddress());
    }
}
