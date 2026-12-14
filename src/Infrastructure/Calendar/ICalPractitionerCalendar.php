<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

use App\Domain\Model\Practitioner;
use App\Domain\Service\PractitionerCalendarInterface;
use Closure;
use DateTimeImmutable;
use Throwable;

/**
 * Calendrier personnel d'un praticien lu depuis une URL iCal.
 *
 * Politique en cas d'échec du flux (réseau, flux invalide, URL refusée) : « fail-open ».
 * Un calendrier injoignable ne doit pas empêcher la prise de rendez-vous : l'erreur est journalisée
 * et le praticien est considéré comme libre côté calendrier personnel.
 */
final class ICalPractitionerCalendar implements PractitionerCalendarInterface
{
    /** @var Closure(string): ?string */
    private readonly Closure $fetcher;

    /** @var Closure(string): void */
    private readonly Closure $logger;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @var array<string, array{expires: int, body: ?string}> */
    private array $cache = [];

    /**
     * @param (callable(string): ?string)|null $fetcher Retourne le contenu du flux ou null en cas d'échec
     * @param (callable(string): void)|null $logger
     * @param (callable(): int)|null $clock Horloge UNIX (injectable pour les tests)
     */
    public function __construct(
        ?callable $fetcher = null,
        private readonly ICalParser $parser = new ICalParser(),
        private readonly int $cacheTtlSeconds = 60,
        ?callable $logger = null,
        ?callable $clock = null
    ) {
        $this->fetcher = Closure::fromCallable($fetcher ?? new HttpIcalFetcher());
        $this->logger = Closure::fromCallable($logger ?? static fn(string $message) => error_log($message));
        $this->clock = Closure::fromCallable($clock ?? static fn(): int => time());
    }

    public function getBusyPeriods(Practitioner $practitioner, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $url = $practitioner->getIcalUrl();
        if ($url === null || $url === '') {
            return [];
        }

        try {
            $body = $this->fetch($url);
            if ($body === null || trim($body) === '') {
                ($this->logger)(sprintf('[ical] flux indisponible pour le praticien %s : calendrier ignoré.', $practitioner->getId()));

                return [];
            }

            return $this->parser->parseBusyPeriods($body, $from, $to);
        } catch (Throwable $e) {
            ($this->logger)(sprintf('[ical] flux invalide pour le praticien %s (%s) : calendrier ignoré.', $practitioner->getId(), $e->getMessage()));

            return [];
        }
    }

    private function fetch(string $url): ?string
    {
        $now = ($this->clock)();
        $cached = $this->cache[$url] ?? null;
        if ($cached !== null && $cached['expires'] > $now) {
            return $cached['body'];
        }

        $body = ($this->fetcher)($url);
        if ($this->cacheTtlSeconds > 0) {
            $this->cache[$url] = ['expires' => $now + $this->cacheTtlSeconds, 'body' => $body];
        }

        return $body;
    }
}
