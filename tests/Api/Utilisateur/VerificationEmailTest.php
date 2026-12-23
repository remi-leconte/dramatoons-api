<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Vérification de l’email : lien valable 1 h (POST /users/verify et /users/resend-verification)')]
final class VerificationEmailTest extends ApiTestCase
{
    private function utilisateur(int $id): User
    {
        return static::getContainer()->get(UserRepository::class)->find($id);
    }

    /**
     * Paramètres d'un lien correctement signé pour ce compte, d'échéance choisie : les liens du mail ont tous la même
     * échéance dans la même seconde, que le bundle lit avec time(), qu'une horloge simulée ne change pas.
     *
     * La signature porte une expiration de Symfony (2 h), parce que Symfony 8.2 déprécie une signature sans expiration ;
     * 2 h dépasse toute échéance testée, donc seule celle du bundle (`expires`) décide. Leur `_expiration` diffère donc
     * de celle des liens du mail, que le bundle aligne sur `expires`.
     *
     * Sans expiration de signature, le lien est fait comme avant verify-email-bundle 1.19, sans `_expiration`.
     */
    private function lienSigne(User $utilisateur, int $echeance, bool $avecExpirationDeSignature = true): string
    {
        $jeton = static::getContainer()->get('symfonycasts.verify_email.token_generator')->createToken((string) $utilisateur->getId(), (string) ($utilisateur->getPendingEmail() ?? $utilisateur->getEmail()));
        $lien = static::getContainer()->get('symfonycasts.verify_email.uri_signer')
            ->sign('http://localhost/users/verify?'.http_build_query(['expires' => $echeance, 'id' => $utilisateur->getId(), 'token' => $jeton]), $avecExpirationDeSignature ? new \DateInterval('PT2H') : null);

        return (string) parse_url($lien, \PHP_URL_QUERY);
    }

    /**
     * Échéance du lien, en timestamp.
     */
    private function expiration(string $parametres): int
    {
        parse_str($parametres, $valeurs);

        return (int) $valeurs['expires'];
    }

    #[TestDox('À l’inscription, un lien de vérification valable 1 h, vers le front et signé pour ce compte, est envoyé à l’email du compte')]
    public function testLienALInscription(): void
    {
        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);

        $this->assertResponseStatusCodeSame(201);
        $lien = $this->lienDeVerification('nouveau@dramatoons.test');
        parse_str($lien, $parametres);
        ksort($parametres);
        $this->assertSame(['_expiration', 'expires', 'id', 'signature', 'token'], array_keys($parametres));
        $this->assertSame($parametres['expires'], $parametres['_expiration']);
        $this->assertSame((string) static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau'])->getId(), $parametres['id']);
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+1 hour'))->getTimestamp(), $this->expiration($lien), 60);
        $mail = $this->mailEnvoye();
        $this->assertEmailHtmlBodyContains($mail, 'Bonjour nouveau,');
        $this->assertEmailHtmlBodyContains($mail, 'Si vous n\'avez pas créé de compte sur Dramatoons ni changé votre adresse email, ignorez cet email.');
    }

    #[TestDox('Le lien vérifie l’email et la réponse (204) ne dit rien du compte ; réutilisé dans l’heure, il redit que l’email est vérifié')]
    public function testVerification(): void
    {
        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);
        $lien = $this->lienDeVerification('nouveau@dramatoons.test');

        $reponse = $this->verifier($lien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('', $reponse->getContent());
        $this->assertTrue(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau'])->isVerified());

        $this->verifier($lien);
        $this->assertResponseIsSuccessful();
        $this->assertTrue(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau'])->isVerified());
    }

    #[TestDox('Un lien envoyé avant la mise à jour du bundle, sans _expiration, reste accepté jusqu’à son échéance, puis est refusé : 400')]
    #[IgnoreDeprecations]
    public function testLienSansExpirationDeSignature(): void
    {
        // Comme l'ancien bundle, qui signait sans expiration
        $this->expectUserDeprecationMessageMatches('/Not passing an expiration/');
        $valable = UserFactory::createOne(['verified' => false]);
        $expire = UserFactory::createOne(['verified' => false]);

        $this->verifier($this->lienSigne($expire, time() - 60, false));
        $this->assertResponseStatusCodeSame(400);
        $this->assertFalse($this->utilisateur($expire->getId())->isVerified());

        $lien = $this->lienSigne($valable, time() + 1800, false);
        $this->assertStringNotContainsString('_expiration', $lien);
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertTrue($this->utilisateur($valable->getId())->isVerified());
    }

    #[TestDox('Un lien expiré est refusé : 400, l’email reste non vérifié')]
    public function testLienExpire(): void
    {
        $utilisateur = UserFactory::createOne(['verified' => false]);

        $this->verifier($this->lienSigne($utilisateur, time() - 60));

        $this->assertResponseStatusCodeSame(400);
        $this->assertFalse($this->utilisateur($utilisateur->getId())->isVerified());
    }

    #[TestDox('Un lien inconnu, incomplet ou modifié (autre compte, échéance repoussée) est refusé : 404, l’email reste non vérifié')]
    public function testLienInvalide(): void
    {
        $utilisateur = UserFactory::createOne(['verified' => false]);
        $autre = UserFactory::createOne(['verified' => false]);
        $this->post(null, '/users/resend-verification', ['email' => $utilisateur->getPendingEmail()]);
        parse_str($this->lienDeVerification((string) $utilisateur->getPendingEmail()), $parametres);

        $liens = [
            'inconnu' => 'token=inconnu',
            'sans signature' => http_build_query(array_diff_key($parametres, ['signature' => 0])),
            'autre compte' => http_build_query(['id' => $autre->getId()] + $parametres),
            'échéance repoussée' => http_build_query(['expires' => $parametres['expires'] + 3600] + $parametres),
        ];
        foreach ($liens as $cas => $lien) {
            $this->verifier($lien);
            $this->assertResponseStatusCodeSame(404, $cas);
        }
        $this->assertFalse($this->utilisateur($utilisateur->getId())->isVerified());
        $this->assertFalse($this->utilisateur($autre->getId())->isVerified());
    }

    #[TestDox('Après un changement d’email, l’ancienne adresse reste celle du compte, validée, et un lien valable 1 h est envoyé à la nouvelle, en attente')]
    public function testChangementDEmail(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['verified' => true]);
        $ancienne = $utilisateur->getEmail();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['email' => 'nouvelle@dramatoons.test', 'currentPassword' => 'secret']);

        $this->assertResponseIsSuccessful();
        $lien = $this->lienDeVerification('nouvelle@dramatoons.test');
        $compte = $this->utilisateur($utilisateur->getId());
        $this->assertTrue($compte->isVerified());
        $this->assertSame($ancienne, $compte->getEmail());
        $this->assertSame('nouvelle@dramatoons.test', $compte->getPendingEmail());
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+1 hour'))->getTimestamp(), $this->expiration($lien), 60);
    }

    #[TestDox('Une nouvelle adresse remplace l’adresse en attente : le lien de celle-ci est refusé, 404 ; celui de la nouvelle en fait l’email du compte')]
    public function testLienDeLAncienneAdresse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['verified' => false]);
        $this->post(null, '/users/resend-verification', ['email' => $utilisateur->getPendingEmail()]);
        $ancien = $this->lienDeVerification((string) $utilisateur->getPendingEmail());

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['email' => 'nouvelle@dramatoons.test', 'currentPassword' => 'secret']);
        $nouveau = $this->lienDeVerification('nouvelle@dramatoons.test');

        $this->verifier($ancien);
        $this->assertResponseStatusCodeSame(404);
        $this->assertFalse($this->utilisateur($utilisateur->getId())->isVerified());

        $this->verifier($nouveau);
        $this->assertResponseIsSuccessful();
        $this->assertSame('nouvelle@dramatoons.test', $this->utilisateur($utilisateur->getId())->getEmail());
    }

    #[TestDox('Une adresse donnée par un administrateur suit le même chemin : en attente, lien envoyé à la nouvelle, le compte reste validé')]
    public function testChangementDEmailParUnAdministrateur(): void
    {
        $utilisateur = UserFactory::createOne(['verified' => true]);
        $ancienne = $utilisateur->getEmail();

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['email' => 'nouvelle@dramatoons.test']);

        $this->assertResponseIsSuccessful();
        $this->lienDeVerification('nouvelle@dramatoons.test');
        $compte = $this->utilisateur($utilisateur->getId());
        $this->assertTrue($compte->isVerified());
        $this->assertSame($ancienne, $compte->getEmail());
        $this->assertSame('nouvelle@dramatoons.test', $compte->getPendingEmail());
    }

    #[TestDox('Un changement de login seul n’envoie pas de lien, seulement l’alerte de changement de login, et garde l’email vérifié')]
    public function testChangementDeLoginSeul(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['verified' => true]);

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'autre-login', 'currentPassword' => 'secret']);

        $this->assertResponseIsSuccessful();
        $this->assertEmailSubjectContains($this->mailEnvoye(), 'Votre nom d\'utilisateur a été modifié');
        $this->assertTrue($this->utilisateur($utilisateur->getId())->isVerified());
    }

    #[TestDox('L’utilisateur redemande un lien : un nouveau lien est envoyé, et le précédent reste valable jusqu’à son échéance')]
    public function testNouveauLien(): void
    {
        $utilisateur = UserFactory::createOne(['verified' => false]);
        // Lien envoyé une demi-heure plus tôt
        $premier = $this->lienSigne($utilisateur, time() + 1800);

        $this->post($utilisateur, '/users/resend-verification', ['email' => $utilisateur->getPendingEmail()]);
        $this->assertResponseIsSuccessful();
        $second = $this->lienDeVerification((string) $utilisateur->getPendingEmail());

        $this->verifier($second);
        $this->assertResponseIsSuccessful();
        $this->verifier($premier);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Redemander un lien répond pareil pour une adresse inconnue, en attente ou déjà validée ; seule l’adresse en attente reçoit un lien')]
    public function testNouveauLienEmailDejaVerifie(): void
    {
        $nonVerifie = UserFactory::createOne(['verified' => false]);
        $verifie = UserFactory::createOne(['verified' => true]);

        $reponses = [];
        foreach (['inconnu@dramatoons.test' => 0, $nonVerifie->getPendingEmail() => 1, $verifie->getEmail() => 0] as $email => $emailsEnvoyes) {
            $reponses[] = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => $email]));
            $this->assertCount($emailsEnvoyes, $this->mailsEnvoyes());
        }

        $this->assertSame($reponses[0], $reponses[1]);
        $this->assertSame($reponses[0], $reponses[2]);
    }

    #[TestDox('Redemander un lien pour un email inconnu ne le signale pas et n’envoie rien')]
    public function testNouveauLienEmailInconnu(): void
    {
        $this->post(null, '/users/resend-verification', ['email' => 'inconnu@dramatoons.test']);

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('La demande d’un nouveau lien répond 204, sans contenu')]
    public function testRenvoiSansContenu(): void
    {
        $reponse = $this->post(null, '/users/resend-verification', ['email' => UserFactory::createOne(['verified' => false])->getPendingEmail()]);

        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('', $reponse->getContent());
    }

    #[TestDox('Une demande de nouveau lien sans email valide est refusée : 422 sur email, et aucun email envoyé')]
    public function testRenvoiEmailInvalide(): void
    {
        foreach (['', 'pas-un-email'] as $email) {
            $reponse = $this->post(null, '/users/resend-verification', ['email' => $email]);

            $this->assertResponseStatusCodeSame(422);
            $this->assertSame(['email'], array_column($reponse->toArray(false)['violations'], 'propertyPath'));
            $this->assertCount(0, $this->mailsEnvoyes());
        }
    }
}
