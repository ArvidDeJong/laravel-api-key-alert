<?php

namespace Darvis\LaravelApiKeyAlert\Support;

use Illuminate\Support\Arr;

/**
 * Finds the name of the key a request was sent with, so an alert says which of several keys of
 * one service failed (GOOGLE_KEY_PHP rather than "google"). Only the name leaves this class,
 * never the value.
 */
final class KeyName
{
    /**
     * Header names that carry a key.
     *
     * @var array<int, string>
     */
    private const SECRET_HEADERS = ['api-key', 'authorization', 'x-api-key', 'x-goog-api-key'];

    /**
     * Values this short are no key; matching them would name a random setting.
     */
    private const MIN_LENGTH = 8;

    /**
     * The name of the key in the url's query string or in the headers, or null when none is known.
     *
     * @param  array<string, mixed>  $headers
     */
    public static function fromRequest(string $url, array $headers = []): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        foreach ($query as $name => $value) {
            if (is_string($value) && Redactor::isSecretParameter((string) $name) && ($found = self::of($value)) !== null) {
                return $found;
            }
        }

        foreach ($headers as $name => $values) {
            if (! in_array(strtolower((string) $name), self::SECRET_HEADERS, true)) {
                continue;
            }

            foreach ((array) $values as $value) {
                $value = (string) preg_replace('/^(?:Bearer|AccessKey)\s+/i', '', trim((string) $value));

                if (($found = self::of($value)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * The name of a key value: the environment variable that holds it, the name under
     * "required.keys", the config key of the app, or a combination such as
     * "GOOGLE_KEY_PHP (services.google.maps_php_key)". Null when the value is found nowhere.
     */
    public static function of(string $value): ?string
    {
        if (mb_strlen($value) < self::MIN_LENGTH) {
            return null;
        }

        $names = array_unique(array_filter([
            self::environmentVariable($value) ?? self::requiredKey($value),
            self::configKey($value),
        ]));

        if ($names === []) {
            return null;
        }

        return count($names) === 1 ? reset($names) : $names[0].' ('.$names[1].')';
    }

    /**
     * Only when the .env is loaded: with a cached config Laravel doesn't read it.
     */
    private static function environmentVariable(string $value): ?string
    {
        foreach ([$_ENV, $_SERVER] as $variables) {
            foreach ($variables as $name => $candidate) {
                if (is_string($name) && $candidate === $value && preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1) {
                    return $name;
                }
            }
        }

        return null;
    }

    private static function requiredKey(string $value): ?string
    {
        $name = array_search($value, ApiKeyAlertConfig::requiredKeys(), true);

        return is_string($name) ? $name : null;
    }

    /**
     * The config key of the app that holds the value. The package's own config is skipped, since
     * the check repeats the key there.
     */
    private static function configKey(string $value): ?string
    {
        foreach (Arr::dot((array) config()->all()) as $name => $candidate) {
            if ($candidate === $value && ! str_starts_with((string) $name, 'api-key-alert.')) {
                return (string) $name;
            }
        }

        return null;
    }
}
