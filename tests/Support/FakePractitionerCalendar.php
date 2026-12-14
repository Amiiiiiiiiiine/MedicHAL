<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Model\Practitioner;
use App\Domain\Model\TimeSlot;
use App\Domain\Service\PractitionerCalendarInterface;
use DateTimeImmutable;

/**
 * Calendrier personnel factice : renvoie des périodes occupées prédéfinies, par praticien.
 */
final class FakePractitionerCalendar implements PractitionerCalendarInterface
{
    /** @var array<string, TimeSlot[]> */
    private array $busyByPractitioner = [];

    public int $calls = 0;

    public function addBusy(string $practitionerId, string $start, string $end): void
    {
        $this->busyByPractitioner[$practitionerId][] = new TimeSlot(new DateTimeImmutable($start), new DateTimeImmutable($end));
    }

    public function getBusyPeriods(Practitioner $practitioner, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->calls++;

        return array_values(array_filter(
            $this->busyByPractitioner[$practitioner->getId()] ?? [],
            static fn(TimeSlot $slot) => $slot->startTime < $to && $slot->endTime > $from
        ));
    }
}
