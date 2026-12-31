<?php

declare(strict_types=1);

namespace LaravelExtendedErrors;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Request;
use LaravelExtendedErrors\Utils\SecretsCleaner;

class Utils
{
    /**
     * Data of the current request without secrets, see SecretsCleaner.
     */
    public static function getMoreInformationAboutRequest(): array
    {
        $ret = [
            '$_GET' => SecretsCleaner::cleanArray($_GET),
            '$_POST' => SecretsCleaner::cleanArray($_POST),
            '$_FILES' => SecretsCleaner::cleanArray($_FILES),
            '$_COOKIE' => SecretsCleaner::cleanCookies(static::getCookies()),
            '$_SERVER' => array_intersect_key(
                $_SERVER, array_flip([
                    'HTTP_ACCEPT_LANGUAGE',
                    'HTTP_ACCEPT_ENCODING',
                    'HTTP_REFERER',
                    'HTTP_USER_AGENT',
                    'HTTP_ACCEPT',
                    'HTTP_CONNECTION',
                    'HTTP_HOST',
                    'REMOTE_PORT',
                    'REMOTE_ADDR',
                    'REQUEST_URI',
                    'REQUEST_METHOD',
                    'QUERY_STRING',
                    'DOCUMENT_URI',
                    'REQUEST_TIME_FLOAT',
                    'REQUEST_TIME',
                    'argv',
                    'argc',
                ])
            ),
        ];
        if (empty($_POST) && isset($_SERVER['REQUEST_METHOD']) && in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE'])) {
            // json-encoded or PUT/DELETE
            $ret['$_POST'] = SecretsCleaner::cleanArray(Request::input());
        }
        if (preg_match('~^\s*[\[{]~', (string)array_key_first($_POST)) === 1) {
            // PHP has cut the JSON into names and values, so parts of secrets can be anywhere.
            $ret['$_POST'] = ['The data is not shown: it is JSON, sent as a form'];
        }
        if (!empty($_SERVER['REQUEST_METHOD'])) {
            // In a web request PHP puts the query string here.
            unset($ret['$_SERVER']['argv'], $ret['$_SERVER']['argc']);
        }
        foreach (['REQUEST_URI', 'DOCUMENT_URI', 'QUERY_STRING', 'HTTP_REFERER'] as $name) {
            if (!empty($ret['$_SERVER'][$name])) {
                $ret['$_SERVER'][$name] = static::cleanRequestUrl((string)$ret['$_SERVER'][$name]);
            }
        }
        return $ret;
    }

    /**
     * Address without secrets, also without those that the route of the current request has in its path: /reset-password/{token}.
     */
    public static function cleanRequestUrl(string $url): string
    {
        $route = Request::route();
        $parameters = $route instanceof Route && $route->hasParameters() ? $route->originalParameters() : [];
        $secrets = array_filter(
            $parameters,
            static fn (mixed $value, int|string $name): bool => is_string($value) && $value !== '' && SecretsCleaner::isSecretName((string)$name),
            ARRAY_FILTER_USE_BOTH
        );
        if ($secrets) {
            $length = strcspn($url, '?#');
            $segments = array_map(
                static fn (string $segment): string => in_array(rawurldecode($segment), $secrets, true) ? SecretsCleaner::HIDDEN : $segment,
                explode('/', substr($url, 0, $length))
            );
            $url = implode('/', $segments) . substr($url, $length);
        }
        return SecretsCleaner::cleanText($url);
    }

    public static function getUserInfo(Authenticatable $user): array
    {
        return [
            'class' => get_class($user),
            $user->getAuthIdentifierName() => $user->getAuthIdentifier(),
        ];
    }

    /**
     * Hides all secrets, not only passwords.
     */
    public static function cleanPasswordsInArray(array $data): array
    {
        return SecretsCleaner::cleanArray($data);
    }

    /**
     * Hides all secrets, not only passwords.
     */
    public static function cleanPasswordsInUrlQuery(string $queryString): string
    {
        return SecretsCleaner::cleanText($queryString);
    }

    /**
     * Decrypted cookies: hide their values before you show them.
     */
    public static function getCookies(): array
    {
        try {
            if (app()->runningInConsole()) {
                return [];
            }
            return app()->resolved('cookie') ? Cookie::get() : $_COOKIE;
        } catch (\Throwable) {
            return [];
        }
    }
}
