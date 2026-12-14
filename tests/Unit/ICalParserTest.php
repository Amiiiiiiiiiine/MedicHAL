<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Model\TimeSlot;
use App\Infrastructure\Calendar\ICalParser;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ICalParserTest extends TestCase
{
    private ICalParser $parser;
    private DateTimeZone $paris;

    protected function setUp(): void
    {
        $this->paris = new DateTimeZone('Europe/Paris');
        $this->parser = new ICalParser($this->paris);
    }

    private function ics(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//FR\r\n" . implode('', $events) . "END:VCALENDAR\r\n";
    }

    private function event(string ...$lines): string
    {
        return "BEGIN:VEVENT\r\n" . implode("\r\n", $lines) . "\r\nEND:VEVENT\r\n";
    }

    private function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, $this->paris);
    }

    /**
     * @param TimeSlot[] $slots
     * @return string[] "Y-m-d H:i → Y-m-d H:i" (heure de Paris)
     */
    private function format(array $slots): array
    {
        return array_map(
            fn(TimeSlot $s) => $s->startTime->setTimezone($this->paris)->format('Y-m-d H:i') . ' → ' . $s->endTime->setTimezone($this->paris)->format('Y-m-d H:i'),
            $slots
        );
    }

    private function busy(string $ics, string $from = '2031-03-01', string $to = '2031-04-01'): array
    {
        return $this->format($this->parser->parseBusyPeriods($ics, $this->at($from), $this->at($to)));
    }

    public function testUtcEvent(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T080000Z', 'DTEND:20310310T090000Z', 'SUMMARY:Garde'));

        // 08:00Z = 09:00 à Paris (hiver)
        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:00'], $this->busy($ics));
    }

    public function testTzidEventWithIanaZone(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;TZID=America/New_York:20310310T090000', 'DTEND;TZID=America/New_York:20310310T100000'));

        $this->assertSame(['2031-03-10 14:00 → 2031-03-10 15:00'], $this->busy($ics));
    }

    public function testWindowsTimezoneNameIsMapped(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;TZID=Romance Standard Time:20310310T093000', 'DTEND;TZID=Romance Standard Time:20310310T103000'));

        $this->assertSame(['2031-03-10 09:30 → 2031-03-10 10:30'], $this->busy($ics));
    }

    public function testUnknownTimezoneFallsBackToDefault(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;TZID=Mars/Olympus:20310310T090000', 'DTEND;TZID=Mars/Olympus:20310310T100000'));

        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:00'], $this->busy($ics));
    }

    public function testFloatingTimeUsesDefaultTimezone(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T140000', 'DTEND:20310310T150000'));

        $this->assertSame(['2031-03-10 14:00 → 2031-03-10 15:00'], $this->busy($ics));
    }

    public function testAllDayEventEndIsExclusive(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;VALUE=DATE:20310311', 'DTEND;VALUE=DATE:20310313', 'SUMMARY:Congrès'));

        $this->assertSame(['2031-03-11 00:00 → 2031-03-13 00:00'], $this->busy($ics));
    }

    public function testAllDayEventWithoutEndLastsOneDay(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;VALUE=DATE:20310311'));

        $this->assertSame(['2031-03-11 00:00 → 2031-03-12 00:00'], $this->busy($ics));
    }

    public function testDurationInsteadOfDtend(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DURATION:PT1H30M'));

        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:30'], $this->busy($ics));
    }

    public function testInstantEventWithoutEndBlocksNothing(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000'));

        $this->assertSame([], $this->busy($ics));
    }

    public function testCancelledEventIsIgnored(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'STATUS:CANCELLED'));

        $this->assertSame([], $this->busy($ics));
    }

    public function testTransparentEventIsIgnored(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'TRANSP:TRANSPARENT'));

        $this->assertSame([], $this->busy($ics));
    }

    public function testValarmIsIgnored(): void
    {
        $ics = $this->ics(
            "BEGIN:VEVENT\r\nUID:1\r\nDTSTART:20310310T090000\r\nDTEND:20310310T100000\r\n"
            . "BEGIN:VALARM\r\nTRIGGER:-PT15M\r\nDTSTART:20310301T000000\r\nDTEND:20310301T010000\r\nACTION:DISPLAY\r\nEND:VALARM\r\n"
            . "END:VEVENT\r\n"
        );

        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:00'], $this->busy($ics));
    }

    public function testLineUnfoldingAndQuotedParameters(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:1\r\nSUMMARY:Une très longue\r\n  description\r\n"
            . "DTSTART;TZID=\"Europe/Paris\":20310310T090000\r\nDTEND;TZID=\"Europe/Paris\":20310310T100000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:00'], $this->busy($ics));
    }

    public function testEventsOutsideWindowAreExcluded(): void
    {
        $ics = $this->ics(
            $this->event('UID:1', 'DTSTART:20310210T090000', 'DTEND:20310210T100000'),
            $this->event('UID:2', 'DTSTART:20310310T090000', 'DTEND:20310310T100000'),
            $this->event('UID:3', 'DTSTART:20310510T090000', 'DTEND:20310510T100000')
        );

        $this->assertSame(['2031-03-10 09:00 → 2031-03-10 10:00'], $this->busy($ics));
    }

    public function testEventStartingBeforeWindowButOverlappingIsKept(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310309T230000', 'DTEND:20310310T020000'));

        $this->assertSame(['2031-03-09 23:00 → 2031-03-10 02:00'], $this->busy($ics, '2031-03-10', '2031-03-11'));
    }

    public function testResultsAreSortedByStart(): void
    {
        $ics = $this->ics(
            $this->event('UID:1', 'DTSTART:20310312T090000', 'DTEND:20310312T100000'),
            $this->event('UID:2', 'DTSTART:20310310T090000', 'DTEND:20310310T100000')
        );

        $this->assertSame(
            ['2031-03-10 09:00 → 2031-03-10 10:00', '2031-03-12 09:00 → 2031-03-12 10:00'],
            $this->busy($ics)
        );
    }

    public function testDailyRecurrenceWithCount(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'RRULE:FREQ=DAILY;COUNT=3'));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-11 09:00 → 2031-03-11 10:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
        ], $this->busy($ics));
    }

    public function testDailyRecurrenceWithIntervalAndUntil(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'RRULE:FREQ=DAILY;INTERVAL=2;UNTIL=20310314T235959'));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
            '2031-03-14 09:00 → 2031-03-14 10:00',
        ], $this->busy($ics));
    }

    public function testWeeklyRecurrenceWithByDay(): void
    {
        // Le 10/03/2031 est un lundi.
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'RRULE:FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4'));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
            '2031-03-17 09:00 → 2031-03-17 10:00',
            '2031-03-19 09:00 → 2031-03-19 10:00',
        ], $this->busy($ics));
    }

    public function testWeeklyRecurrenceEveryTwoWeeks(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310310T090000', 'DTEND:20310310T100000', 'RRULE:FREQ=WEEKLY;INTERVAL=2'));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-24 09:00 → 2031-03-24 10:00',
        ], $this->busy($ics));
    }

    public function testDtstartIsAlwaysFirstOccurrenceEvenIfNotMatchingByDay(): void
    {
        // DTSTART un mardi, règle « lundis » : DTSTART reste la première occurrence.
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310311T090000', 'DTEND:20310311T100000', 'RRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=2'));

        $this->assertSame([
            '2031-03-11 09:00 → 2031-03-11 10:00',
            '2031-03-17 09:00 → 2031-03-17 10:00',
        ], $this->busy($ics));
    }

    public function testMonthlyRecurrenceByMonthDay(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310115T090000', 'DTEND:20310115T100000', 'RRULE:FREQ=MONTHLY;COUNT=4'));

        $this->assertSame([
            '2031-02-15 09:00 → 2031-02-15 10:00',
            '2031-03-15 09:00 → 2031-03-15 10:00',
            '2031-04-15 09:00 → 2031-04-15 10:00',
        ], $this->busy($ics, '2031-02-01', '2031-05-01'));
    }

    public function testMonthlyRecurrenceOnLastFriday(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310131T090000', 'DTEND:20310131T100000', 'RRULE:FREQ=MONTHLY;BYDAY=-1FR'));

        // Dernier vendredi : 28/02/2031 et 28/03/2031.
        $this->assertSame([
            '2031-02-28 09:00 → 2031-02-28 10:00',
            '2031-03-28 09:00 → 2031-03-28 10:00',
        ], $this->busy($ics, '2031-02-01', '2031-04-01'));
    }

    public function testMonthlyOn31stSkipsShortMonths(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20310131T090000', 'DTEND:20310131T100000', 'RRULE:FREQ=MONTHLY;COUNT=3'));

        // COUNT=3 : 31/01, puis 31/03 (février n'a pas de 31), puis 31/05.
        $this->assertSame([
            '2031-03-31 09:00 → 2031-03-31 10:00',
        ], $this->busy($ics, '2031-02-01', '2031-04-30'));
    }

    public function testYearlyRecurrence(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;VALUE=DATE:20290314', 'RRULE:FREQ=YEARLY'));

        $this->assertSame(['2031-03-14 00:00 → 2031-03-15 00:00'], $this->busy($ics));
    }

    public function testExdateRemovesAnOccurrence(): void
    {
        $ics = $this->ics($this->event(
            'UID:1', 'DTSTART;TZID=Europe/Paris:20310310T090000', 'DTEND;TZID=Europe/Paris:20310310T100000',
            'RRULE:FREQ=DAILY;COUNT=3', 'EXDATE;TZID=Europe/Paris:20310311T090000'
        ));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
        ], $this->busy($ics));
    }

    public function testExdateAsDateRemovesAllDayOccurrence(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART;VALUE=DATE:20310310', 'RRULE:FREQ=DAILY;COUNT=3', 'EXDATE;VALUE=DATE:20310311'));

        $this->assertSame([
            '2031-03-10 00:00 → 2031-03-11 00:00',
            '2031-03-12 00:00 → 2031-03-13 00:00',
        ], $this->busy($ics));
    }

    public function testRecurrenceIdReplacesOneOccurrence(): void
    {
        $ics = $this->ics(
            $this->event('UID:serie', 'DTSTART;TZID=Europe/Paris:20310310T090000', 'DTEND;TZID=Europe/Paris:20310310T100000', 'RRULE:FREQ=DAILY;COUNT=3'),
            $this->event(
                'UID:serie', 'RECURRENCE-ID;TZID=Europe/Paris:20310311T090000',
                'DTSTART;TZID=Europe/Paris:20310311T150000', 'DTEND;TZID=Europe/Paris:20310311T160000'
            )
        );

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-11 15:00 → 2031-03-11 16:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
        ], $this->busy($ics));
    }

    public function testCancelledOverrideRemovesOccurrence(): void
    {
        $ics = $this->ics(
            $this->event('UID:serie', 'DTSTART;TZID=Europe/Paris:20310310T090000', 'DTEND;TZID=Europe/Paris:20310310T100000', 'RRULE:FREQ=DAILY;COUNT=3'),
            $this->event(
                'UID:serie', 'RECURRENCE-ID;TZID=Europe/Paris:20310311T090000', 'STATUS:CANCELLED',
                'DTSTART;TZID=Europe/Paris:20310311T090000', 'DTEND;TZID=Europe/Paris:20310311T100000'
            )
        );

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-12 09:00 → 2031-03-12 10:00',
        ], $this->busy($ics));
    }

    public function testRecurrenceKeepsWallClockTimeAcrossDst(): void
    {
        // Passage à l'heure d'été en France le 30/03/2031 : l'événement de 09:00 reste à 09:00 (heure locale).
        $ics = $this->ics($this->event(
            'UID:1', 'DTSTART;TZID=Europe/Paris:20310328T090000', 'DTEND;TZID=Europe/Paris:20310328T100000', 'RRULE:FREQ=DAILY;COUNT=4'
        ));

        $this->assertSame([
            '2031-03-28 09:00 → 2031-03-28 10:00',
            '2031-03-29 09:00 → 2031-03-29 10:00',
            '2031-03-30 09:00 → 2031-03-30 10:00',
            '2031-03-31 09:00 → 2031-03-31 10:00',
        ], $this->busy($ics));
    }

    public function testOldInfiniteRecurrenceIsExpandedNearTheWindow(): void
    {
        $ics = $this->ics($this->event('UID:1', 'DTSTART:20100104T080000Z', 'DTEND:20100104T090000Z', 'RRULE:FREQ=WEEKLY;BYDAY=MO'));

        $this->assertSame([
            '2031-03-10 09:00 → 2031-03-10 10:00',
            '2031-03-17 09:00 → 2031-03-17 10:00',
        ], $this->busy($ics, '2031-03-10', '2031-03-18'));
    }

    public function testBrokenEventDoesNotInvalidateTheWholeFeed(): void
    {
        $ics = $this->ics(
            $this->event('UID:1', 'DTSTART:pas-une-date', 'DTEND:20310310T100000'),
            $this->event('UID:2', 'DTSTART:20310311T090000', 'DTEND:20310311T100000')
        );

        $this->assertSame(['2031-03-11 09:00 → 2031-03-11 10:00'], $this->busy($ics));
    }

    public function testEmptyCalendarYieldsNothing(): void
    {
        $this->assertSame([], $this->busy($this->ics()));
    }

    public function testInvalidFeedThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->parser->parseBusyPeriods('<html><body>Page de connexion</body></html>', $this->at('2031-03-01'), $this->at('2031-04-01'));
    }
}
