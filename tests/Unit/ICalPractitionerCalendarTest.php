<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Model\Practitioner;
use App\Domain\Model\Speciality;
use App\Infrastructure\Calendar\HttpIcalFetcher;
use App\Infrastructure\Calendar\ICalParser;
use App\Infrastructure\Calendar\ICalPractitionerCalendar;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class ICalPractitionerCalendarTest extends TestCase
{
    private const ICS = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:1\r\nDTSTART:20310310T090000\r\nDTEND:20310310T100000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** @var string[] */
    private array $logs = [];

    private function practitioner(?string $icalUrl = 'https://calendar.example.org/dr.ics'): Practitioner
    {
        return new Practitioner(
            'p1', 'Sophie', 'Martin', 'sophie@test.local', '0102030405', Speciality::GENERAL_PRACTICE,
            '1 rue X', 'Paris', '75001', 25.0, 30, null, null, null, null, $icalUrl
        );
    }

    private function calendar(callable $fetcher, int $ttl = 60, ?callable $clock = null): ICalPractitionerCalendar
    {
        return new ICalPractitionerCalendar(
            $fetcher,
            new ICalParser(new DateTimeZone('Europe/Paris')),
            $ttl,
            function (string $message): void { $this->logs[] = $message; },
            $clock
        );
    }

    private function window(): array
    {
        $tz = new DateTimeZone('Europe/Paris');

        return [new DateTimeImmutable('2031-03-10 00:00', $tz), new DateTimeImmutable('2031-03-10 23:59', $tz)];
    }

    public function testReturnsBusyPeriodsFromFeed(): void
    {
        [$from, $to] = $this->window();
        $calendar = $this->calendar(fn(string $url) => self::ICS);

        $busy = $calendar->getBusyPeriods($this->practitioner(), $from, $to);

        $this->assertCount(1, $busy);
        $this->assertSame('2031-03-10 09:00', $busy[0]->startTime->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));
        $this->assertSame([], $this->logs);
    }

    public function testPractitionerWithoutIcalIsNeverFetched(): void
    {
        [$from, $to] = $this->window();
        $calls = 0;
        $calendar = $this->calendar(function () use (&$calls) { $calls++; return self::ICS; });

        $this->assertSame([], $calendar->getBusyPeriods($this->practitioner(null), $from, $to));
        $this->assertSame(0, $calls);
    }

    public function testFetchFailureIsFailOpenAndLogged(): void
    {
        [$from, $to] = $this->window();
        $calendar = $this->calendar(fn(string $url) => null);

        $this->assertSame([], $calendar->getBusyPeriods($this->practitioner(), $from, $to));
        $this->assertCount(1, $this->logs);
        $this->assertStringContainsString('p1', $this->logs[0]);
        $this->assertStringNotContainsString('calendar.example.org', $this->logs[0], "L'URL (secrète) ne doit pas être journalisée.");
    }

    public function testFetcherExceptionIsFailOpen(): void
    {
        [$from, $to] = $this->window();
        $calendar = $this->calendar(function (string $url): never { throw new \RuntimeException('réseau coupé'); });

        $this->assertSame([], $calendar->getBusyPeriods($this->practitioner(), $from, $to));
        $this->assertCount(1, $this->logs);
    }

    public function testInvalidFeedIsFailOpenAndLogged(): void
    {
        [$from, $to] = $this->window();
        $calendar = $this->calendar(fn(string $url) => '<html>Connexion requise</html>');

        $this->assertSame([], $calendar->getBusyPeriods($this->practitioner(), $from, $to));
        $this->assertCount(1, $this->logs);
    }

    public function testFeedIsCachedUntilTtlExpires(): void
    {
        [$from, $to] = $this->window();
        $now = 1000;
        $calls = 0;
        $calendar = $this->calendar(function () use (&$calls) { $calls++; return self::ICS; }, 60, function () use (&$now) { return $now; });

        $calendar->getBusyPeriods($this->practitioner(), $from, $to);
        $now += 30;
        $calendar->getBusyPeriods($this->practitioner(), $from, $to);
        $this->assertSame(1, $calls, 'Deuxième appel servi depuis le cache.');

        $now += 31;
        $calendar->getBusyPeriods($this->practitioner(), $from, $to);
        $this->assertSame(2, $calls, 'Cache expiré : nouveau téléchargement.');
    }

    public function testCacheCanBeDisabled(): void
    {
        [$from, $to] = $this->window();
        $calls = 0;
        $calendar = $this->calendar(function () use (&$calls) { $calls++; return self::ICS; }, 0);

        $calendar->getBusyPeriods($this->practitioner(), $from, $to);
        $calendar->getBusyPeriods($this->practitioner(), $from, $to);

        $this->assertSame(2, $calls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forbiddenUrls')]
    public function testHttpFetcherRefusesPrivateAndUnsafeUrls(string $url): void
    {
        $fetcher = new HttpIcalFetcher();

        $this->assertNull($fetcher($url));
    }

    public static function forbiddenUrls(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/cal.ics'],
            'localhost' => ['http://localhost/cal.ics'],
            'réseau privé 10.x' => ['http://10.0.0.5/cal.ics'],
            'réseau privé 192.168.x' => ['https://192.168.1.10/cal.ics'],
            'metadata cloud (link-local)' => ['http://169.254.169.254/latest/meta-data/'],
            'IPv6 loopback' => ['http://[::1]/cal.ics'],
            'schéma file' => ['file:///etc/passwd'],
            'schéma ftp' => ['ftp://example.org/cal.ics'],
            'port non standard' => ['https://example.org:6379/cal.ics'],
            'sans hôte' => ['https:///cal.ics'],
        ];
    }

    public function testHttpFetcherFailureThroughCalendarIsFailOpen(): void
    {
        [$from, $to] = $this->window();
        $calendar = new ICalPractitionerCalendar(new HttpIcalFetcher(), new ICalParser(), 60, function (string $m): void { $this->logs[] = $m; });

        $private = $this->practitioner('http://169.254.169.254/latest/meta-data/');

        $this->assertSame([], $calendar->getBusyPeriods($private, $from, $to));
        $this->assertCount(1, $this->logs);
    }
}
