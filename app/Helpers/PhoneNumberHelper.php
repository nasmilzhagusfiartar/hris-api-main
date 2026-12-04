<?php

namespace App\Helpers;

class PhoneNumberHelper
{
    public const INDONESIAN_MOBILE_REGEX = '/^08\d{8,11}$/';

    public const VALIDATION_MESSAGE = 'Phone number must start with 08 and contain 10–13 digits.';

    /**
     * Normalize Indonesian mobile phone numbers to local 08xxxxxxxxxx format (no prefix/dashes/spaces).
     * Accepts: +628xx, +6208xx, 628xx, 6208xx, 08xx, 8xx (with spaces/dashes/dots/parentheses).
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return $trimmed;
        }

        // Remove common visual separators
        $cleaned = preg_replace('/[\s\-\.\(\)]+/', '', $trimmed) ?? $trimmed;

        if (str_starts_with($cleaned, '+620')) {
            return '0'.substr($cleaned, 4);
        }

        if (str_starts_with($cleaned, '+62')) {
            return '0'.substr($cleaned, 3);
        }

        if (str_starts_with($cleaned, '620')) {
            return '0'.substr($cleaned, 3);
        }

        if (str_starts_with($cleaned, '62')) {
            return '0'.substr($cleaned, 2);
        }

        if (str_starts_with($cleaned, '08')) {
            return $cleaned;
        }

        if (str_starts_with($cleaned, '8') && ctype_digit($cleaned)) {
            return '0'.$cleaned;
        }

        return $cleaned;
    }

    /**
     * Format phone for read-only display (e.g. PDF export): normalizes +628xx to 08xx;
     * returns legacy non-normalizable strings safely as-is.
     */
    public static function formatForDisplay(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '-';
        }

        $normalized = self::normalize($value);
        if ($normalized !== null && preg_match(self::INDONESIAN_MOBILE_REGEX, $normalized) === 1) {
            return $normalized;
        }

        return trim($value);
    }

    /**
     * Normalize phone field inside an array of contact objects (e.g. emergency_contacts, family_members).
     *
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    public static function normalizeNestedPhones(array $items, string $key = 'phone'): array
    {
        return array_map(function ($item) use ($key) {
            if (! is_array($item)) {
                return $item;
            }
            if (array_key_exists($key, $item) && is_string($item[$key]) && trim($item[$key]) !== '') {
                $item[$key] = self::normalize($item[$key]);
            }

            return $item;
        }, $items);
    }
}
