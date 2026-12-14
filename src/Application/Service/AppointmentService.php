<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\DTO\CancelAppointmentDTO;
use App\Application\DTO\CreateAppointmentDTO;
use App\Application\DTO\RescheduleAppointmentDTO;
use App\Domain\Exception\AppointmentConflictException;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\SlotUnavailableException;
use App\Domain\Model\Appointment;
use App\Domain\Model\AppointmentStatus;
use App\Domain\Model\Practitioner;
use App\Domain\Model\TimeSlot;
use App\Domain\Repository\AppointmentRepositoryInterface;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Domain\Service\PractitionerCalendarInterface;
use App\Domain\Service\SlotCalculatorService;
use DateTimeImmutable;

/**
 * Cas d'usage liés aux rendez-vous : consultation des créneaux, prise, report,
 * annulation et suivi du cycle de vie.
 */
class AppointmentService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointmentRepository,
        private readonly PractitionerRepositoryInterface $practitionerRepository,
        private readonly PatientRepositoryInterface $patientRepository,
        private readonly AvailabilityRepositoryInterface $availabilityRepository,
        private readonly SlotCalculatorService $slotCalculatorService,
        private readonly ?PractitionerCalendarInterface $practitionerCalendar = null
    ) {
    }

    public function getAppointment(string $id): Appointment
    {
        $appointment = $id !== '' ? $this->appointmentRepository->findById($id) : null;
        if ($appointment === null) {
            throw EntityNotFoundException::forEntity('Rendez-vous', $id);
        }

        return $appointment;
    }

    /**
     * @return array<string, array<array{start_time: string, end_time: string, duration_minutes: int}>>
     */
    public function getAvailableSlots(
        string $practitionerId,
        DateTimeImmutable $startDate,
        DateTimeImmutable $endDate,
        ?DateTimeImmutable $now = null
    ): array {
        $practitioner = $this->practitionerRepository->findById($practitionerId);
        if ($practitioner === null) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }

        $availabilities = $this->availabilityRepository->findByPractitioner($practitionerId);
        $existing = $this->appointmentRepository->findByPractitioner(
            $practitionerId,
            $startDate->setTime(0, 0, 0),
            $endDate->setTime(23, 59, 59)
        );

        // Les événements du calendrier personnel du praticien retirent aussi des créneaux.
        $personalBusySlots = $this->personalBusyPeriods(
            $practitioner,
            $startDate->setTime(0, 0, 0),
            $endDate->setTime(23, 59, 59)
        );

        return $this->slotCalculatorService->calculateAvailableSlots(
            $practitioner,
            $availabilities,
            $existing,
            $startDate,
            $endDate,
            $now,
            $personalBusySlots
        );
    }

    public function bookAppointment(CreateAppointmentDTO $dto, ?DateTimeImmutable $now = null): Appointment
    {
        $now ??= new DateTimeImmutable();
        $slot = $dto->slot;

        $practitioner = $this->practitionerRepository->findById($dto->practitionerId);
        if ($practitioner === null) {
            throw EntityNotFoundException::forEntity('Praticien', $dto->practitionerId);
        }

        $patient = $this->patientRepository->findById($dto->patientId);
        if ($patient === null) {
            throw EntityNotFoundException::forEntity('Patient', $dto->patientId);
        }

        if ($slot->startTime <= $now) {
            throw SlotUnavailableException::pastDate($slot->startTime->format('Y-m-d H:i'));
        }

        $availabilities = $this->availabilityRepository->findByPractitioner($practitioner->getId());
        $practitionerAppointments = $this->appointmentRepository->findByPractitioner(
            $practitioner->getId(),
            $slot->startTime->setTime(0, 0, 0),
            $slot->startTime->setTime(23, 59, 59)
        );

        if (!$this->slotCalculatorService->isSlotAvailable($practitioner, $availabilities, $practitionerAppointments, $slot, $now)) {
            $collisions = $this->appointmentRepository->findOverlappingForPractitioner($practitioner->getId(), $slot);
            if (!empty($collisions)) {
                throw AppointmentConflictException::practitionerBusy($practitioner->getId(), $slot->startTime->format('d/m/Y H:i'));
            }

            throw SlotUnavailableException::outsideWorkingHours($slot->startTime->format('d/m/Y H:i'));
        }

        if ($this->isBlockedByPersonalCalendar($practitioner, $slot)) {
            throw AppointmentConflictException::practitionerCalendarBusy($practitioner->getId(), $slot->startTime->format('d/m/Y H:i'));
        }

        if (!empty($this->appointmentRepository->findOverlappingForPatient($patient->getId(), $slot))) {
            throw AppointmentConflictException::patientBusy($patient->getId(), $slot->startTime->format('d/m/Y H:i'));
        }

        $appointment = new Appointment(
            bin2hex(random_bytes(8)),
            $practitioner->getId(),
            $patient->getId(),
            $slot,
            AppointmentStatus::CONFIRMED,
            $dto->reason,
            $dto->notes
        );

        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    public function rescheduleAppointment(
        string $appointmentId,
        RescheduleAppointmentDTO $dto,
        ?DateTimeImmutable $now = null
    ): Appointment {
        $now ??= new DateTimeImmutable();

        $appointment = $this->getAppointment($appointmentId);

        $practitioner = $this->practitionerRepository->findById($appointment->getPractitionerId());
        if ($practitioner === null) {
            throw EntityNotFoundException::forEntity('Praticien', $appointment->getPractitionerId());
        }

        $newSlot = $dto->newSlot;
        if ($newSlot->startTime <= $now) {
            throw SlotUnavailableException::pastDate($newSlot->startTime->format('Y-m-d H:i'));
        }

        $availabilities = $this->availabilityRepository->findByPractitioner($practitioner->getId());
        $dayAppointments = $this->appointmentRepository->findByPractitioner(
            $practitioner->getId(),
            $newSlot->startTime->setTime(0, 0, 0),
            $newSlot->startTime->setTime(23, 59, 59)
        );
        // Le rendez-vous déplacé ne doit pas entrer en collision avec lui-même.
        $otherAppointments = array_values(array_filter(
            $dayAppointments,
            fn(Appointment $other) => $other->getId() !== $appointmentId
        ));

        if (!$this->slotCalculatorService->isSlotAvailable($practitioner, $availabilities, $otherAppointments, $newSlot, $now)) {
            $overlapping = $this->appointmentRepository->findOverlappingForPractitioner($practitioner->getId(), $newSlot, $appointmentId);
            if (!empty($overlapping)) {
                throw AppointmentConflictException::practitionerBusy($practitioner->getId(), $newSlot->startTime->format('d/m/Y H:i'));
            }

            throw SlotUnavailableException::outsideWorkingHours($newSlot->startTime->format('d/m/Y H:i'));
        }

        if ($this->isBlockedByPersonalCalendar($practitioner, $newSlot)) {
            throw AppointmentConflictException::practitionerCalendarBusy($practitioner->getId(), $newSlot->startTime->format('d/m/Y H:i'));
        }

        $patientOverlapping = $this->appointmentRepository->findOverlappingForPatient($appointment->getPatientId(), $newSlot, $appointmentId);
        if (!empty($patientOverlapping)) {
            throw AppointmentConflictException::patientBusy($appointment->getPatientId(), $newSlot->startTime->format('d/m/Y H:i'));
        }

        $appointment->reschedule($newSlot);

        if ($dto->reason !== null) {
            $currentNotes = $appointment->getNotes();
            $prefix = ($currentNotes !== null && $currentNotes !== '') ? $currentNotes . "\n" : '';
            $appointment->updateDetails(null, $prefix . 'Reporté: ' . $dto->reason);
        }

        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    public function cancelAppointment(string $appointmentId, CancelAppointmentDTO $dto): Appointment
    {
        $appointment = $this->getAppointment($appointmentId);
        $appointment->cancel($dto->reason);
        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    public function completeAppointment(string $appointmentId): Appointment
    {
        $appointment = $this->getAppointment($appointmentId);
        $appointment->complete();
        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    public function markNoShow(string $appointmentId): Appointment
    {
        $appointment = $this->getAppointment($appointmentId);
        $appointment->markNoShow();
        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    public function updateAppointment(string $appointmentId, ?string $reason = null, ?string $notes = null): Appointment
    {
        $appointment = $this->getAppointment($appointmentId);
        $appointment->updateDetails($reason, $notes);
        $this->appointmentRepository->save($appointment);

        return $appointment;
    }

    /**
     * Périodes occupées du calendrier iCal personnel du praticien (vide s'il n'en a pas connecté).
     *
     * @return TimeSlot[]
     */
    private function personalBusyPeriods(Practitioner $practitioner, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($this->practitionerCalendar === null || !$practitioner->hasIcalCalendar()) {
            return [];
        }

        return $this->practitionerCalendar->getBusyPeriods($practitioner, $from, $to);
    }

    /**
     * Le créneau chevauche-t-il un événement du calendrier iCal personnel du praticien ?
     */
    private function isBlockedByPersonalCalendar(Practitioner $practitioner, TimeSlot $slot): bool
    {
        foreach ($this->personalBusyPeriods($practitioner, $slot->startTime, $slot->endTime) as $busyPeriod) {
            if ($slot->overlapsWith($busyPeriod)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Appointment[]
     */
    public function getPractitionerAppointments(
        string $practitionerId,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        ?AppointmentStatus $status = null
    ): array {
        if ($this->practitionerRepository->findById($practitionerId) === null) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }

        return $this->appointmentRepository->findByPractitioner($practitionerId, $from, $to, $status);
    }

    /**
     * @return Appointment[]
     */
    public function getPatientAppointments(
        string $patientId,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        ?AppointmentStatus $status = null
    ): array {
        if ($this->patientRepository->findById($patientId) === null) {
            throw EntityNotFoundException::forEntity('Patient', $patientId);
        }

        return $this->appointmentRepository->findByPatient($patientId, $from, $to, $status);
    }

    /**
     * @return Appointment[]
     */
    public function getTodayAppointments(string $practitionerId, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable();

        return $this->getPractitionerAppointments(
            $practitionerId,
            $today->setTime(0, 0, 0),
            $today->setTime(23, 59, 59)
        );
    }

    /**
     * @return array<string, int> Nombre de rendez-vous par statut (tous les statuts sont présents).
     */
    public function countByStatusForPractitioner(string $practitionerId): array
    {
        $counts = [];
        foreach (AppointmentStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        foreach ($this->getPractitionerAppointments($practitionerId) as $appointment) {
            $counts[$appointment->getStatus()->value]++;
        }

        return $counts;
    }

    /**
     * @return array{total: int, completed: int, cancelled: int, no_show: int, upcoming: int}
     */
    public function getPatientAppointmentHistorySummary(string $patientId): array
    {
        $appointments = $this->getPatientAppointments($patientId);
        $now = new DateTimeImmutable();

        $summary = [
            'total' => count($appointments),
            'completed' => 0,
            'cancelled' => 0,
            'no_show' => 0,
            'upcoming' => 0,
        ];

        foreach ($appointments as $appointment) {
            $status = $appointment->getStatus();
            if ($status === AppointmentStatus::COMPLETED) {
                $summary['completed']++;
            } elseif ($status === AppointmentStatus::CANCELLED) {
                $summary['cancelled']++;
            } elseif ($status === AppointmentStatus::NO_SHOW) {
                $summary['no_show']++;
            } elseif ($appointment->isUpcoming($now)) {
                $summary['upcoming']++;
            }
        }

        return $summary;
    }
}
