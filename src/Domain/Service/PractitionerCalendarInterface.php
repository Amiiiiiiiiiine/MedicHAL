<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Model\Practitioner;
use App\Domain\Model\TimeSlot;
use DateTimeImmutable;

/**
 * Port vers le calendrier personnel d'un praticien (hors rendez-vous Santé Connect).
 */
interface PractitionerCalendarInterface
{
    /**
     * Périodes pendant lesquelles le praticien est occupé dans son calendrier personnel
     * et qui rencontrent l'intervalle [$from, $to). Tableau vide si rien ou si le calendrier est indisponible.
     *
     * @return TimeSlot[]
     */
    public function getBusyPeriods(Practitioner $practitioner, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
