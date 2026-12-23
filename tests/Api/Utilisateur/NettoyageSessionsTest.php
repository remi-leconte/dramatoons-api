<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\RefreshToken;
use App\Scheduler\DefaultScheduleProvider;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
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
        $this->assertSame('04:00:00 UTC', $taches[0]->getTrigger()->getNextRunDate(new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s e'));

        // Un date.timezone ajouté à l'image ne doit pas décaler le passage
        $fuseau = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $tache = (new DefaultScheduleProvider())->getSchedule()->getRecurringMessages()[0];
            $this->assertSame('04:00:00', $tache->getTrigger()->getNextRunDate(new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s'));
        } finally {
            date_default_timezone_set($fuseau);
        }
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

    #[TestDox('Malgré les redémarrages du worker, la tâche passe une fois par jour à 4 h, et un seul passage rattrape plusieurs jours manqués')]
    public function testPassagesSurPlusieursDemarrages(): void
    {
        $horloge = new MockClock('2026-12-01 10:00:00', 'UTC');
        // Le déclencheur lit l'heure de « from » sur l'horloge globale
        Clock::set($horloge);
        $etat = new ArrayAdapter();

        try {
            // Chaque démarrage du worker reconstruit le planning ; seul l'état est partagé
            $demarrer = function () use ($horloge, $etat): MessageGenerator {
                $planning = (new DefaultScheduleProvider())->getSchedule()->stateful($etat)->processOnlyLastMissedRun(true);

                return new MessageGenerator($planning, 'default', $horloge);
            };
            $passagesA = function (string $date, MessageGenerator $worker) use ($horloge): int {
                $horloge->modify($date);

                return iterator_count($worker->getMessages());
            };

            $worker = $demarrer();
            $this->assertSame(0, $passagesA('2026-12-01 10:00:00', $worker));
            $this->assertSame(0, $passagesA('2026-12-02 03:59:59', $worker));
            $this->assertSame(1, $passagesA('2026-12-02 04:00:00', $worker));
            $this->assertSame(0, $passagesA('2026-12-02 04:00:30', $worker));

            // Redémarrages horaires : rien de plus avant le lendemain 4 h
            $this->assertSame(0, $passagesA('2026-12-02 05:00:00', $worker = $demarrer()));
            $this->assertSame(0, $passagesA('2026-12-02 06:00:00', $worker = $demarrer()));
            $this->assertSame(0, $passagesA('2026-12-03 03:59:59', $worker));
            $this->assertSame(1, $passagesA('2026-12-03 04:00:00', $worker));

            // Worker arrêté trois jours : un seul passage au redémarrage, puis le rythme reprend
            $this->assertSame(1, $passagesA('2026-12-06 09:00:00', $worker = $demarrer()));
            $this->assertSame(0, $passagesA('2026-12-06 10:00:00', $worker = $demarrer()));
            $this->assertSame(0, $passagesA('2026-12-07 03:59:59', $worker));
            $this->assertSame(1, $passagesA('2026-12-07 04:00:00', $worker));
        } finally {
            Clock::set(new NativeClock());
        }
    }

    #[TestDox('La tâche supprime les jetons de renouvellement expirés et garde les autres, qui renouvellent toujours la session')]
    public function testSuppressionDesJetonsExpires(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'ancien']);
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $expire = $this->connexion('ancien', 'secret')->toArray()['refresh_token'];
        $valable = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];

        $jetons = static::getContainer()->get('doctrine')->getRepository(RefreshToken::class);
        $jetons->findOneBy(['refreshToken' => $expire])->setValid(new \DateTimeImmutable('-1 minute'));
        // Le jeton valable arrive presque à échéance : il ne doit pas être pris pour expiré
        $jetons->findOneBy(['refreshToken' => $valable])->setValid(new \DateTimeImmutable('+1 minute'));
        static::getContainer()->get('doctrine')->getManager()->flush();

        static::getContainer()->get(MessageBusInterface::class)->dispatch($this->message($this->planning()->getRecurringMessages()[0]));

        $this->assertSame(0, $this->nombreDeJetons($expire));
        $this->assertSame(1, $this->nombreDeJetons($valable));
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $valable]]);
        $this->assertResponseIsSuccessful();
    }
}
