<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\RefreshToken;
use App\Scheduler\DefaultScheduleProvider;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

#[TestDox('Nettoyage quotidien des sessions expirées (tâche planifiée)')]
final class NettoyageSessionsTest extends ApiTestCase
{
    private function planning(): Schedule
    {
        // Le service est décoré par la configuration de config/packages/scheduler.yaml
        return static::getContainer()->get(DefaultScheduleProvider::class)->getSchedule();
    }

    private function message(RecurringMessage $tache): object
    {
        $messages = iterator_to_array($tache->getMessages(new MessageContext('default', $tache->getId(), $tache->getTrigger(), new \DateTimeImmutable())));
        $this->assertCount(1, $messages);

        return $messages[0];
    }

    private function nombreDeJetons(string $jeton): int
    {
        return static::getContainer()->get('doctrine')->getRepository(RefreshToken::class)->count(['refreshToken' => $jeton]);
    }

    #[TestDox('Le planning lance chaque jour la suppression des jetons de renouvellement expirés')]
    public function testTacheQuotidienne(): void
    {
        $taches = $this->planning()->getRecurringMessages();

        $this->assertCount(1, $taches);
        $this->assertSame('every 1 day', (string) $taches[0]->getTrigger());
        $message = $this->message($taches[0]);
        $this->assertInstanceOf(RunCommandMessage::class, $message);
        $this->assertSame('gesdinet:jwt:clear --direct', $message->input);
    }

    #[TestDox('Le planning garde son état entre deux démarrages du worker et rattrape une seule fois un passage manqué')]
    public function testRattrapage(): void
    {
        $planning = $this->planning();

        $this->assertNotNull($planning->getState());
        $this->assertTrue($planning->shouldProcessOnlyLastMissedRun());
    }

    #[TestDox('La tâche supprime les jetons de renouvellement expirés et garde les autres, qui renouvellent toujours la session')]
    public function testSuppressionDesJetonsExpires(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'ancien']);
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $expire = $this->connexion('ancien', 'secret')->toArray()['refresh_token'];
        $valable = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];

        $jetons = static::getContainer()->get('doctrine')->getRepository(RefreshToken::class);
        $jetons->findOneBy(['refreshToken' => $expire])->setValid(new \DateTime('-1 minute'));
        // Le jeton valable arrive presque à échéance : il ne doit pas être pris pour expiré
        $jetons->findOneBy(['refreshToken' => $valable])->setValid(new \DateTime('+1 minute'));
        static::getContainer()->get('doctrine')->getManager()->flush();

        static::getContainer()->get(MessageBusInterface::class)->dispatch($this->message($this->planning()->getRecurringMessages()[0]));

        $this->assertSame(0, $this->nombreDeJetons($expire));
        $this->assertSame(1, $this->nombreDeJetons($valable));
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $valable]]);
        $this->assertResponseIsSuccessful();
    }
}
