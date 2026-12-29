<?php

declare(strict_types=1);

namespace App\Cms\Domain;

final class MenuLink
{
    public static function isSafe(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\\\\]/u', $url)) return false;
        if (str_starts_with($url, '/')) return !str_starts_with($url, '//');
        if (str_starts_with($url, '#')) return 1 === preg_match('/^#[A-Za-z][A-Za-z0-9_.:~-]*$/', $url);
        if (str_starts_with(mb_strtolower($url), 'mailto:')) {
            [$address, $query] = array_pad(explode('?', substr($url, 7), 2), 2, '');
            if (false === filter_var($address, FILTER_VALIDATE_EMAIL)) return false;
            if ($query === '') return true;
            if (1 !== preg_match('/^subject=([\pL\pN._~%+\-]+)$/uD', $query, $matches)) return false;
            if (1 === preg_match('/%(?![0-9A-Fa-f]{2})/', $matches[1])) return false;

            return 0 === preg_match('/[\x00-\x1F\x7F]/', rawurldecode($matches[1]));
        }
        if (str_starts_with(mb_strtolower($url), 'tel:')) return 1 === preg_match('/^tel:\+?[0-9][0-9(). -]{5,24}$/i', $url);
        if (false === filter_var($url, FILTER_VALIDATE_URL)) return false;

        return in_array(mb_strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
