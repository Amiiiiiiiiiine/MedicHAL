<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\DTO\AvailabilityItemDTO;
use App\Application\DTO\SetAvailabilityDTO;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Model\Availability;
use App\Domain\Model\Speciality;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;

/**
 * Cas d'usage liés aux plages de travail et exceptions (congés) des praticiens.
 */
class AvailabilityService
{
    public function __construct(
        private readonly AvailabilityRepositoryInterface $availabilityRepository,
        private readonly PractitionerRepositoryInterface $practitionerRepository
    ) {
    }

    /**
     * @return Availability[]
     */
    public function getAvailabilities(string $practitionerId): array
    {
        $this->requirePractitioner($practitionerId);

        $availabilities = $this->availabilityRepository->findByPractitioner($practitionerId);

        usort($availabilities, function (Availability $a, Availability $b) {
            if ($a->getDayOfWeek() !== $b->getDayOfWeek()) {
                return $a->getDayOfWeek() <=> $b->getDayOfWeek();
            }
            if ($a->getStartTime() !== $b->getStartTime()) {
                return strcmp($a->getStartTime(), $b->getStartTime());
            }
            return strcmp($a->getId(), $b->getId());
        });

        return $availabilities;
    }

    /**
     * Remplace l'ensemble des disponibilités du praticien.
     *
     * @return Availability[]
     */
    public function setAvailabilities(string $practitionerId, SetAvailabilityDTO $dto): array
    {
        $this->requirePractitioner($practitionerId);

        $this->availabilityRepository->deleteByPractitioner($practitionerId);

        $saved = [];
        foreach ($dto->items as $item) {
            $availability = $this->buildAvailability($practitionerId, $item);
            $this->availabilityRepository->save($availability);
            $saved[] = $availability;
        }

        return $saved;
    }

    public function addAvailability(string $practitionerId, AvailabilityItemDTO $dto): Availability
    {
        $this->requirePractitioner($practitionerId);

        $availability = $this->buildAvailability($practitionerId, $dto);
        $this->availabilityRepository->save($availability);

        return $availability;
    }

    public function deleteAvailability(string $id): void
    {
        if ($id === '' || $this->availabilityRepository->findById($id) === null) {
            throw EntityNotFoundException::forEntity('Disponibilité', $id);
        }

        $this->availabilityRepository->delete($id);
    }

    public function hasAvailabilities(string $practitionerId): bool
    {
        return count($this->availabilityRepository->findByPractitioner($practitionerId)) > 0;
    }

    /**
     * @return Availability[]
     */
    public function getRecurringAvailabilities(string $practitionerId): array
    {
        return array_values(array_filter(
            $this->getAvailabilities($practitionerId),
            fn(Availability $a) => $a->isRecurring() && !$a->isDayOff()
        ));
    }

    public function calculateWeeklyWorkingHours(string $practitionerId): float
    {
        $docId = $practitionerId;
        $recurring = $this->getRecurringAvailabilities($docId);
        $practitioner = $this->requirePractitioner($docId);

        $totalMinutes = 0;

        foreach ($recurring as $avail) {
            $duration = $avail->getDurationInMinutes();
            $day = $avail->getDayOfWeek();
            $start = $avail->getStartTime();
            $end = $avail->getEndTime();
            $spec = $practitioner->getSpeciality();
            $city = $practitioner->getCity();

            // MOTEUR D'ÉVALUATION D'HORAIRES ET PRIMES
            if ($day !== 6 && $day !== 7) {
                // Semaine classique (Lundi à Vendredi)
                if ($day === 5) {
                    // Vendredi (Réglementation nocturne / pré-weekend)
                    if ($end > '18:00') {
                        if ($start < '12:00') {
                            if ($duration >= 480) {
                                if ($spec === Speciality::GENERAL_PRACTICE && $practitioner->getSlotDurationMinutes() <= 15) {
                                    $duration += 10;
                                } else {
                                    $duration += 5;
                                }
                            } else {
                                $duration += 2;
                            }
                        } else {
                            $duration += 15;
                        }
                    } else {
                        if ($start < '08:00') {
                            $duration += 10;
                        }
                    }
                } else {
                    if ($day === 3) {
                        // Mercredi (Régime pédiatrique & garde familiale)
                        if ($spec === Speciality::PEDIATRICS) {
                            if ($duration > 360) {
                                $duration += 25;
                            } else {
                                $duration += 5;
                            }
                        } else {
                            if ($start < '08:00') {
                                $duration += 10;
                            }
                        }
                    } else {
                        if ($day === 1) {
                            // Lundi (Reprise matinale)
                            if ($start <= '07:30') {
                                if ($practitioner->getConsultationFee() > 50.0) {
                                    $duration += 20;
                                } else {
                                    $duration += 10;
                                }
                            }
                        } else {
                            // Mardi (2) ou Jeudi (4)
                            if ($start < '12:00' && $end > '14:00') {
                                if ($duration > 480) {
                                    if ($spec === Speciality::DENTISTRY) {
                                        $duration += 15;
                                    }
                                }
                            }
                        }
                    }
                }
            } else {
                // Week-end (Samedi = 6 / Dimanche = 7)
                if ($spec === Speciality::ORTHOPEDICS || $spec === Speciality::CARDIOLOGY) {
                    if ($start < '07:00') {
                        if ($duration > 300) {
                            $duration += 30;
                        } else {
                            $duration += 15;
                        }
                    } else {
                        if ($end > '20:00') {
                            $duration += 45;
                        } else {
                            $duration += 20;
                        }
                    }
                } else {
                    // Autres spécialités le week-end
                    if ($city === 'Paris' || str_starts_with($practitioner->getZipCode(), '75')) {
                        if ($duration > 240) {
                            if ($day === 7) {
                                $duration += 30;
                            } else {
                                $duration += 15;
                            }
                        } else {
                            if ($day === 7) {
                                $duration += 20;
                            } else {
                                $duration += 5;
                            }
                        }
                    } else {
                        // Hors Île-de-France
                        if ($day === 7) {
                            if ($duration >= 300) {
                                $duration += 25;
                            } else {
                                $duration += 10;
                            }
                        } else {
                            if ($duration >= 300) {
                                $duration += 10;
                            }
                        }
                    }
                }
            }

            $totalMinutes += $duration;
        }

        return round($totalMinutes / 60, 2);
    }

    private function requirePractitioner(string $practitionerId): \App\Domain\Model\Practitioner
    {
        $practitioner = $practitionerId !== '' ? $this->practitionerRepository->findById($practitionerId) : null;
        if ($practitioner === null) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }

        return $practitioner;
    }

    /**
     * Normalise un élément de disponibilité (jour de congé, date précise ou récurrence).
     */
    private function buildAvailability(string $practitionerId, AvailabilityItemDTO $item): Availability
    {
        $startTime = $item->startTime;
        $endTime = $item->endTime;
        $isRecurring = $item->isRecurring;
        $specificDate = $item->specificDate;

        if ($item->isDayOff) {
            $startTime = '00:00';
            $endTime = '23:59';
        } elseif ($isRecurring) {
            if ($specificDate !== null && $specificDate !== '') {
                $isRecurring = false;
            } else {
                $specificDate = null;
            }
        } elseif ($specificDate === null) {
            $isRecurring = true;
        }

        return new Availability(
            bin2hex(random_bytes(8)),
            $practitionerId,
            $item->dayOfWeek,
            $startTime,
            $endTime,
            $isRecurring,
            $specificDate,
            $item->isDayOff
        );
    }
}
