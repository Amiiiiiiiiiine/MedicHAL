<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

use App\Domain\Model\Practitioner;
use App\Domain\Service\PractitionerCalendarInterface;
use DateTimeImmutable;

/**
 * Calendrier « vide » : aucun événement externe n'est jamais pris en compte.
 */
final class NullPractitionerCalendar implements PractitionerCalendarInterface
{
    public function getBusyPeriods(Practitioner $practitioner, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return [];
    }
}
