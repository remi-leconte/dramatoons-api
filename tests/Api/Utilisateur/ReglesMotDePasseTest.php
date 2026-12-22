<?php

namespace App\Tests\Api\Utilisateur;

use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\BaseDesFuitesSimulee;
use App\Tests\Factory\UserFactory;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Règles d’un nouveau mot de passe : 15 à 1 000 caractères, absent des fuites connues, à l’inscription, dans le profil, par le lien de mot de passe oublié et à la connexion avec un mot de passe fuité')]
final class ReglesMotDePasseTest extends ApiTestCase
{
    private const TROP_COURT = 'Le mot de passe doit contenir au moins 15 caractères.';
    private const TROP_LONG = 'Le mot de passe doit contenir au plus 1 000 caractères.';
    private const FUITE = 'Ce mot de passe figure dans une fuite de données connue : choisissez-en un autre.';

    /**
     * @return iterable<string, array{string}>
     */
    public static function endroits(): iterable
    {
        yield 'à l’inscription' => ['inscription'];
        yield 'dans le profil' => ['profil'];
        yield 'par le lien de mot de passe oublié' => ['lien'];
        yield 'à la connexion avec un mot de passe fuité' => ['impose'];
    }

    /**
     * Choisit $motDePasse à l'endroit donné. Le compte s'appelle « lecteur » ; hors de l'inscription, il existe déjà,
     * avec le mot de passe « ancien ».
     */
    private function choisir(string $endroit, string $motDePasse): ResponseInterface
    {
        if ('inscription' === $endroit) {
            return $this->post(null, '/users', ['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test', 'plainPassword' => $motDePasse]);
        }

        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);

        if ('profil' === $endroit) {
            return $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['plainPassword' => $motDePasse, 'currentPassword' => 'ancien']);
        }

        if ('impose' === $endroit) {
            return $this->post(null, '/users/mot-de-passe-fuite', ['login' => 'lecteur', 'currentPassword' => 'ancien', 'password' => $motDePasse]);
        }

        $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');

        return $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => $motDePasse]);
    }

    private function assertRefuse(string $endroit, ResponseInterface $reponse, string $message): void
    {
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame([$message], array_column($reponse->toArray(false)['violations'], 'message'));

        if ('inscription' === $endroit) {
            $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'lecteur']), 'Aucun compte créé');
        } else {
            $this->assertSame(200, $this->connexion('lecteur', 'ancien')->getStatusCode(), 'L’ancien mot de passe reste valable');
        }
    }

    private function assertAccepte(ResponseInterface $reponse, string $motDePasse): void
    {
        $this->assertLessThan(300, $reponse->getStatusCode(), $reponse->getContent(false));
        $this->assertSame(200, $this->connexion('lecteur', $motDePasse)->getStatusCode(), 'Le nouveau mot de passe permet de se connecter');
    }

    #[DataProvider('endroits')]
    #[TestDox('Refusé $_dataName : 14 caractères, sans interroger la base des fuites')]
    public function testTropCourt(string $endroit): void
    {
        $reponse = $this->choisir($endroit, str_repeat('a', 14));
        // Lu avant assertRefuse(), dont la connexion interroge la base des fuites
        $this->assertNull(BaseDesFuitesSimulee::derniereRequete());
        $this->assertRefuse($endroit, $reponse, self::TROP_COURT);
    }

    #[DataProvider('endroits')]
    #[TestDox('Accepté $_dataName : 15 caractères jamais fuités')]
    public function testLongueurMinimale(string $endroit): void
    {
        $this->assertAccepte($this->choisir($endroit, str_repeat('a', 15)), str_repeat('a', 15));
    }

    #[DataProvider('endroits')]
    #[TestDox('Accepté $_dataName : 1 000 caractères de 4 octets chacun')]
    public function testLongueurMaximale(string $endroit): void
    {
        $this->assertAccepte($this->choisir($endroit, str_repeat('📖', 1000)), str_repeat('📖', 1000));
    }

    #[DataProvider('endroits')]
    #[TestDox('Refusé $_dataName : 1 001 caractères, avec un message et non une erreur du site')]
    public function testTropLong(string $endroit): void
    {
        $this->assertRefuse($endroit, $this->choisir($endroit, str_repeat('📖', 1001)), self::TROP_LONG);
    }

    #[DataProvider('endroits')]
    #[TestDox('Accepté $_dataName : phrase de passe avec espaces et accents, utilisable telle quelle, espaces de début et de fin compris')]
    public function testPhraseDePasse(string $endroit): void
    {
        $phrase = ' Le héros lit son webtoon préféré chaque soir, même très tard, à la lueur d’une lampe ';
        $this->assertGreaterThanOrEqual(64, mb_strlen($phrase));

        $this->assertAccepte($this->choisir($endroit, $phrase), $phrase);
        $this->assertSame(401, $this->connexion('lecteur', trim($phrase))->getStatusCode(), 'Les espaces ne sont pas retirés');
    }

    #[DataProvider('endroits')]
    #[TestDox('Refusé $_dataName : mot de passe connu des fuites')]
    public function testMotDePasseFuite(string $endroit): void
    {
        BaseDesFuitesSimulee::fuite('motdepassemotdepasse');

        $reponse = $this->choisir($endroit, 'motdepassemotdepasse');
        $this->assertStringEndsWith('/range/'.substr(strtoupper(sha1('motdepassemotdepasse')), 0, 5), BaseDesFuitesSimulee::derniereRequete()['url']);
        $this->assertRefuse($endroit, $reponse, self::FUITE);
    }

    private static function decompose(string $motDePasse): string
    {
        return (string) \Normalizer::normalize($motDePasse, \Normalizer::FORM_D);
    }

    #[DataProvider('endroits')]
    #[TestDox('Refusé $_dataName : 14 caractères dont les lettres accentuées sont tapées suivies de leur accent, chacune comptée pour un')]
    public function testAccentsTapesAPartTropCourt(string $endroit): void
    {
        $motDePasse = self::decompose('éééééééééééééé');
        $this->assertSame(28, mb_strlen($motDePasse));

        $this->assertRefuse($endroit, $this->choisir($endroit, $motDePasse), self::TROP_COURT);
    }

    #[DataProvider('endroits')]
    #[TestDox('Accepté $_dataName : 15 caractères dont les lettres accentuées sont tapées suivies de leur accent, puis connexion en les tapant en un caractère')]
    public function testAccentsTapesAPartLongueurMinimale(string $endroit): void
    {
        $this->assertAccepte($this->choisir($endroit, self::decompose('ééééééééééééééé')), 'ééééééééééééééé');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fuitesAccentuees(): iterable
    {
        foreach (self::endroits() as $nom => [$endroit]) {
            yield 'tapé en un caractère, '.$nom => [$endroit, 'motdepassé'];
            yield 'tapé suivi de l’accent, '.$nom => [$endroit, self::decompose('motdepassé')];
        }
    }

    #[DataProvider('fuitesAccentuees')]
    #[TestDox('Refusé : mot de passe accentué connu des fuites, $_dataName')]
    public function testMotDePasseAccentueFuite(string $endroit, string $motDePasse): void
    {
        BaseDesFuitesSimulee::fuite('motdepassémotdepassé');

        $this->assertRefuse($endroit, $this->choisir($endroit, $motDePasse.$motDePasse), self::FUITE);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pannes(): iterable
    {
        foreach (self::endroits() as $nom => [$endroit]) {
            yield 'base en erreur, '.$nom => ['erreur', $endroit];
            yield 'base trop lente, '.$nom => ['lenteur', $endroit];
        }
    }

    #[DataProvider('pannes')]
    #[TestDox('Accepté sans vérification, noté dans le journal de sécurité : $_dataName')]
    public function testBaseIndisponible(string $panne, string $endroit): void
    {
        BaseDesFuitesSimulee::fuite('motdepassemotdepasse');
        BaseDesFuitesSimulee::panne($panne);

        $reponse = $this->choisir($endroit, 'motdepassemotdepasse');

        $this->assertLessThan(300, $reponse->getStatusCode(), $reponse->getContent(false));
        $journal = static::getContainer()->get('monolog.handler.securite');
        $this->assertInstanceOf(TestHandler::class, $journal);
        $this->assertTrue($journal->hasRecordThatContains('sans vérification des fuites', Level::Warning));
        $empreinte = strtoupper(sha1('motdepassemotdepasse'));
        foreach ($journal->getRecords() as $trace) {
            $texte = $trace->message.json_encode($trace->context);
            foreach (['motdepassemotdepasse', $empreinte, substr($empreinte, 0, 5)] as $secret) {
                $this->assertStringNotContainsString($secret, $texte, 'Le journal ne contient ni le mot de passe ni son empreinte');
            }
        }
        $this->assertSame(200, $this->connexion('lecteur', 'motdepassemotdepasse')->getStatusCode());
    }

    #[TestDox('La base des fuites est interrogée avec un délai court : 2 s sans réponse, 3 s en tout')]
    public function testDelai(): void
    {
        $this->choisir('inscription', str_repeat('a', 15));

        $requete = BaseDesFuitesSimulee::derniereRequete();
        $this->assertSame(2.0, (float) $requete['timeout']);
        $this->assertSame(3.0, (float) $requete['max_duration']);
    }

    #[TestDox('Un compte existant au mot de passe court non fuité se connecte toujours ; un mot de passe fuité impose son changement (MotDePasseFuiteTest)')]
    public function testCompteExistant(): void
    {
        UserFactory::new()->avecMotDePasse('azerty')->create(['login' => 'ancien-lecteur']);

        $this->assertSame(200, $this->connexion('ancien-lecteur', 'azerty')->getStatusCode());
    }
}
