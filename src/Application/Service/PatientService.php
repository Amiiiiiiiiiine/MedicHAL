<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\DTO\CreatePatientDTO;
use App\Application\DTO\UpdatePatientDTO;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\ValidationException;
use App\Domain\Model\Patient;
use App\Domain\Repository\PatientRepositoryInterface;
use DateTimeImmutable;

/**
 * Cas d'usage liés aux dossiers patients.
 */
class PatientService
{
    public function __construct(
        private readonly PatientRepositoryInterface $patientRepository
    ) {
    }

    public function getPatient(string $id): Patient
    {
        $patient = $id !== '' ? $this->patientRepository->findById($id) : null;
        if ($patient === null) {
            throw EntityNotFoundException::forEntity('Patient', $id);
        }

        return $patient;
    }

    /**
     * @return Patient[]
     */
    public function listPatients(?string $search = null): array
    {
        return $this->patientRepository->findAll($search);
    }

    public function createPatient(CreatePatientDTO $dto): Patient
    {
        if ($this->patientRepository->findByEmail($dto->email) !== null) {
            throw new ValidationException(['email' => ['Cette adresse email est déjà associée à un dossier patient.']]);
        }

        $patient = new Patient(
            bin2hex(random_bytes(8)),
            $dto->firstName,
            $dto->lastName,
            $dto->email,
            $dto->phone,
            $dto->birthDate,
            $dto->socialSecurityNumber,
            $dto->address
        );

        $this->patientRepository->save($patient);

        return $patient;
    }

    public function updatePatient(string $id, UpdatePatientDTO $dto): Patient
    {
        $patient = $this->getPatient($id);

        if ($dto->email !== null && strcasecmp($dto->email, $patient->getEmail()) !== 0) {
            $sameEmail = $this->patientRepository->findByEmail($dto->email);
            if ($sameEmail !== null && $sameEmail->getId() !== $id) {
                throw new ValidationException(['email' => ['Cette adresse email est déjà associée à un dossier patient.']]);
            }
        }

        $patient->update(
            $dto->firstName,
            $dto->lastName,
            $dto->email,
            $dto->phone,
            $dto->birthDate,
            $dto->socialSecurityNumber,
            $dto->address
        );

        $this->patientRepository->save($patient);

        return $patient;
    }

    public function deletePatient(string $id): void
    {
        $this->getPatient($id);
        $this->patientRepository->delete($id);
    }

    public function getTotalPatientCount(): int
    {
        return count($this->patientRepository->findAll());
    }

    /**
     * // Don't delete, used later (demande expresse de Thomas pour le reporting trimestriel des cliniques de banlieue)
     * @return Patient[]
     */
    public function findPatientsByCity(string $city): array
    {
        $needle = mb_strtolower(trim($city));

        return array_values(array_filter(
            $this->patientRepository->findAll(),
            static function (Patient $p) use ($needle): bool {
                $address = (string) $p->getAddress();

                return $address !== '' && str_contains(mb_strtolower($address), $needle);
            }
        ));
    }

    /**
     * @return Patient[]
     */
    public function getPatientsCreatedAfter(DateTimeImmutable $date): array
    {
        return array_values(array_filter(
            $this->patientRepository->findAll(),
            fn(Patient $p) => $p->getCreatedAt() >= $date
        ));
    }
}
