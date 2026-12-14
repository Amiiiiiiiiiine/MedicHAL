<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\DTO\CreatePractitionerDTO;
use App\Application\DTO\UpdatePractitionerDTO;
use App\Domain\Exception\ValidationException;
use App\Domain\Model\IcalUrl;
use App\Domain\Model\Practitioner;
use App\Domain\Model\Speciality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IcalUrlAndDtoTest extends TestCase
{
    #[DataProvider('validUrls')]
    public function testNormalizeAcceptsHttpUrls(string $raw, string $expected): void
    {
        $this->assertSame($expected, IcalUrl::normalize($raw));
    }

    public static function validUrls(): array
    {
        return [
            'https' => ['https://calendar.example.org/dr.ics', 'https://calendar.example.org/dr.ics'],
            'http' => ['http://calendar.example.org/dr.ics', 'http://calendar.example.org/dr.ics'],
            'webcal converti en https' => ['webcal://p01-caldav.icloud.com/published/2/abc', 'https://p01-caldav.icloud.com/published/2/abc'],
            'espaces autour' => ['  https://calendar.example.org/x.ics  ', 'https://calendar.example.org/x.ics'],
            'avec requête' => ['https://calendar.example.org/ical?token=abc', 'https://calendar.example.org/ical?token=abc'],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function testNormalizeRejectsOtherUrls(string $raw): void
    {
        $this->assertNull(IcalUrl::normalize($raw));
    }

    public static function invalidUrls(): array
    {
        return [
            'vide' => [''],
            'texte' => ['mon calendrier'],
            'file' => ['file:///etc/passwd'],
            'javascript' => ['javascript:alert(1)'],
            'ftp' => ['ftp://example.org/cal.ics'],
            'identifiants dans URL' => ['https://user:pass@example.org/cal.ics'],
            'trop longue' => ['https://example.org/' . str_repeat('a', 2100)],
        ];
    }

    private function createPayload(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => 'sophie@test.local', 'phone' => '0102030405',
            'speciality' => 'Médecin généraliste',
        ], $extra);
    }

    public function testCreateDtoWithoutIcalUrlKeepsDefaultBehaviour(): void
    {
        $this->assertNull(CreatePractitionerDTO::fromArray($this->createPayload())->icalUrl);
    }

    public function testCreateDtoNormalizesWebcalUrl(): void
    {
        $dto = CreatePractitionerDTO::fromArray($this->createPayload(['ical_url' => 'webcal://calendar.example.org/dr.ics']));

        $this->assertSame('https://calendar.example.org/dr.ics', $dto->icalUrl);
    }

    public function testCreateDtoRejectsInvalidIcalUrl(): void
    {
        try {
            CreatePractitionerDTO::fromArray($this->createPayload(['ical_url' => 'file:///etc/passwd']));
            $this->fail('ValidationException attendue');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ical_url', $e->getErrors());
        }
    }

    public function testUpdateDtoDistinguishesAbsentFromEmpty(): void
    {
        $this->assertNull(UpdatePractitionerDTO::fromArray(['city' => 'Lyon'])->icalUrl, 'Absent = inchangé');
        $this->assertSame('', UpdatePractitionerDTO::fromArray(['ical_url' => '  '])->icalUrl, 'Vide = déconnecter');
        $this->assertSame('https://x.example.org/a.ics', UpdatePractitionerDTO::fromArray(['ical_url' => 'webcal://x.example.org/a.ics'])->icalUrl);
    }

    public function testUpdateDtoRejectsInvalidIcalUrl(): void
    {
        $this->expectException(ValidationException::class);

        UpdatePractitionerDTO::fromArray(['ical_url' => 'ftp://example.org/a.ics']);
    }

    public function testPractitionerExposesNoUrlButKeepsItForStorage(): void
    {
        $practitioner = $this->practitioner('https://calendar.example.org/secret-token.ics');

        $public = $practitioner->toArray();
        $this->assertArrayNotHasKey('ical_url', $public, "L'URL iCal est secrète : jamais renvoyée par l'API.");
        $this->assertTrue($public['ical_calendar_connected']);
        $this->assertStringNotContainsString('secret-token', (string) json_encode($practitioner));

        $stored = $practitioner->toStorageArray();
        $this->assertSame('https://calendar.example.org/secret-token.ics', $stored['ical_url']);
        $this->assertSame('https://calendar.example.org/secret-token.ics', Practitioner::fromArray($stored)->getIcalUrl());
    }

    public function testPractitionerWithoutIcalSerializesExactlyAsBefore(): void
    {
        $data = $this->practitioner(null)->toArray();

        $this->assertArrayNotHasKey('ical_url', $data);
        $this->assertArrayNotHasKey('ical_calendar_connected', $data);
        $this->assertArrayNotHasKey('ical_url', $this->practitioner(null)->toStorageArray());
    }

    public function testUpdateCanConnectKeepAndDisconnectCalendar(): void
    {
        $practitioner = $this->practitioner(null);

        $practitioner->update(icalUrl: 'https://calendar.example.org/a.ics');
        $this->assertTrue($practitioner->hasIcalCalendar());

        $practitioner->update(city: 'Lyon');
        $this->assertSame('https://calendar.example.org/a.ics', $practitioner->getIcalUrl(), 'Un update sans ical_url ne touche pas au calendrier.');

        $practitioner->update(icalUrl: '');
        $this->assertFalse($practitioner->hasIcalCalendar());
        $this->assertNull($practitioner->getIcalUrl());
    }

    private function practitioner(?string $icalUrl): Practitioner
    {
        return new Practitioner(
            'p1', 'Sophie', 'Martin', 'sophie@test.local', '0102030405', Speciality::GENERAL_PRACTICE,
            '1 rue X', 'Paris', '75001', 25.0, 30, null, null, null, null, $icalUrl
        );
    }
}
