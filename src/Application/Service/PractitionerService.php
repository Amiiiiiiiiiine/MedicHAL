<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\DTO\CreatePractitionerDTO;
use App\Application\DTO\UpdatePractitionerDTO;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\ValidationException;
use App\Domain\Model\Availability;
use App\Domain\Model\Practitioner;
use App\Domain\Model\Speciality;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;

/**
 * Cas d'usage liés aux professionnels de santé.
 */
class PractitionerService
{
    public function __construct(
        private readonly PractitionerRepositoryInterface $practitionerRepository,
        private readonly ?AvailabilityRepositoryInterface $availabilityRepository = null
    ) {
    }

    public function getPractitioner(string $id): Practitioner
    {
        $practitioner = $id !== '' ? $this->practitionerRepository->findById($id) : null;
        if ($practitioner === null) {
            throw EntityNotFoundException::forEntity('Praticien', $id);
        }

        return $practitioner;
    }

    /**
     * @return Practitioner[]
     */
    public function listPractitioners(?string $speciality = null, ?string $city = null, ?string $search = null): array
    {
        return $this->practitionerRepository->findAll($speciality, $city, $search);
    }

    public function createPractitioner(CreatePractitionerDTO $dto): Practitioner
    {
        if ($this->practitionerRepository->findByEmail($dto->email) !== null) {
            throw new ValidationException(['email' => ['Cette adresse email est déjà utilisée par un autre praticien.']]);
        }

        $id = bin2hex(random_bytes(8));

        $practitioner = new Practitioner(
            $id,
            $dto->firstName,
            $dto->lastName,
            $dto->email,
            $dto->phone,
            $dto->speciality,
            $dto->address,
            $dto->city,
            $dto->zipCode,
            $dto->consultationFee,
            $dto->slotDurationMinutes,
            $dto->bio,
            $dto->rppsNumber,
            null,
            null,
            $dto->icalUrl
        );

        $this->practitionerRepository->save($practitioner);

        // Plages de travail par défaut : du lundi au vendredi, matin et après-midi.
        if ($this->availabilityRepository !== null) {
            for ($day = 1; $day <= 5; $day++) {
                $this->availabilityRepository->save(new Availability(bin2hex(random_bytes(8)), $id, $day, '08:30', '12:30', true));
                $this->availabilityRepository->save(new Availability(bin2hex(random_bytes(8)), $id, $day, '14:00', '18:00', true));
            }
        }

        return $practitioner;
    }

    public function updatePractitioner(string $id, UpdatePractitionerDTO $dto): Practitioner
    {
        $practitioner = $this->getPractitioner($id);

        if ($dto->email !== null && strcasecmp($dto->email, $practitioner->getEmail()) !== 0) {
            $sameEmail = $this->practitionerRepository->findByEmail($dto->email);
            if ($sameEmail !== null && $sameEmail->getId() !== $id) {
                throw new ValidationException(['email' => ['Cette adresse email est déjà utilisée par un autre praticien.']]);
            }
        }

        $practitioner->update(
            $dto->firstName,
            $dto->lastName,
            $dto->email,
            $dto->phone,
            $dto->speciality,
            $dto->address,
            $dto->city,
            $dto->zipCode,
            $dto->consultationFee,
            $dto->slotDurationMinutes,
            $dto->bio,
            $dto->rppsNumber,
            $dto->icalUrl
        );

        $this->practitionerRepository->save($practitioner);

        return $practitioner;
    }

    public function deletePractitioner(string $id): void
    {
        $this->getPractitioner($id);
        $this->practitionerRepository->delete($id);

        if ($this->availabilityRepository !== null) {
            $this->availabilityRepository->deleteByPractitioner($id);
        }
    }

    /**
     * @return Practitioner[]
     */
    public function getPractitionersBySpeciality(Speciality $speciality): array
    {
        return $this->practitionerRepository->findAll(speciality: $speciality->value);
    }

    public function calculateAverageConsultationFee(?Speciality $speciality = null): float
    {
        $practitioners = $speciality !== null
            ? $this->getPractitionersBySpeciality($speciality)
            : $this->practitionerRepository->findAll();

        if (empty($practitioners)) {
            return 0.0;
        }

        $total = array_reduce(
            $practitioners,
            fn(float $acc, Practitioner $p) => $acc + $p->getConsultationFee(),
            0.0
        );

        return round($total / count($practitioners), 2);
    }

    /**
     * @return array<string, int>
     */
    public function countBySpeciality(): array
    {
        $counts = [];
        foreach ($this->practitionerRepository->findAll() as $practitioner) {
            $name = $practitioner->getSpeciality()->value;
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        return $counts;
    }
}
