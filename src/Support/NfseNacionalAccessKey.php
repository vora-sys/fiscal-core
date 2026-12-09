<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Support;

final class NfseNacionalAccessKey
{
    public static function normalize(string $value): string
    {
        $value = trim($value);
        $upper = strtoupper($value);
        $key = str_starts_with($upper, 'NFS') ? substr($upper, 3) : $upper;
        if (self::matches($key, '1.02')) {
            return $key;
        }

        // Older callers may pass a punctuated numeric key.
        if (preg_match('/\A[0-9. \t-]+\z/', $key)) {
            $digits = preg_replace('/\D/', '', $key);
            if (strlen($digits) === 50) {
                return $digits;
            }
        }

        return $value;
    }

    public static function matches(string $key, string $version): bool
    {
        $pattern = version_compare($version, '1.02', '>=')
            ? '/\A[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]\z/'
            : '/\A[0-9]{50}\z/';

        return preg_match($pattern, $key) === 1;
    }
}
