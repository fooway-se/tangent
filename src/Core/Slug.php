<?php

declare(strict_types=1);

namespace Tangent\Core;

final class Slug
{
    public static function fromName(string $name, string $fallback, int $maxLength): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $source = is_string($ascii) ? $ascii : $name;
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $source), '-'));
        return mb_substr($slug === '' ? $fallback : $slug, 0, $maxLength, 'UTF-8');
    }
}
