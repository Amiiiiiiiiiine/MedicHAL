<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

/**
 * Télécharge un flux iCal via les streams PHP, avec des garde-fous :
 *  - uniquement http(s) sur les ports 80/443 ;
 *  - refus des adresses privées, locales ou réservées (anti-SSRF) ;
 *  - la connexion se fait sur l'adresse IP déjà validée (pas de nouvelle résolution DNS : anti DNS-rebinding) ;
 *  - aucune redirection, délai court, taille maximale.
 *
 * Utilisable comme callable(string $url): ?string ; retourne null en cas d'échec.
 */
final class HttpIcalFetcher
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly float $timeoutSeconds = 3.0,
        private readonly int $maxBytes = self::MAX_BYTES,
        private readonly bool $allowPrivateNetworks = false
    ) {
    }

    public function __invoke(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!$this->allowPrivateNetworks && !in_array($port, [80, 443], true)) {
            return null;
        }

        $host = trim($parts['host'], '[]');
        $ip = $this->resolveSafeAddress($host);
        if ($ip === null) {
            return null;
        }

        $target = $scheme . '://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port
            . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeoutSeconds,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'header' => "Host: {$host}\r\nAccept: text/calendar, text/plain;q=0.5\r\nUser-Agent: SanteConnect-iCal/1.0\r\nConnection: close\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
                'SNI_server_name' => $host,
            ],
        ]);

        $body = @file_get_contents($target, false, $context, 0, $this->maxBytes + 1);
        if ($body === false || strlen($body) > $this->maxBytes) {
            return null;
        }

        $status = $this->statusCode($http_response_header ?? []);

        return $status === 200 ? $body : null;
    }

    /**
     * Adresse IP publique de l'hôte, ou null si l'hôte est introuvable ou pointe vers un réseau interne.
     */
    private function resolveSafeAddress(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicAddress($host) ? $host : null;
        }

        if (strcasecmp($host, 'localhost') === 0) {
            return $this->allowPrivateNetworks ? '127.0.0.1' : null;
        }

        $addresses = @gethostbynamel($host);
        if ($addresses === false || $addresses === []) {
            return null;
        }

        // Si une seule des adresses est interne, on refuse l'hôte entier.
        foreach ($addresses as $address) {
            if (!$this->isPublicAddress($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    private function isPublicAddress(string $ip): bool
    {
        if ($this->allowPrivateNetworks) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @param string[] $headers
     */
    private function statusCode(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $code = (int) $m[1];
            }
        }

        return $code ?? 0;
    }
}
