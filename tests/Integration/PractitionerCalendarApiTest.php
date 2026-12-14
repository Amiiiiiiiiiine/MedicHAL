<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Service\PractitionerService;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Calendar\ICalPractitionerCalendar;
use App\Infrastructure\Container\Container;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePractitionerCalendar;

/**
 * La prise de rendez-vous tient compte du calendrier iCal personnel du médecin.
 */
class PractitionerCalendarApiTest extends TestCase
{
    private string $previousTz;
    private Router $router;
    private Container $container;
    private FakePractitionerCalendar $calendar;

    protected function setUp(): void
    {
        $this->previousTz = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        $this->calendar = new FakePractitionerCalendar();
        $this->boot(':memory:', $this->calendar);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTz);
    }

    private function boot(string $db, $calendar): void
    {
        $this->container = Bootstrap::createContainer($db, $calendar);
        $this->router = $this->container->get(Router::class);
    }

    /** @return array{status: int, data: array, body: array} */
    private function call(string $method, string $uri, array $query = [], array $body = []): array
    {
        $response = $this->router->dispatch(new Request($method, $uri, $query, $body));
        $decoded = json_decode((string) json_encode($response->getData()), true) ?? [];

        return ['status' => $response->getStatusCode(), 'data' => $decoded['data'] ?? [], 'body' => $decoded];
    }

    private function createPractitioner(string $email, ?string $icalUrl): string
    {
        $payload = [
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => $email, 'phone' => '0102030405',
            'speciality' => 'Médecin généraliste', 'slot_duration_minutes' => 30,
        ];
        if ($icalUrl !== null) {
            $payload['ical_url'] = $icalUrl;
        }

        $response = $this->call('POST', '/api/practitioners', body: $payload);
        $this->assertSame(201, $response['status']);

        return $response['data']['id'];
    }

    private function createPatient(string $email): string
    {
        $response = $this->call('POST', '/api/patients', body: [
            'first_name' => 'Jean', 'last_name' => 'Dupont', 'email' => $email, 'phone' => '0600000000',
            'birth_date' => '1980-05-12',
        ]);
        $this->assertSame(201, $response['status'], json_encode($response['body']));

        return $response['data']['id'];
    }

    private function book(string $practitionerId, string $patientId, string $start, int $minutes = 30): array
    {
        return $this->call('POST', '/api/appointments', body: [
            'practitioner_id' => $practitionerId, 'patient_id' => $patientId,
            'start_time' => $start, 'duration_minutes' => $minutes, 'reason' => 'Consultation',
        ]);
    }

    private function slotStarts(string $practitionerId, string $date = '2031-03-10'): array
    {
        $response = $this->call('GET', "/api/practitioners/$practitionerId/slots", query: ['date' => $date]);
        $this->assertSame(200, $response['status']);

        return array_map(
            static fn(array $slot) => substr($slot['start_time'], 11, 5),
            $response['data']['slots'][$date] ?? []
        );
    }

    public function testBookingIsRefusedWhenPersonalCalendarEventOverlaps(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');

        $exact = $this->book($doctor, $patient, '2031-03-10T09:00:00');
        $this->assertSame(409, $exact['status']);
        $this->assertStringContainsString('calendrier personnel', json_encode($exact['body'], JSON_UNESCAPED_UNICODE));

        $partial = $this->book($doctor, $patient, '2031-03-10T09:30:00');
        $this->assertSame(409, $partial['status']);

        $startsBefore = $this->book($doctor, $patient, '2031-03-10T08:45:00');
        $this->assertSame(409, $startsBefore['status'], 'Un créneau 08:45-09:15 empiète sur 09:00.');
    }

    public function testBookingIsAcceptedOutsideTheBusyPeriod(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');

        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-10T10:00:00')['status'], 'Juste après la fin : libre.');
        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-10T08:30:00')['status'], 'Se termine pile au début : libre.');
    }

    public function testPractitionerWithoutIcalIsNotAffected(): void
    {
        $doctor = $this->createPractitioner('a@test.local', null);
        $patient = $this->createPatient('p1@test.local');
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');

        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-10T09:00:00')['status']);
        $this->assertSame(0, $this->calendar->calls, "Aucun appel au calendrier pour un praticien sans iCal.");
    }

    public function testAvailableSlotsExcludeBusyPeriods(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $free = $this->slotStarts($doctor);
        $this->assertContains('09:00', $free);

        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');
        $filtered = $this->slotStarts($doctor);

        $this->assertNotContains('09:00', $filtered);
        $this->assertNotContains('09:30', $filtered);
        $this->assertContains('08:30', $filtered);
        $this->assertContains('10:00', $filtered);
        $this->assertSame(count($free) - 2, count($filtered));
    }

    public function testAvailableSlotsUnchangedForPractitionerWithoutIcal(): void
    {
        $doctor = $this->createPractitioner('a@test.local', null);
        $before = $this->slotStarts($doctor);
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');

        $this->assertSame($before, $this->slotStarts($doctor));
    }

    public function testRescheduleIsRefusedIntoBusyPeriodButAcceptedElsewhere(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');
        $this->calendar->addBusy($doctor, '2031-03-10 14:00', '2031-03-10 16:00');

        $appointment = $this->book($doctor, $patient, '2031-03-10T09:00:00');
        $this->assertSame(201, $appointment['status']);
        $id = $appointment['data']['id'];

        $refused = $this->call('PATCH', "/api/appointments/$id/reschedule", body: ['start_time' => '2031-03-10T15:00:00', 'duration_minutes' => 30]);
        $this->assertSame(409, $refused['status']);

        $accepted = $this->call('PATCH', "/api/appointments/$id/reschedule", body: ['start_time' => '2031-03-10T16:00:00', 'duration_minutes' => 30]);
        $this->assertSame(200, $accepted['status']);
    }

    public function testCancelledAppointmentsAreNotAffectedByTheCalendar(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');
        $id = $this->book($doctor, $patient, '2031-03-10T09:00:00')['data']['id'];

        // L'événement apparaît après coup dans l'agenda : les opérations hors planification restent possibles.
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');
        $this->assertSame(200, $this->call('PATCH', "/api/appointments/$id/cancel", body: ['reason' => 'Annulation'])['status']);
    }

    public function testIcalUrlIsNeverExposedButConnectionIsSignalled(): void
    {
        $doctor = $this->createPractitioner('a@test.local', 'webcal://calendar.example.org/secret-token.ics');

        foreach (['/api/practitioners/' . $doctor, '/api/practitioners'] as $uri) {
            $json = json_encode($this->call('GET', $uri)['body']);
            $this->assertStringNotContainsString('secret-token', $json);
            $this->assertStringContainsString('"ical_calendar_connected":true', $json);
        }

        $without = $this->createPractitioner('b@test.local', null);
        $this->assertStringNotContainsString('ical', json_encode($this->call('GET', "/api/practitioners/$without")['body']));
    }

    public function testInvalidIcalUrlIsRejected(): void
    {
        $response = $this->call('POST', '/api/practitioners', body: [
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => 'a@test.local', 'phone' => '0102030405',
            'speciality' => 'Médecin généraliste', 'ical_url' => 'file:///etc/passwd',
        ]);

        $this->assertSame(422, $response['status']);
        $this->assertStringContainsString('ical_url', json_encode($response['body']));
    }

    public function testIcalCalendarCanBeConnectedLaterAndDisconnected(): void
    {
        $doctor = $this->createPractitioner('a@test.local', null);
        $patient = $this->createPatient('p1@test.local');
        $this->calendar->addBusy($doctor, '2031-03-10 09:00', '2031-03-10 10:00');

        $this->assertSame(200, $this->call('PUT', "/api/practitioners/$doctor", body: ['ical_url' => 'https://calendar.example.org/dr.ics'])['status']);
        $this->assertSame(409, $this->book($doctor, $patient, '2031-03-10T09:00:00')['status']);

        $this->assertSame(200, $this->call('PUT', "/api/practitioners/$doctor", body: ['ical_url' => ''])['status']);
        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-10T09:00:00')['status']);
    }

    public function testUnreachableFeedDoesNotBlockBooking(): void
    {
        $failing = new ICalPractitionerCalendar(fn(string $url) => null, logger: static function (string $m): void {});
        $this->boot(':memory:', $failing);

        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');

        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-10T09:00:00')['status']);
        $this->assertContains('09:30', $this->slotStarts($doctor));
    }

    public function testRealIcalFeedBlocksBookingEndToEnd(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=Europe/Paris:20310310T090000\r\nDTEND;TZID=Europe/Paris:20310310T100000\r\n"
            . "RRULE:FREQ=WEEKLY;COUNT=2\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->boot(':memory:', new ICalPractitionerCalendar(fn(string $url) => $ics, logger: static function (string $m): void {}));

        $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');
        $patient = $this->createPatient('p1@test.local');

        $this->assertSame(409, $this->book($doctor, $patient, '2031-03-10T09:00:00')['status']);
        $this->assertSame(409, $this->book($doctor, $patient, '2031-03-17T09:00:00')['status'], 'Occurrence récurrente.');
        $this->assertSame(201, $this->book($doctor, $patient, '2031-03-24T09:00:00')['status'], 'Hors COUNT.');
    }

    public function testIcalUrlIsPersistedInTheJsonDatabase(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'medichal_');
        try {
            $this->boot($file, $this->calendar);
            $doctor = $this->createPractitioner('a@test.local', 'https://calendar.example.org/dr.ics');

            $this->boot($file, $this->calendar);
            $reloaded = $this->container->get(PractitionerService::class)->getPractitioner($doctor);

            $this->assertSame('https://calendar.example.org/dr.ics', $reloaded->getIcalUrl());
        } finally {
            @unlink($file);
        }
    }
}
