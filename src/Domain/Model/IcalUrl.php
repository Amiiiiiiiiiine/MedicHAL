<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Validation et normalisation de l'URL d'un calendrier iCal personnel.
 */
final class IcalUrl
{
    private const int MAX_LENGTH = 2048;

    private function __construct()
    {
    }

    /**
     * Retourne l'URL normalisée (http/https, webcal:// converti en https://) ou null si elle est invalide.
     */
    public static function normalize(string $raw): ?string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            return null;
        }

        if (preg_match('#^webcals?://#i', $url) === 1) {
            $url = 'https://' . preg_replace('#^webcals?://#i', '', $url);
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }
}
