<?php

namespace App\Scheduler;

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
        return (new Schedule())->add(
            RecurringMessage::every('1 day', new RunCommandMessage(self::CLEAR_EXPIRED_REFRESH_TOKENS)),
        );
    }
}
