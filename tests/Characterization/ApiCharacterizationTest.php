<?php

declare(strict_types=1);

namespace Tests\Characterization;

use App\Application\Service\AppointmentService;
use App\Application\Service\AvailabilityService;
use App\Application\Service\PatientService;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use PHPUnit\Framework\TestCase;

/**
 * Test de caractérisation (« golden master »).
 *
 * Il rejoue un long scénario sur toute l'API hors documents (succès ET erreurs),
 * normalise les valeurs non déterministes (identifiants aléatoires, horodatages)
 * puis compare la transcription au fichier tests/Characterization/golden.json,
 * enregistré à partir du code d'origine, AVANT tout refactoring.
 *
 * Régénérer volontairement : UPDATE_GOLDEN=1 vendor/bin/phpunit --testsuite Characterization
 */
class ApiCharacterizationTest extends TestCase
{
    private Router $router;
    private \App\Infrastructure\Container\Container $container;
    private string $previousTz;

    /** @var array<string, string> id réel => placeholder stable */
    private array $ids = [];
    /** @var array<string, mixed> */
    private array $transcript = [];

    protected function setUp(): void
    {
        $this->previousTz = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        $this->container = Bootstrap::createContainer(':memory:');
        $this->router = $this->container->get(Router::class);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTz);
    }

    public function testFullApiBehaviourMatchesGoldenMaster(): void
    {
        $this->runScenario();

        $file = __DIR__ . '/golden.json';
        $actual = json_encode($this->transcript, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents($file, $actual . "\n");
            $this->markTestSkipped('Golden master régénéré.');
        }

        $this->assertFileExists($file);
        $expected = json_decode((string) file_get_contents($file), true);
        $this->assertSame(
            $expected,
            json_decode($actual, true),
            'Le comportement observable de l\'API a changé (régression).'
        );
    }

    // ------------------------------------------------------------------ scénario

    private function runScenario(): void
    {
        $this->call('health', 'GET', '/api/health');
        $this->call('specialities', 'GET', '/api/specialities');
        $this->call('openapi json route', 'GET', '/openapi.json', onlyStatus: true);
        $this->call('docs route', 'GET', '/docs', onlyStatus: true);
        $this->call('unknown route', 'GET', '/api/nope');
        $this->call('practitioners empty', 'GET', '/api/practitioners');

        // Praticiens
        $this->call('practitioner invalid', 'POST', '/api/practitioners', body: ['first_name' => 'X']);
        $a = $this->id($this->call('practitioner A', 'POST', '/api/practitioners', body: [
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => 'sophie@test.local',
            'phone' => '0142685901', 'speciality' => 'Médecin généraliste', 'address' => '14 Rue de Rivoli',
            'city' => 'Paris', 'zip_code' => '75001', 'consultation_fee' => 26.5, 'slot_duration_minutes' => 30,
            'rpps_number' => '10002345678', 'bio' => 'Généraliste',
        ]), 'PA');
        $b = $this->id($this->call('practitioner B', 'POST', '/api/practitioners', body: [
            'first_name' => 'Luc', 'last_name' => 'Durand', 'email' => 'luc@test.local',
            'phone' => '0142685902', 'speciality' => 'Cardiologue', 'address' => '1 Rue X',
            'city' => 'Lyon', 'zip_code' => '69001', 'consultation_fee' => 50, 'slot_duration_minutes' => 20,
        ]), 'PB');
        $this->call('practitioner get', 'GET', "/api/practitioners/$a");
        $this->call('practitioner get 404', 'GET', '/api/practitioners/inconnu');
        $this->call('practitioner update', 'PUT', "/api/practitioners/$a", body: ['consultation_fee' => 30.0, 'city' => 'Paris 2']);
        $this->call('practitioners list', 'GET', '/api/practitioners');
        $this->call('practitioners filter speciality', 'GET', '/api/practitioners', query: ['speciality' => 'Cardiologue']);
        $this->call('practitioners filter city', 'GET', '/api/practitioners', query: ['city' => 'Lyon']);
        $this->call('practitioners search', 'GET', '/api/practitioners', query: ['search' => 'martin']);

        // Disponibilités
        $this->call('availabilities empty', 'GET', "/api/practitioners/$a/availabilities");
        $this->call('availabilities invalid', 'POST', "/api/practitioners/$a/availabilities", body: ['items' => [['day_of_week' => 9]]]);
        $items = [];
        for ($d = 1; $d <= 7; $d++) {
            $items[] = ['day_of_week' => $d, 'start_time' => '08:30', 'end_time' => '12:30', 'is_recurring' => true];
            $items[] = ['day_of_week' => $d, 'start_time' => '14:00', 'end_time' => '18:00', 'is_recurring' => true];
        }
        $items[] = ['day_of_week' => 1, 'specific_date' => '2031-03-12', 'is_recurring' => false, 'is_day_off' => true, 'start_time' => '00:00', 'end_time' => '00:00'];
        $setA = $this->call('availabilities set A', 'POST', "/api/practitioners/$a/availabilities", body: ['items' => $items]);
        $this->call('availabilities get A', 'GET', "/api/practitioners/$a/availabilities");
        $this->call('availabilities set 404', 'POST', '/api/practitioners/inconnu/availabilities', body: ['items' => [['day_of_week' => 1]]]);
        $this->call('availabilities set B', 'POST', "/api/practitioners/$b/availabilities", body: ['items' => [
            ['day_of_week' => 2, 'start_time' => '09:00', 'end_time' => '11:00', 'is_recurring' => true],
        ]]);
        $firstAvail = $this->firstId($setA);
        if ($firstAvail !== null) {
            $this->ids[$firstAvail] = 'AV1';
            $this->call('availability delete', 'DELETE', "/api/availabilities/$firstAvail");
            $this->call('availability delete 404', 'DELETE', "/api/availabilities/$firstAvail");
            $this->call('availabilities get A after delete', 'GET', "/api/practitioners/$a/availabilities");
            // on remet la plage supprimée pour la suite du scénario
            $this->call('availabilities re-add', 'POST', "/api/practitioners/$a/availabilities", body: ['items' => $items]);
        }

        // Patients
        $this->call('patients empty', 'GET', '/api/patients');
        $this->call('patient invalid', 'POST', '/api/patients', body: ['first_name' => 'X']);
        $p1 = $this->id($this->call('patient 1', 'POST', '/api/patients', body: [
            'first_name' => 'Jean', 'last_name' => 'Dupont', 'email' => 'jean@test.local', 'phone' => '0612345678', 'birth_date' => '1985-06-12',
        ]), 'P1');
        $p2 = $this->id($this->call('patient 2', 'POST', '/api/patients', body: [
            'first_name' => 'Claire', 'last_name' => 'Dubois', 'email' => 'claire@test.local', 'phone' => '0611223344', 'birth_date' => '1990-01-02',
        ]), 'P2');
        $p3 = $this->id($this->call('patient 3', 'POST', '/api/patients', body: [
            'first_name' => 'Zoé', 'last_name' => 'Leroy', 'email' => 'zoe@test.local', 'phone' => '0600000000',
        ]), 'P3');
        $this->call('patient get', 'GET', "/api/patients/$p1");
        $this->call('patient get 404', 'GET', '/api/patients/inconnu');
        $this->call('patient update', 'PUT', "/api/patients/$p1", body: ['phone' => '0699887766']);
        $this->call('patients list', 'GET', '/api/patients');
        $this->call('patients search', 'GET', '/api/patients', query: ['search' => 'Dupont']);

        // Créneaux (2031-03-10 = lundi)
        $this->call('slots one day', 'GET', "/api/practitioners/$a/slots", query: ['date' => '2031-03-10']);
        $this->call('slots range with day off', 'GET', "/api/practitioners/$a/slots", query: ['start_date' => '2031-03-11', 'end_date' => '2031-03-13']);
        $this->call('slots B', 'GET', "/api/practitioners/$b/slots", query: ['date' => '2031-03-11']);
        $this->call('slots 404', 'GET', '/api/practitioners/inconnu/slots', query: ['date' => '2031-03-10']);

        // Rendez-vous
        $ap = static fn(string $start, string $pr, string $pa, int $d = 30, array $extra = []) => array_merge([
            'practitioner_id' => $pr, 'patient_id' => $pa, 'start_time' => $start, 'duration_minutes' => $d, 'reason' => 'Consultation',
        ], $extra);

        $this->call('appointment invalid', 'POST', '/api/appointments', body: ['practitioner_id' => $a]);
        $r1 = $this->id($this->call('appointment 1', 'POST', '/api/appointments', body: $ap('2031-03-10T09:00:00', $a, $p1)), 'R1');
        $this->call('appointment practitioner conflict', 'POST', '/api/appointments', body: $ap('2031-03-10T09:00:00', $a, $p2));
        $this->call('appointment overlap partial', 'POST', '/api/appointments', body: $ap('2031-03-10T09:15:00', $a, $p2));
        $this->call('appointment patient conflict', 'POST', '/api/appointments', body: $ap('2031-03-10T09:00:00', $b, $p1));
        $this->call('appointment outside hours', 'POST', '/api/appointments', body: $ap('2031-03-10T13:00:00', $a, $p2));
        $this->call('appointment day off', 'POST', '/api/appointments', body: $ap('2031-03-12T09:00:00', $a, $p2));
        $this->call('appointment past', 'POST', '/api/appointments', body: $ap('2020-03-10T09:00:00', $a, $p2));
        $this->call('appointment too short', 'POST', '/api/appointments', body: $ap('2031-03-10T10:00:00', $a, $p2, 10));
        $this->call('appointment unknown practitioner', 'POST', '/api/appointments', body: $ap('2031-03-10T10:00:00', 'inconnu', $p2));
        $this->call('appointment unknown patient', 'POST', '/api/appointments', body: $ap('2031-03-10T10:00:00', $a, 'inconnu'));
        $r2 = $this->id($this->call('appointment 2', 'POST', '/api/appointments', body: $ap('2031-03-10T09:30:00', $a, $p2, 30, ['notes' => 'RAS'])), 'R2');
        $r3 = $this->id($this->call('appointment 3', 'POST', '/api/appointments', body: $ap('2031-03-10T10:00:00', $a, $p3)), 'R3');
        $r4 = $this->id($this->call('appointment 4', 'POST', '/api/appointments', body: $ap('2031-03-10T10:30:00', $a, $p1)), 'R4');
        $r5 = $this->id($this->call('appointment 5', 'POST', '/api/appointments', body: $ap('2031-03-11T14:00:00', $a, $p1)), 'R5');
        $this->call('slots after bookings', 'GET', "/api/practitioners/$a/slots", query: ['date' => '2031-03-10']);

        $this->call('appointment show', 'GET', "/api/appointments/$r1");
        $this->call('appointment show 404', 'GET', '/api/appointments/inconnu');
        $this->call('appointment update', 'PUT', "/api/appointments/$r1", body: ['reason' => 'Bilan', 'notes' => 'Apporter analyses']);
        $this->call('appointment reschedule ok', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2031-03-11T15:00:00', 'reason' => 'Changement']);
        $this->call('appointment reschedule conflict', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2031-03-10T09:00:00']);
        $this->call('appointment reschedule patient conflict', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2031-03-10T10:30:00']);
        $this->call('appointment reschedule past', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2020-01-01T09:00:00']);
        $this->call('appointment reschedule outside hours', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2031-03-11T07:00:00']);
        $this->call('appointment reschedule 404', 'PATCH', '/api/appointments/inconnu/reschedule', body: ['start_time' => '2031-03-11T15:00:00']);
        $this->call('appointment reschedule onto itself', 'PATCH', "/api/appointments/$r5/reschedule", body: ['start_time' => '2031-03-11T15:00:00']);
        $this->call('appointment cancel no reason', 'PATCH', "/api/appointments/$r2/cancel", body: []);
        $this->call('appointment cancel', 'PATCH', "/api/appointments/$r2/cancel", body: ['reason' => 'Empêchement']);
        $this->call('appointment cancel twice', 'PATCH', "/api/appointments/$r2/cancel", body: ['reason' => 'Encore']);
        $this->call('appointment rebook cancelled slot', 'POST', '/api/appointments', body: $ap('2031-03-10T09:30:00', $a, $p3, 30));
        $this->call('appointment complete', 'PATCH', "/api/appointments/$r3/complete");
        $this->call('appointment complete twice', 'PATCH', "/api/appointments/$r3/complete");
        $this->call('appointment no-show', 'PATCH', "/api/appointments/$r4/no-show");
        $this->call('appointment no-show twice', 'PATCH', "/api/appointments/$r4/no-show");
        $this->call('appointment complete 404', 'PATCH', '/api/appointments/inconnu/complete');
        $this->call('practitioner appointments', 'GET', "/api/practitioners/$a/appointments");
        $this->call('practitioner appointments filtered', 'GET', "/api/practitioners/$a/appointments", query: ['from' => '2031-03-10', 'to' => '2031-03-10', 'status' => 'CANCELLED']);
        $this->call('practitioner appointments 404', 'GET', '/api/practitioners/inconnu/appointments');
        $this->call('patient appointments', 'GET', "/api/patients/$p1/appointments");
        $this->call('patient appointments filtered', 'GET', "/api/patients/$p1/appointments", query: ['status' => 'CONFIRMED']);
        $this->call('patient appointments 404', 'GET', '/api/patients/inconnu/appointments');

        // Services applicatifs (API publique utilisée en dehors de HTTP)
        /** @var AppointmentService $appointments */
        $appointments = $this->container->get(AppointmentService::class);
        $this->record('service countByStatusForPractitioner', $appointments->countByStatusForPractitioner($a));
        $this->record('service patient history summary', $appointments->getPatientAppointmentHistorySummary($p1));
        $this->record('service today appointments', count($appointments->getTodayAppointments($a)));
        /** @var PatientService $patients */
        $patients = $this->container->get(PatientService::class);
        $this->record('service patient count', $patients->getTotalPatientCount());
        /** @var AvailabilityService $availabilities */
        $availabilities = $this->container->get(AvailabilityService::class);
        $this->record('service hasAvailabilities A', $availabilities->hasAvailabilities($a));
        $this->record('service hasAvailabilities unknown', $availabilities->hasAvailabilities('inconnu'));

        // Règles de calcul des heures hebdomadaires (primes d'horaires) : toutes les branches
        $profiles = [
            ['Pédiatre', 'Paris', '75010', 40, 15, [
                [3, '07:00', '17:00'], [5, '07:30', '19:00'], [5, '14:00', '19:30'], [1, '07:00', '12:00'], [2, '08:00', '17:00'],
            ]],
            ['Chirurgien-dentiste', 'Lille', '59000', 60, 30, [
                [2, '08:00', '17:00'], [4, '07:00', '19:00'], [5, '06:00', '12:00'], [5, '06:30', '19:00'], [1, '07:00', '10:00'],
            ]],
            ['Chirurgien orthopédiste', 'Lyon', '69002', 80, 20, [
                [6, '06:00', '12:00'], [6, '06:30', '14:00'], [7, '08:00', '21:00'], [7, '09:00', '12:00'], [3, '07:00', '12:00'],
            ]],
            ['Médecin généraliste', 'Paris', '75005', 26, 15, [
                [6, '08:00', '13:30'], [6, '09:00', '11:00'], [7, '08:00', '14:00'], [7, '08:30', '10:00'], [5, '07:00', '19:00'], [5, '08:00', '19:00'],
            ]],
            ['Masseur-kinésithérapeute', 'Nantes', '44000', 30, 30, [
                [6, '08:00', '14:00'], [6, '08:30', '10:00'], [7, '08:00', '14:00'], [7, '08:30', '11:00'], [1, '07:00', '09:00'],
            ]],
        ];
        $weekly = [];
        $weeklyIds = [];
        foreach ($profiles as $i => [$spec, $city, $zip, $fee, $slot, $ranges]) {
            $pid = $this->id($this->call("profile $i create", 'POST', '/api/practitioners', body: [
                'first_name' => "Prof$i", 'last_name' => 'Test', 'email' => "prof$i@test.local", 'phone' => '0100000000',
                'speciality' => $spec, 'address' => 'rue', 'city' => $city, 'zip_code' => $zip,
                'consultation_fee' => $fee, 'slot_duration_minutes' => $slot,
            ]), "PR$i");
            $this->call("profile $i availabilities", 'POST', "/api/practitioners/$pid/availabilities", body: [
                'items' => array_map(fn(array $r) => ['day_of_week' => $r[0], 'start_time' => $r[1], 'end_time' => $r[2], 'is_recurring' => true], $ranges),
            ]);
            $weeklyIds[] = $pid;
        }
        foreach ($weeklyIds as $i => $pid) {
            $this->record("service weekly hours profile $i", $availabilities->calculateWeeklyWorkingHours($pid));
            $this->record("service recurring profile $i", array_map(fn($a) => $a->toArray(), $availabilities->getRecurringAvailabilities($pid)));
        }
        $this->record('service weekly hours practitioner A', $availabilities->calculateWeeklyWorkingHours($a));
        try {
            $availabilities->calculateWeeklyWorkingHours('inconnu');
        } catch (\Throwable $e) {
            $this->record('service weekly hours unknown', [get_class($e), $e->getMessage()]);
        }
        /** @var \App\Application\Service\PractitionerService $practitionersService */
        $practitionersService = $this->container->get(\App\Application\Service\PractitionerService::class);
        $this->record('service countBySpeciality', $practitionersService->countBySpeciality());
        $this->record('service average fee', $practitionersService->calculateAverageConsultationFee());
        $this->record('service average fee pediatrics', $practitionersService->calculateAverageConsultationFee(\App\Domain\Model\Speciality::PEDIATRICS));
        $this->record('service by speciality', count($practitionersService->getPractitionersBySpeciality(\App\Domain\Model\Speciality::GENERAL_PRACTICE)));
        $this->record('service patients by city', count($patients->findPatientsByCity('paris')));
        $this->record('service patients created after', count($patients->getPatientsCreatedAfter(new \DateTimeImmutable('2000-01-01'))));
        $this->record('service patients created after future', count($patients->getPatientsCreatedAfter(new \DateTimeImmutable('2100-01-01'))));
        $added = $availabilities->addAvailability($weeklyIds[0], new \App\Application\DTO\AvailabilityItemDTO(2, '10:00', '11:00', true, '2031-05-05', false));
        $this->record('service addAvailability', $added->toArray());
        $dayOff = $availabilities->addAvailability($weeklyIds[0], new \App\Application\DTO\AvailabilityItemDTO(2, '10:00', '11:00', false, null, true));
        $this->record('service addAvailability dayoff', $dayOff->toArray());
        try {
            $availabilities->addAvailability('inconnu', new \App\Application\DTO\AvailabilityItemDTO(2, '10:00', '11:00'));
        } catch (\Throwable $e) {
            $this->record('service addAvailability unknown', [get_class($e), $e->getMessage()]);
        }
        $this->record('service slots calculator helpers', (function () use ($appointments, $a) {
            $slots = $appointments->getAvailableSlots($a, new \DateTimeImmutable('2031-03-10'), new \DateTimeImmutable('2031-03-10'));
            $calc = new \App\Domain\Service\SlotCalculatorService();
            return [
                'minutes' => $calc->calculateTotalAvailableMinutes($slots),
                'first' => $calc->findFirstAvailableSlot($slots),
                'periods' => array_map('count', $calc->groupSlotsByPeriod($slots['2031-03-10'])),
            ];
        })());

        // Suppressions
        $this->call('patient delete', 'DELETE', "/api/patients/$p3");
        $this->call('patient delete again', 'DELETE', "/api/patients/$p3");
        $this->call('patient get after delete', 'GET', "/api/patients/$p3");
        $this->call('patient with appointments delete', 'DELETE', "/api/patients/$p1");
        $this->call('practitioner delete', 'DELETE', "/api/practitioners/$b");
        $this->call('practitioner delete again', 'DELETE', "/api/practitioners/$b");
        $this->call('practitioner A delete (with appointments)', 'DELETE', "/api/practitioners/$a");
        $this->call('final health', 'GET', '/api/health');
        $this->call('final practitioners', 'GET', '/api/practitioners');
        $this->call('final patients', 'GET', '/api/patients');
    }

    // ------------------------------------------------------------------ outils

    private function call(string $label, string $method, string $uri, array $query = [], array $body = [], bool $onlyStatus = false): array
    {
        try {
            $res = $this->router->dispatch(new Request($method, $uri, $query, $body));
            $payload = $onlyStatus ? null : json_decode(json_encode($res->getData()), true);
            $out = ['status' => $res->getStatusCode(), 'body' => $payload];
        } catch (\Throwable $e) {
            $out = ['exception' => get_class($e), 'message' => $e->getMessage()];
        }
        $this->transcript[$label] = $this->normalize($out);
        return $out;
    }

    private function record(string $label, mixed $value): void
    {
        $this->transcript[$label] = $this->normalize($value);
    }

    private function id(array $response, string $placeholder): string
    {
        $id = $response['body']['data']['id'] ?? null;
        if (!is_string($id)) {
            $this->fail("Pas d'id dans la réponse pour $placeholder");
        }
        $this->ids[$id] = $placeholder;
        // la transcription déjà enregistrée contient l'id réel : on la renormalise
        $this->transcript = $this->normalize($this->transcript);
        return $id;
    }

    private function firstId(array $response): ?string
    {
        $data = $response['body']['data'] ?? [];
        $first = is_array($data) ? ($data[0] ?? null) : null;
        return is_array($first) && isset($first['id']) ? (string) $first['id'] : null;
    }

    private function normalize(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->normalize($v, is_string($k) ? $k : null);
            }
            return $result;
        }
        if (is_string($value)) {
            if (in_array($key, ['created_at', 'updated_at', 'timestamp', 'cancelled_at'], true)) {
                return '<timestamp>';
            }
            foreach ($this->ids as $real => $placeholder) {
                $value = str_replace((string) $real, '{' . $placeholder . '}', $value);
            }
            // identifiants générés non déclarés (disponibilités, etc.) : numérotés par ordre d'apparition
            return preg_replace_callback('/\b[0-9a-f]{16}\b/', function (array $m): string {
                $this->ids[$m[0]] ??= 'G' . (count($this->ids) + 1);
                return '{' . $this->ids[$m[0]] . '}';
            }, $value);
        }
        return $value;
    }
}
