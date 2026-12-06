<?php

namespace App\Scheduler;

use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule]
final class DefaultScheduleProvider implements ScheduleProviderInterface
{
    public const string CLEAR_EXPIRED_REFRESH_TOKENS = 'gesdinet:jwt:clear --direct';

    public function getSchedule(): Schedule
    {
        // Heure fixe : sans « from », l'heure de passage dépendrait du premier démarrage du worker.
        // En UTC explicite, pour ne pas suivre un date.timezone ajouté à l'image ; DatePoint lit l'horloge de Symfony (testable).
        $from = new DatePoint('04:00', new \DateTimeZone('UTC'));

        return (new Schedule())->add(
            RecurringMessage::every('1 day', new RunCommandMessage(self::CLEAR_EXPIRED_REFRESH_TOKENS), from: $from),
        );
    }
}
