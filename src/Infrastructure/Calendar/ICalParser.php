<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

use App\Domain\Model\TimeSlot;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Parseur iCalendar (RFC 5545) volontairement limité à ce dont on a besoin :
 * extraire les périodes « occupé » d'un flux sur une fenêtre de temps donnée.
 *
 * Gère : dépliage des lignes, VEVENT (VALARM ignoré), DTSTART / DTEND / DURATION,
 * heures UTC (Z), TZID (dont les noms de fuseaux Windows), heures flottantes, journées entières,
 * RRULE (DAILY, WEEKLY + BYDAY, MONTHLY + BYMONTHDAY / BYDAY, YEARLY ; INTERVAL, COUNT, UNTIL),
 * EXDATE, RECURRENCE-ID (occurrence modifiée ou annulée), STATUS:CANCELLED et TRANSP:TRANSPARENT.
 *
 * Non géré : RDATE, EXRULE, BYSETPOS, BYWEEKNO, BYYEARDAY, RANGE=THISANDFUTURE.
 */
final class ICalParser
{
    /** Plafond de périodes générées par règle de récurrence (protège contre les règles pathologiques). */
    private const int MAX_ITERATIONS = 20000;

    /** Noms de fuseaux Windows (Outlook / Exchange) → identifiants IANA. */
    private const array WINDOWS_TIMEZONES = [
        'Romance Standard Time' => 'Europe/Paris',
        'W. Europe Standard Time' => 'Europe/Berlin',
        'Central Europe Standard Time' => 'Europe/Budapest',
        'Central European Standard Time' => 'Europe/Warsaw',
        'GMT Standard Time' => 'Europe/London',
        'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'E. Europe Standard Time' => 'Europe/Chisinau',
        'FLE Standard Time' => 'Europe/Kiev',
        'GTB Standard Time' => 'Europe/Bucharest',
        'Russian Standard Time' => 'Europe/Moscow',
        'Turkey Standard Time' => 'Europe/Istanbul',
        'Eastern Standard Time' => 'America/New_York',
        'Central Standard Time' => 'America/Chicago',
        'Mountain Standard Time' => 'America/Denver',
        'Pacific Standard Time' => 'America/Los_Angeles',
        'Atlantic Standard Time' => 'America/Halifax',
        'SA Pacific Standard Time' => 'America/Bogota',
        'E. South America Standard Time' => 'America/Sao_Paulo',
        'Arabian Standard Time' => 'Asia/Dubai',
        'India Standard Time' => 'Asia/Kolkata',
        'China Standard Time' => 'Asia/Shanghai',
        'Tokyo Standard Time' => 'Asia/Tokyo',
        'AUS Eastern Standard Time' => 'Australia/Sydney',
        'New Zealand Standard Time' => 'Pacific/Auckland',
        'South Africa Standard Time' => 'Africa/Johannesburg',
        'Egypt Standard Time' => 'Africa/Cairo',
        'W. Central Africa Standard Time' => 'Africa/Lagos',
        'UTC' => 'UTC',
    ];

    private const array WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    private DateTimeZone $defaultTimezone;

    public function __construct(?DateTimeZone $defaultTimezone = null)
    {
        $this->defaultTimezone = $defaultTimezone ?? new DateTimeZone(date_default_timezone_get());
    }

    /**
     * Périodes occupées du flux qui rencontrent [$from, $to), triées par début.
     *
     * @return TimeSlot[]
     * @throws InvalidArgumentException si le contenu n'est pas un calendrier iCalendar
     */
    public function parseBusyPeriods(string $ics, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $events = $this->extractEvents($ics);

        // Occurrences modifiées ou annulées (RECURRENCE-ID) : elles remplacent celle du maître.
        $overridden = [];
        foreach ($events as $event) {
            $recurrenceId = $this->parseRecurrenceId($event);
            if ($recurrenceId !== null && isset($event['UID'])) {
                $overridden[$event['UID']['value'] . '|' . $recurrenceId] = true;
            }
        }

        $busy = [];
        foreach ($events as $event) {
            if (!$this->blocksTime($event)) {
                continue;
            }

            try {
                foreach ($this->occurrencesOf($event, $overridden, $from, $to) as [$start, $end]) {
                    if ($start < $to && $end > $from && $end > $start) {
                        $busy[] = [$start, $end];
                    }
                }
            } catch (Throwable) {
                // Un événement illisible ne doit pas invalider tout le flux.
                continue;
            }
        }

        usort($busy, static fn(array $a, array $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        return array_map(
            fn(array $period) => new TimeSlot(
                $period[0]->setTimezone($this->defaultTimezone),
                $period[1]->setTimezone($this->defaultTimezone)
            ),
            $busy
        );
    }

    // ------------------------------------------------------------------ lecture du flux

    /**
     * @return array<int, array<string, array{params: array<string, string>, value: string}|list<array{params: array<string, string>, value: string}>>>
     */
    private function extractEvents(string $ics): array
    {
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        // Dépliage (RFC 5545 §3.1) : une ligne qui commence par un espace ou une tabulation prolonge la précédente.
        $ics = preg_replace("/\n[ \t]/", '', $ics) ?? $ics;
        $lines = explode("\n", $ics);

        $hasCalendar = false;
        $events = [];
        $current = null;
        $ignoredDepth = 0; // profondeur dans un sous-composant de VEVENT (VALARM...)

        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }

            $upper = strtoupper($line);
            if ($upper === 'BEGIN:VCALENDAR') {
                $hasCalendar = true;
                continue;
            }
            if ($upper === 'BEGIN:VEVENT') {
                $current = [];
                $ignoredDepth = 0;
                continue;
            }
            if ($upper === 'END:VEVENT') {
                if ($current !== null) {
                    $events[] = $current;
                }
                $current = null;
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (str_starts_with($upper, 'BEGIN:')) {
                $ignoredDepth++;
                continue;
            }
            if (str_starts_with($upper, 'END:')) {
                $ignoredDepth = max(0, $ignoredDepth - 1);
                continue;
            }
            if ($ignoredDepth > 0) {
                continue;
            }

            $property = $this->parseContentLine($line);
            if ($property === null) {
                continue;
            }

            [$name, $params, $value] = $property;
            if ($name === 'EXDATE') {
                $current['EXDATE'][] = ['params' => $params, 'value' => $value];
            } elseif (!isset($current[$name])) {
                $current[$name] = ['params' => $params, 'value' => $value];
            }
        }

        if (!$hasCalendar) {
            throw new InvalidArgumentException("Le contenu n'est pas un calendrier iCalendar valide.");
        }

        return $events;
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: string}|null
     */
    private function parseContentLine(string $line): ?array
    {
        // Le premier ':' hors guillemets sépare « nom;paramètres » de la valeur.
        $inQuotes = false;
        $colon = null;
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            if ($char === '"') {
                $inQuotes = !$inQuotes;
            } elseif ($char === ':' && !$inQuotes) {
                $colon = $i;
                break;
            }
        }
        if ($colon === null) {
            return null;
        }

        $head = substr($line, 0, $colon);
        $value = substr($line, $colon + 1);

        $segments = $this->splitOutsideQuotes($head, ';');
        $name = strtoupper(trim((string) array_shift($segments)));
        if ($name === '') {
            return null;
        }

        $params = [];
        foreach ($segments as $segment) {
            $eq = strpos($segment, '=');
            if ($eq === false) {
                continue;
            }
            $params[strtoupper(trim(substr($segment, 0, $eq)))] = trim(substr($segment, $eq + 1), " \t\"");
        }

        return [$name, $params, $value];
    }

    /**
     * @return string[]
     */
    private function splitOutsideQuotes(string $text, string $separator): array
    {
        $parts = [];
        $buffer = '';
        $inQuotes = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '"') {
                $inQuotes = !$inQuotes;
            }
            if ($char === $separator && !$inQuotes) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        $parts[] = $buffer;

        return $parts;
    }

    // ------------------------------------------------------------------ règles de gestion

    private function blocksTime(array $event): bool
    {
        if (strtoupper(trim($event['STATUS']['value'] ?? '')) === 'CANCELLED') {
            return false;
        }
        if (strtoupper(trim($event['TRANSP']['value'] ?? '')) === 'TRANSPARENT') {
            return false;
        }

        return isset($event['DTSTART']);
    }

    private function parseRecurrenceId(array $event): ?string
    {
        if (!isset($event['RECURRENCE-ID'])) {
            return null;
        }

        try {
            [$moment] = $this->parseDateValue($event['RECURRENCE-ID']['value'], $event['RECURRENCE-ID']['params']);
        } catch (Throwable) {
            return null;
        }

        return (string) $moment->getTimestamp();
    }

    /**
     * @param array<string, true> $overridden
     * @return iterable<array{0: DateTimeImmutable, 1: DateTimeImmutable}>
     */
    private function occurrencesOf(array $event, array $overridden, DateTimeImmutable $from, DateTimeImmutable $to): iterable
    {
        [$start, $isAllDay] = $this->parseDateValue($event['DTSTART']['value'], $event['DTSTART']['params']);
        $durationSeconds = $this->durationSeconds($event, $start, $isAllDay);
        if ($durationSeconds <= 0) {
            return; // événement instantané : ne bloque rien
        }

        // Occurrence modifiée : un seul créneau, celui de l'événement lui-même.
        if (isset($event['RECURRENCE-ID']) || !isset($event['RRULE'])) {
            yield [$start, $start->modify(sprintf('+%d seconds', $durationSeconds))];

            return;
        }

        $excluded = $this->excludedMoments($event);
        $uid = $event['UID']['value'] ?? null;

        foreach ($this->expandRule($start, $event['RRULE']['value'], $from, $to, $durationSeconds) as $occurrenceStart) {
            $timestamp = $occurrenceStart->getTimestamp();
            if (isset($excluded['timestamps'][$timestamp]) || isset($excluded['days'][$occurrenceStart->format('Ymd')])) {
                continue;
            }
            if ($uid !== null && isset($overridden[$uid . '|' . $timestamp])) {
                continue;
            }

            $occurrenceEnd = $occurrenceStart->modify(sprintf('+%d seconds', $durationSeconds));
            if ($occurrenceEnd <= $from) {
                continue;
            }

            yield [$occurrenceStart, $occurrenceEnd];
        }
    }

    private function durationSeconds(array $event, DateTimeImmutable $start, bool $isAllDay): int
    {
        if (isset($event['DTEND'])) {
            [$end] = $this->parseDateValue($event['DTEND']['value'], $event['DTEND']['params']);

            return $end->getTimestamp() - $start->getTimestamp();
        }

        if (isset($event['DURATION'])) {
            return $this->parseDuration($event['DURATION']['value']);
        }

        // Sans DTEND ni DURATION : une journée entière dure un jour, un événement horodaté est instantané.
        return $isAllDay ? 86400 : 0;
    }

    private function parseDuration(string $value): int
    {
        if (preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($value), $m) !== 1) {
            throw new InvalidArgumentException('Durée iCal invalide.');
        }

        $seconds = ((int) ($m[2] ?? 0)) * 604800
            + ((int) ($m[3] ?? 0)) * 86400
            + ((int) ($m[4] ?? 0)) * 3600
            + ((int) ($m[5] ?? 0)) * 60
            + ((int) ($m[6] ?? 0));

        return ($m[1] ?? '') === '-' ? -$seconds : $seconds;
    }

    /**
     * @return array{timestamps: array<int, true>, days: array<string, true>}
     */
    private function excludedMoments(array $event): array
    {
        $excluded = ['timestamps' => [], 'days' => []];
        foreach ($event['EXDATE'] ?? [] as $exdate) {
            foreach (explode(',', $exdate['value']) as $value) {
                try {
                    [$moment, $isDate] = $this->parseDateValue(trim($value), $exdate['params']);
                } catch (Throwable) {
                    continue;
                }
                if ($isDate) {
                    $excluded['days'][$moment->format('Ymd')] = true;
                } else {
                    $excluded['timestamps'][$moment->getTimestamp()] = true;
                }
            }
        }

        return $excluded;
    }

    // ------------------------------------------------------------------ dates

    /**
     * @param array<string, string> $params
     * @return array{0: DateTimeImmutable, 1: bool} Instant et indicateur « journée entière »
     */
    private function parseDateValue(string $value, array $params): array
    {
        $value = trim($value);
        $isDate = strtoupper($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value) === 1;

        if ($isDate) {
            $moment = DateTimeImmutable::createFromFormat('!Ymd', substr($value, 0, 8), $this->defaultTimezone);
            if ($moment === false) {
                throw new InvalidArgumentException('Date iCal invalide : ' . $value);
            }

            return [$moment, true];
        }

        if (preg_match('/^(\d{8}T\d{6})(Z?)$/i', $value, $m) !== 1) {
            throw new InvalidArgumentException('Date-heure iCal invalide : ' . $value);
        }

        $timezone = $m[2] !== '' ? new DateTimeZone('UTC') : $this->resolveTimezone($params['TZID'] ?? null);
        $moment = DateTimeImmutable::createFromFormat('!Ymd\THis', $m[1], $timezone);
        if ($moment === false) {
            throw new InvalidArgumentException('Date-heure iCal invalide : ' . $value);
        }

        return [$moment, false];
    }

    private function resolveTimezone(?string $tzid): DateTimeZone
    {
        if ($tzid === null || $tzid === '') {
            return $this->defaultTimezone; // heure flottante
        }

        $tzid = trim($tzid, " \t\"");
        $tzid = ltrim($tzid, '/');
        $candidates = [self::WINDOWS_TIMEZONES[$tzid] ?? null, $tzid];
        // Certains clients préfixent l'identifiant (ex. « /mozilla.org/20070129_1/Europe/Paris »).
        if (preg_match('#((?:Africa|America|Antarctica|Asia|Atlantic|Australia|Europe|Indian|Pacific)/[A-Za-z_\-+/0-9]+)$#', $tzid, $m) === 1) {
            $candidates[] = $m[1];
        }

        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            try {
                return new DateTimeZone($candidate);
            } catch (Throwable) {
                continue;
            }
        }

        return $this->defaultTimezone;
    }

    // ------------------------------------------------------------------ récurrences

    /**
     * Génère les débuts d'occurrence dans l'ordre chronologique, jusqu'à $limit (exclu) ou à la fin de la règle.
     * DTSTART est toujours la première occurrence (RFC 5545 §3.8.5.3).
     *
     * @return iterable<DateTimeImmutable>
     */
    private function expandRule(
        DateTimeImmutable $start,
        string $rrule,
        DateTimeImmutable $from,
        DateTimeImmutable $limit,
        int $durationSeconds
    ): iterable {
        $rule = [];
        foreach (explode(';', $rrule) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) {
                $rule[strtoupper(trim($pair[0]))] = trim($pair[1]);
            }
        }

        $count = isset($rule['COUNT']) ? max(0, (int) $rule['COUNT']) : null;
        $until = isset($rule['UNTIL']) ? $this->parseUntil($rule['UNTIL']) : null;

        if ($this->mustStop($start, $until, $limit, $count, 0)) {
            return;
        }
        yield $start;
        $emitted = 1;

        $freq = strtoupper($rule['FREQ'] ?? '');
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return; // fréquence non gérée : seule la première occurrence est retenue
        }

        $interval = max(1, (int) ($rule['INTERVAL'] ?? 1));
        $byDay = $this->parseByDay($rule['BYDAY'] ?? '');
        $byMonthDay = $this->parseIntList($rule['BYMONTHDAY'] ?? '');
        $byMonth = $this->parseIntList($rule['BYMONTH'] ?? '');
        $weekStart = self::WEEKDAYS[strtoupper($rule['WKST'] ?? 'MO')] ?? 1;

        // Sans COUNT, on saute directement près de la fenêtre demandée au lieu de parcourir tout l'historique.
        $firstPeriod = $count === null ? $this->periodsToSkip($freq, $start, $from, $interval, $durationSeconds) : 0;

        $periods = match ($freq) {
            'DAILY' => $this->dailyPeriods($start, $interval, $byDay, $byMonth, $firstPeriod),
            'WEEKLY' => $this->weeklyPeriods($start, $interval, $byDay, $weekStart, $firstPeriod),
            'MONTHLY' => $this->monthlyPeriods($start, $interval, $byDay, $byMonthDay, $byMonth, $firstPeriod),
            default => $this->yearlyPeriods($start, $interval, $byDay, $byMonthDay, $byMonth, $firstPeriod),
        };

        $iterations = 0;
        foreach ($periods as [$periodStart, $candidates]) {
            if (++$iterations > self::MAX_ITERATIONS || $periodStart >= $limit) {
                return;
            }

            usort($candidates, static fn(DateTimeImmutable $a, DateTimeImmutable $b) => $a <=> $b);
            foreach ($candidates as $candidate) {
                if ($candidate <= $start) {
                    continue;
                }
                if ($this->mustStop($candidate, $until, $limit, $count, $emitted)) {
                    return;
                }

                yield $candidate;
                $emitted++;
            }
        }
    }

    private function mustStop(DateTimeImmutable $moment, ?DateTimeImmutable $until, DateTimeImmutable $limit, ?int $count, int $emitted): bool
    {
        return ($count !== null && $emitted >= $count)
            || ($until !== null && $moment > $until)
            || $moment >= $limit;
    }

    private function periodsToSkip(string $freq, DateTimeImmutable $start, DateTimeImmutable $from, int $interval, int $durationSeconds): int
    {
        $elapsed = $from->getTimestamp() - $start->getTimestamp() - $durationSeconds;
        if ($elapsed <= 0) {
            return 0;
        }

        // Longueur maximale d'une période : le saut ne dépasse donc jamais la fenêtre.
        $periodSeconds = match ($freq) {
            'DAILY' => 86400,
            'WEEKLY' => 7 * 86400,
            'MONTHLY' => 31 * 86400,
            default => 366 * 86400,
        } * $interval;

        return max(0, intdiv($elapsed, $periodSeconds) - 1);
    }

    private function parseUntil(string $value): ?DateTimeImmutable
    {
        try {
            [$moment, $isDate] = $this->parseDateValue($value, []);
        } catch (Throwable) {
            return null;
        }

        // UNTIL au format DATE : inclusif jusqu'à la fin de la journée.
        return $isDate ? $moment->modify('+1 day -1 second') : $moment;
    }

    /**
     * @return int[]
     */
    private function parseIntList(string $value): array
    {
        if ($value === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', explode(',', $value)),
            static fn(int $number) => $number !== 0
        ));
    }

    /**
     * @return list<array{0: int|null, 1: int}> Paires (ordinal ou null, jour ISO 1-7)
     */
    private function parseByDay(string $value): array
    {
        $days = [];
        foreach (explode(',', $value) as $token) {
            if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/i', trim($token), $m) === 1) {
                $days[] = [$m[1] !== '' ? (int) $m[1] : null, self::WEEKDAYS[strtoupper($m[2])]];
            }
        }

        return $days;
    }

    /**
     * @param list<array{0: int|null, 1: int}> $byDay
     * @param int[] $byMonth
     * @return iterable<array{0: DateTimeImmutable, 1: list<DateTimeImmutable>}> (début de période, candidats)
     */
    private function dailyPeriods(DateTimeImmutable $start, int $interval, array $byDay, array $byMonth, int $firstPeriod): iterable
    {
        $weekdays = array_column($byDay, 1);
        for ($k = $firstPeriod; ; $k++) {
            $day = $start->modify(sprintf('+%d days', $k * $interval));
            $matches = ($weekdays === [] || in_array((int) $day->format('N'), $weekdays, true))
                && ($byMonth === [] || in_array((int) $day->format('n'), $byMonth, true));

            yield [$day, $matches ? [$day] : []];
        }
    }

    /**
     * @param list<array{0: int|null, 1: int}> $byDay
     * @return iterable<array{0: DateTimeImmutable, 1: list<DateTimeImmutable>}>
     */
    private function weeklyPeriods(DateTimeImmutable $start, int $interval, array $byDay, int $weekStart, int $firstPeriod): iterable
    {
        $weekdays = $byDay !== [] ? array_column($byDay, 1) : [(int) $start->format('N')];
        $offset = ((int) $start->format('N') - $weekStart + 7) % 7;
        $anchor = $start->modify(sprintf('-%d days', $offset));

        for ($k = $firstPeriod; ; $k++) {
            $weekFirstDay = $anchor->modify(sprintf('+%d weeks', $k * $interval));
            $candidates = [];
            foreach ($weekdays as $weekday) {
                $candidates[] = $weekFirstDay->modify(sprintf('+%d days', ($weekday - $weekStart + 7) % 7));
            }

            yield [$weekFirstDay->setTime(0, 0, 0), $candidates];
        }
    }

    /**
     * @param list<array{0: int|null, 1: int}> $byDay
     * @param int[] $byMonthDay
     * @param int[] $byMonth
     * @return iterable<array{0: DateTimeImmutable, 1: list<DateTimeImmutable>}>
     */
    private function monthlyPeriods(DateTimeImmutable $start, int $interval, array $byDay, array $byMonthDay, array $byMonth, int $firstPeriod): iterable
    {
        $anchor = $start->setDate((int) $start->format('Y'), (int) $start->format('n'), 1);

        for ($k = $firstPeriod; ; $k++) {
            $month = $anchor->modify(sprintf('+%d months', $k * $interval));
            $monthNumber = (int) $month->format('n');
            $periodStart = $month->setTime(0, 0, 0);

            if ($byMonth !== [] && !in_array($monthNumber, $byMonth, true)) {
                yield [$periodStart, []];
                continue;
            }

            yield [$periodStart, $this->datesInMonth($month, $start, $byDay, $byMonthDay)];
        }
    }

    /**
     * @param list<array{0: int|null, 1: int}> $byDay
     * @param int[] $byMonthDay
     * @param int[] $byMonth
     * @return iterable<array{0: DateTimeImmutable, 1: list<DateTimeImmutable>}>
     */
    private function yearlyPeriods(DateTimeImmutable $start, int $interval, array $byDay, array $byMonthDay, array $byMonth, int $firstPeriod): iterable
    {
        $months = $byMonth !== [] ? $byMonth : [(int) $start->format('n')];

        for ($k = $firstPeriod; ; $k++) {
            $year = (int) $start->format('Y') + $k * $interval;
            $candidates = [];
            foreach ($months as $monthNumber) {
                if ($monthNumber < 1 || $monthNumber > 12) {
                    continue;
                }
                $month = $start->setDate($year, $monthNumber, 1);
                array_push($candidates, ...$this->datesInMonth($month, $start, $byDay, $byMonthDay));
            }

            yield [$start->setDate($year, 1, 1)->setTime(0, 0, 0), $candidates];
        }
    }

    /**
     * Dates d'un mois répondant à BYDAY / BYMONTHDAY (à défaut : le même quantième que DTSTART).
     *
     * @param list<array{0: int|null, 1: int}> $byDay
     * @param int[] $byMonthDay
     * @return list<DateTimeImmutable>
     */
    private function datesInMonth(DateTimeImmutable $month, DateTimeImmutable $start, array $byDay, array $byMonthDay): array
    {
        $year = (int) $month->format('Y');
        $monthNumber = (int) $month->format('n');
        $daysInMonth = (int) $month->format('t');

        $allowedMonthDays = $this->resolveMonthDays($byMonthDay, $daysInMonth);
        $dayNumbers = [];

        if ($byDay !== []) {
            foreach ($byDay as [$ordinal, $weekday]) {
                foreach ($this->weekdaysInMonth($year, $monthNumber, $daysInMonth, $weekday, $ordinal) as $dayNumber) {
                    if ($byMonthDay === [] || in_array($dayNumber, $allowedMonthDays, true)) {
                        $dayNumbers[] = $dayNumber;
                    }
                }
            }
        } elseif ($byMonthDay !== []) {
            $dayNumbers = $allowedMonthDays;
        } else {
            $sameDay = (int) $start->format('j');
            if ($sameDay <= $daysInMonth) {
                $dayNumbers[] = $sameDay; // le 31 n'existe pas dans tous les mois : occurrence ignorée
            }
        }

        return array_map(
            static fn(int $dayNumber) => $month->setDate($year, $monthNumber, $dayNumber)
                ->setTime((int) $start->format('G'), (int) $start->format('i'), (int) $start->format('s')),
            $dayNumbers
        );
    }

    /**
     * @param int[] $monthDays Jours du mois, éventuellement négatifs (-1 = dernier jour)
     * @return int[]
     */
    private function resolveMonthDays(array $monthDays, int $daysInMonth): array
    {
        $resolved = [];
        foreach ($monthDays as $day) {
            $number = $day > 0 ? $day : $daysInMonth + $day + 1;
            if ($number >= 1 && $number <= $daysInMonth) {
                $resolved[] = $number;
            }
        }

        return $resolved;
    }

    /**
     * Numéros de jour du mois correspondant à un jour de semaine (avec ordinal optionnel : 1MO, -1FR...).
     *
     * @return int[]
     */
    private function weekdaysInMonth(int $year, int $month, int $daysInMonth, int $weekday, ?int $ordinal): array
    {
        $matches = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            if ((int) date('N', mktime(12, 0, 0, $month, $day, $year)) === $weekday) {
                $matches[] = $day;
            }
        }

        if ($ordinal === null) {
            return $matches;
        }

        $index = $ordinal > 0 ? $ordinal - 1 : count($matches) + $ordinal;

        return isset($matches[$index]) ? [$matches[$index]] : [];
    }
}
