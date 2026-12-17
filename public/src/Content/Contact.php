<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Settings;

/**
 * The site's company and contact details, and the addresses of its profiles,
 * entered once in the settings. The contact block, the social block and the
 * theme's footer draw them from here, so a phone number changed once changes
 * everywhere.
 */
final class Contact
{
    public const SETTING = 'site.contact';

    /** Field => its longest value. */
    public const FIELDS = ['company' => 190, 'address' => 500, 'phone' => 40, 'email' => 190, 'tax_id' => 40];

    /** The profiles it keeps an address for, as the social block names them. */
    public const PROFILES = ['facebook', 'instagram', 'x', 'linkedin', 'youtube', 'tiktok'];

    /**
     * Every field and profile, empty when not set.
     *
     * @return array<string, string>
     */
    public static function all(Settings $settings): array
    {
        $stored = $settings->get(self::SETTING);
        $all = [];
        foreach ([...array_keys(self::FIELDS), ...self::PROFILES] as $key) {
            $all[$key] = is_array($stored) && is_string($stored[$key] ?? null) ? $stored[$key] : '';
        }

        return $all;
    }

    /**
     * The values to store, and the fields that cannot be, each with an untranslated message.
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public static function clean(array $input): array
    {
        $clean = [];
        $errors = [];
        foreach (self::FIELDS as $field => $max) {
            $value = is_string($input[$field] ?? null) ? trim(str_replace("\r\n", "\n", $input[$field])) : '';
            // Only the address keeps its line breaks.
            $value = $field === 'address' ? $value : (string) preg_replace('/\s+/u', ' ', $value);
            $clean[$field] = $value;
            if (mb_strlen($value) > $max) {
                $errors[$field] = 'Enter at most %d characters.';
            } elseif ($field === 'email' && $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$field] = 'Enter an email address, such as name@example.com.';
            } elseif ($field === 'phone' && $value !== '' && preg_match('#^\+?[0-9][0-9 ()./-]*$#', $value) !== 1) {
                $errors[$field] = 'Enter a phone number: digits, spaces and a leading +.';
            }
        }
        foreach (self::PROFILES as $profile) {
            $value = is_string($input[$profile] ?? null) ? trim($input[$profile]) : '';
            $clean[$profile] = $value;
            if ($value !== '' && (preg_match('#^https://#i', $value) !== 1 || Html::url($value) === null || strlen($value) > 500)) {
                $errors[$profile] = 'Enter an address that starts with https://.';
            }
        }

        return [$clean, $errors];
    }

    /**
     * The profiles that have an address, as a social block's items.
     *
     * @return list<array{network: string, url: string}>
     */
    public static function profiles(Settings $settings): array
    {
        $items = [];
        foreach (self::all($settings) as $key => $url) {
            if ($url !== '' && in_array($key, self::PROFILES, true)) {
                $items[] = ['network' => $key, 'url' => $url];
            }
        }

        return $items;
    }

    /** A tel: link for a phone number: its digits, with the leading + kept. */
    public static function tel(string $phone): string
    {
        return 'tel:' . (str_starts_with($phone, '+') ? '+' : '') . preg_replace('/\D/', '', $phone);
    }
}
