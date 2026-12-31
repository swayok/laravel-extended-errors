<?php

declare(strict_types=1);

namespace LaravelExtendedErrors\Utils;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\Response as ClientResponse;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Makes data fit for a report: without secrets, and with only scalars and arrays in it.
 * Secrets are recognized by the names of fields and of URL parameters.
 */
class SecretsCleaner
{
    /** Shown instead of a secret. */
    public const HIDDEN = '******';

    /** Shown instead of a text that cannot be searched for secrets. */
    protected const UNREADABLE = '(this text could not be read)';

    /** Longer names of fields are not shown. */
    protected const MAX_NAME_LENGTH = 1000;

    /** Data nested deeper than this is not read; PHP has the same limit for forms. */
    protected const MAX_DEPTH = 64;

    /** Most values that are read: data may contain itself several times. */
    protected const MAX_VALUES = 100000;

    /** Most bytes of all texts together that are read, so that nobody can keep the server busy with an error. */
    protected const MAX_TEXT = 1000000;

    /** A value inside a value of a text, such as an address in the parameter of an address, is read down to this depth. */
    protected const MAX_TEXT_DEPTH = 5;

    /**
     * Names of fields with secrets, in snake case: new_password, pwd, api_token, api_key, client_secret, credential, signature,
     * authorization, session_id, card_number, cvv, php_auth_pw, code_verifier.
     */
    protected const SECRET_NAMES = '~pass(word|phrase|wd)?|pwd|secret|token|credential|signature|authorization|cookie|session_?id'
        . '|(api|private|access|auth|encryption|signing|client|app|license|ssh|master|consumer|push)_?key'
        . '|auth_?pw|code_?verifier|cvv|cvc|credit_?card|(card|cc)_?(number|(num|no)(?![a-z]))'
        . '|(^|_)(otp|totp|pin|jwt)$|^(key|sig|bearer)$~i';

    /** Any code may sign in or confirm something: code, access_code, two_factor_recovery_codes... */
    protected const CODE_NAMES = '~(^|_|auth|otp|sms|pin|login|verification|confirmation|recovery|backup|security|access)codes?$~i';

    /** ...except these. */
    protected const PUBLIC_CODE_NAMES = '~(^|_)(country|region|state|city|area|dial|postal|post|zip|lang|language|locale|currency'
        . '|status|error|exit|response|http|result|reason|sql|exception|product|item|category|type|color|bar|source)_codes?$~i';

    protected static int $valuesLeft = self::MAX_VALUES;

    protected static int $textLeft = self::MAX_TEXT;

    /**
     * Data with secrets hidden at any depth, also in texts. A value that cannot be read is replaced with a note about that:
     * this method does not throw.
     */
    public static function cleanArray(array $data): array
    {
        static::$valuesLeft = static::MAX_VALUES;
        static::$textLeft = static::MAX_TEXT;
        $clean = [];
        foreach ($data as $name => $value) {
            try {
                // The name may change too.
                foreach (static::cleanLevel([$name => $value], 0) as $cleanName => $cleanValue) {
                    $clean[$cleanName] = $cleanValue;
                }
            } catch (\Throwable $exception) {
                // The message of the error may quote the data.
                $clean[static::cleanName($name)] = 'The data is missing, it could not be read: ' . get_class($exception);
            }
        }
        return $clean;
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
     * Address, query string, JSON or any other text without the values of the secret parameters and fields in it, without
     * passwords in addresses, and without the arguments of functions in traces. This method does not throw.
     */
    public static function cleanText(string $text): string
    {
        static::$valuesLeft = static::MAX_VALUES;
        static::$textLeft = static::MAX_TEXT;
        try {
            return static::cleanTextLevel($text, 0);
        } catch (\Throwable) {
            return static::HIDDEN;
        }
    }

    /**
     * Text without the arguments of functions in the result of Throwable::getTraceAsString().
     */
    public static function cleanTrace(string $text): string
    {
        $clean = preg_replace_callback(
            '~^(#\d+ .*?(?:\(\d+\)|\[internal function\]): [^(\n]+)\((?!\)\r?$)[^\n]*$~m',
            static fn (array $match): string => $match[1] . '(...)',
            $text
        );
        if ($clean !== null) {
            return $clean;
        }
        // What stands before the trace stays.
        $start = strpos("\n" . $text, "\n#");
        return substr($text, 0, (int)$start) . static::UNREADABLE;
    }

    /**
     * Whether the name, such as `form[newPassword]`, is that of a secret.
     */
    public static function isSecretName(string $name): bool
    {
        foreach (explode('[', str_replace(']', '', $name)) as $part) {
            // accessCode, OTPCode
            $snake = (string)preg_replace('~(?<=[a-z\d])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])~', '_', trim($part));
            $snake = str_replace(['-', ' ', '.'], '_', $snake);
            if (
                preg_match(static::SECRET_NAMES, $snake) === 1
                || (preg_match(static::CODE_NAMES, $snake) === 1 && preg_match(static::PUBLIC_CODE_NAMES, $snake) !== 1)
            ) {
                return true;
            }
        }
        return false;
    }

    protected static function cleanTextLevel(string $text, int $depth): string
    {
        if ($text === '') {
            return '';
        }
        if ($depth > static::MAX_TEXT_DEPTH) {
            return static::HIDDEN;
        }
        if ($depth === 0) {
            static::spendText($text);
        }
        if (in_array(ltrim($text)[0] ?? '', ['{', '['], true)) {
            $data = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_DEPTH) {
                return static::HIDDEN;
            }
            if (is_array($data)) {
                $clean = static::cleanLevel($data, 0);
                return $clean === $data
                    ? $text
                    : (string)json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
        $text = static::cleanTrace($text);
        // https://user:password@host, https://token@host
        $text = static::replace(
            '~(?<=://)([^\s/?#:@"\'<>]*:)?[^\s/?#"\'<>]+@~',
            static fn (array $match): string => ($match[1] ?? '') . static::HIDDEN . '@',
            $text
        );
        $text = static::cutSecretList($text);
        // A part of JSON: "password":"..."
        $text = static::replace(
            '~"([^"\\\\]{1,100})"(\s*:\s*)("(?:[^"\\\\]|\\\\.)*+"?|[^\s,{}\[\]"]+)~s',
            static fn (array $match): string => $match[3] !== '""' && static::isSecretName($match[1])
                ? "\"$match[1]\"$match[2]\"" . static::HIDDEN . '"'
                : $match[0],
            $text
        );
        // password=..., in a query, in the fragment of an address or elsewhere
        return static::replace(
            '~(?<![^\s?&#;,"\'(])([^\s?&#;,"\'(=]+)=((?:"[^"]*"|\'[^\']*\'|[^\s&#])++)~',
            static function (array $match) use ($depth): string {
                [$pair, $name, $value] = $match;
                if (static::isSecretName(urldecode($name))) {
                    return $name . '=' . static::HIDDEN;
                }
                // An address inside the address: next=%2Fconfirm%3Ftoken%3D...
                $decoded = urldecode($value);
                $clean = static::cleanTextLevel($decoded, $depth + 1);
                if ($clean === $decoded) {
                    return $pair;
                }
                if (str_contains($value, '%')) {
                    $clean = str_replace(urlencode(static::HIDDEN), static::HIDDEN, urlencode($clean));
                }
                return $name . '=' . $clean;
            },
            $text
        );
    }

    /**
     * Replaces with a callback. When the text cannot be read, nothing of it is shown.
     */
    protected static function replace(string $pattern, \Closure $callback, string $text): string
    {
        return preg_replace_callback($pattern, $callback, $text) ?? static::UNREADABLE;
    }

    /**
     * A part of JSON with a list or an object of secrets, "recovery_codes":["...", without everything from there on: its end is not known.
     */
    protected static function cutSecretList(string $text): string
    {
        $offset = 0;
        while (preg_match('~"([^"\\\\]{1,100})"\s*:\s*(?=[\[{])~', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$found, $position] = $match[0];
            $offset = $position + strlen($found);
            if (static::isSecretName($match[1][0])) {
                return substr($text, 0, $offset) . static::HIDDEN;
            }
        }
        return $text;
    }

    /**
     * Name of a field without secrets: JSON that was sent as a form is a name for PHP.
     */
    protected static function cleanName(int|string $name): int|string
    {
        if (is_int($name)) {
            return $name;
        }
        // First of all: a regular expression needs several times the memory of the text.
        if (strlen($name) > static::MAX_NAME_LENGTH) {
            return static::HIDDEN;
        }
        if (preg_match('~^[\w.\-\[\]\\\\ ]{0,200}$~D', $name) === 1) {
            return $name;
        }
        try {
            return static::cleanTextLevel($name, 1);
        } catch (\Throwable) {
            return static::HIDDEN;
        }
    }

    protected static function spendText(string $text): void
    {
        // A text that is too long does not cost the next ones.
        if (strlen($text) > static::$textLeft) {
            throw new \LengthException('There is too much text.');
        }
        static::$textLeft -= strlen($text);
    }

    protected static function cleanLevel(array $data, int $depth): array
    {
        if ($depth > static::MAX_DEPTH) {
            throw new \LengthException('Data is nested too deep.');
        }
        $clean = [];
        foreach ($data as $name => $value) {
            if (--static::$valuesLeft < 0) {
                throw new \LengthException('There is too much data.');
            }
            static::spendText((string)$name);
            $cleanName = static::cleanName($name);
            // When the name has secrets in it, the value may be the rest of one.
            $isSecret = !static::isEmpty($value) && ($cleanName !== $name || (is_string($name) && static::isSecretName($name)));
            $clean[$cleanName] = $isSecret ? static::HIDDEN : static::cleanValue($value, $depth);
        }
        return $clean;
    }

    protected static function cleanValue(mixed $value, int $depth): mixed
    {
        if (is_object($value)) {
            $value = static::objectData($value);
        }
        return match (true) {
            is_array($value) => static::cleanLevel($value, $depth + 1),
            // The data of an object may be another object.
            is_object($value) => static::cleanLevel([$value], $depth + 1)[0],
            is_string($value) => static::cleanTextLevel($value, 0),
            is_resource($value) => 'resource',
            is_float($value) && !is_finite($value) => is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'),
            default => $value,
        };
    }

    /**
     * What the report shows of an object: its data when it says what that is, otherwise its class.
     */
    protected static function objectData(object $value): mixed
    {
        return match (true) {
            $value instanceof \Throwable => get_class($value) . ": {$value->getMessage()} in {$value->getFile()} line {$value->getLine()}",
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \JsonSerializable => $value->jsonSerialize(),
            $value instanceof Arrayable => $value->toArray(),
            $value instanceof \stdClass => (array)$value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339_EXTENDED),
            $value instanceof HeaderBag => $value->all(),
            $value instanceof Cookie => $value->getName() . '=' . static::HIDDEN,
            // As text the next ones have headers with cookies in them.
            $value instanceof ClientResponse => ['status' => $value->status(), 'body' => $value->body()],
            $value instanceof SymfonyResponse => get_class($value) . ' ' . $value->getStatusCode(),
            $value instanceof SymfonyRequest,
            $value instanceof MessageInterface,
            $value instanceof StreamInterface => get_class($value),
            $value instanceof \Stringable => (string)$value,
            default => get_class($value),
        };
    }

    /**
     * Whether there is nothing to hide; it is good to know that a password was empty.
     */
    protected static function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', [], true, false], true);
    }
}
