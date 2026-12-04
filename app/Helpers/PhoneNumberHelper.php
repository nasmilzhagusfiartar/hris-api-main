<?php

namespace App\Helpers;

class PhoneNumberHelper
{
    public const INDONESIAN_MOBILE_REGEX = '/^\+628\d{7,11}$/';

    public const VALIDATION_MESSAGE = 'Phone number must be a valid Indonesian mobile number (e.g. +62 812-3456-7890).';

    /**
     * Normalize Indonesian mobile phone numbers to E.164 format (+628xxxxxxxxx).
     * Accepts: 08xx, 628xx, +628xx, +6208xx, 8xx (with spaces/dashes/dots/parentheses).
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
            return '+62'.substr($cleaned, 4);
        }

        if (str_starts_with($cleaned, '+62')) {
            return $cleaned;
        }

        if (str_starts_with($cleaned, '620')) {
            return '+62'.substr($cleaned, 3);
        }

        if (str_starts_with($cleaned, '62')) {
            return '+'.$cleaned;
        }

        if (str_starts_with($cleaned, '08')) {
            return '+62'.substr($cleaned, 1);
        }

        if (str_starts_with($cleaned, '8') && ctype_digit($cleaned)) {
            return '+62'.$cleaned;
        }

        return $cleaned;
    }

    /**
     * Normalize phone field inside an array of contact objects (e.g. emergency_contacts).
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
