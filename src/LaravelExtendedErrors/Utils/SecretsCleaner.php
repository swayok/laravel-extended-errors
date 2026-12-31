<?php

declare(strict_types=1);

namespace LaravelExtendedErrors\Utils;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Makes data fit for a report: without secrets, and with only scalars and arrays in it.
 * Secrets are recognized by the names of fields and of URL parameters.
 */
class SecretsCleaner
{
    /** Shown instead of a secret. */
    public const HIDDEN = '******';

    /** Data nested deeper than this is not read; PHP has the same limit for forms. */
    protected const MAX_DEPTH = 64;

    /**
     * Names of fields with secrets, in any letter case: newPassword, pwd, api_token, apiKey, private_key, client_secret,
     * credential, signature, Authorization, session_id, card_number, cvv.
     */
    protected const SECRET_NAMES = '~pass(word|phrase|wd)?|pwd|secret|token|credential|signature|authorization|cookie|session_?id'
        . '|(api|private|access|auth|encryption|signing|client|app|license|ssh|master|consumer|push)[_-]?key'
        . '|cvv|cvc|credit[_-]?card|(card|cc)[_-]?(number|(num|no)(?![a-z]))~i';

    /** Whole names of fields with codes to sign in or to confirm something: code, passcode, otp_code, recovery_codes, pin. */
    protected const CODE_NAMES = '~^((pass|otp|totp|auth|authorization|login|sign[_-]?in|verification|verify|confirm|confirmation'
        . '|one[_-]?time|two[_-]?factor|2fa|mfa|recovery|backup|security|reset|email|sms|phone)?[_-]?codes?|otp|totp|pin)$~i';

    /**
     * Data with secrets hidden at any depth, also in addresses.
     *
     * @throws \LengthException when the data is nested too deep
     */
    public static function cleanArray(array $data): array
    {
        return static::cleanLevel($data, 0);
    }

    /**
     * Cookies with only their names: any of them may sign somebody in.
     */
    public static function cleanCookies(array $cookies): array
    {
        return array_map(
            static fn (mixed $value): mixed => static::isEmpty($value) ? $value : static::HIDDEN,
            $cookies
        );
    }

    /**
     * Address with the values of secret parameters hidden, in the query and in the fragment.
     */
    public static function cleanUrl(string $url): string
    {
        $length = strcspn($url, '?#');
        return substr($url, 0, $length) . static::cleanQuery(substr($url, $length));
    }

    /**
     * Query string with the values of secret parameters hidden.
     */
    public static function cleanQuery(string $query): string
    {
        // Without a result the query would be lost for the report, but never shown with secrets.
        return (string)preg_replace_callback(
            '~([^?&#=]+)=([^?&#]+)~',
            static function (array $match): string {
                [$parameter, $name, $value] = $match;
                if (static::isSecretName(urldecode($name))) {
                    return $name . '=' . static::HIDDEN;
                }
                // An address inside the address: next=%2Fconfirm%3Ftoken%3D...
                $decoded = urldecode($value);
                $clean = static::cleanText($decoded);
                return $clean === $decoded ? $parameter : $name . '=' . urlencode($clean);
            },
            $query
        );
    }

    protected static function cleanLevel(array $data, int $depth): array
    {
        if ($depth > static::MAX_DEPTH) {
            throw new \LengthException('Data is nested too deep.');
        }
        $clean = [];
        foreach ($data as $name => $value) {
            $isSecret = is_string($name) && !static::isEmpty($value) && static::isSecretName($name);
            $clean[$name] = $isSecret ? static::HIDDEN : static::cleanValue($value, $depth);
        }
        return $clean;
    }

    protected static function cleanValue(mixed $value, int $depth): mixed
    {
        if ($value instanceof \Throwable) {
            return get_class($value) . ': ' . $value->getMessage() . ' in ' . $value->getFile() . ' line ' . $value->getLine();
        }
        if ($value instanceof \UnitEnum) {
            return $value instanceof \BackedEnum ? $value->value : $value->name;
        }
        if ($value instanceof \JsonSerializable) {
            // The answer may be another object, or this one again: the depth ends that.
            return static::cleanLevel([$value->jsonSerialize()], $depth + 1)[0];
        }
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        } elseif ($value instanceof \stdClass) {
            $value = (array)$value;
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        }
        return match (true) {
            is_array($value) => static::cleanLevel($value, $depth + 1),
            is_string($value) => static::cleanText($value),
            is_object($value) => get_class($value),
            is_resource($value) => 'resource',
            is_float($value) && !is_finite($value) => is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'),
            default => $value,
        };
    }

    /**
     * Text, cleaned like an address when it is one.
     */
    protected static function cleanText(string $text): string
    {
        return preg_match('~^(\w[\w+.-]*://|/)[^\s?#]*[?#]\S~', $text) === 1 ? static::cleanUrl($text) : $text;
    }

    /**
     * Whether the name, such as `form[password]`, is that of a secret.
     */
    protected static function isSecretName(string $name): bool
    {
        if (preg_match(static::SECRET_NAMES, $name) === 1) {
            return true;
        }
        foreach (explode('[', str_replace(']', '', $name)) as $part) {
            if (preg_match(static::CODE_NAMES, trim($part)) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether there is nothing to hide; it is good to know that a password was empty.
     */
    protected static function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', [], true, false], true);
    }
}
