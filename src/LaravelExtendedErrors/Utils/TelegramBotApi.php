<?php

namespace LaravelExtendedErrors\Utils;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Minimal Telegram Bot API client based on Laravel Http client.
 *
 * Proxy config (all keys are optional):
 * - type: 'http' (default), 'https', 'socks4', 'socks4a', 'socks5', 'socks5h' or 'nginx'
 *   Use 'socks5h' or 'socks4a' if proxy should resolve host names (DNS) by itself.
 * - host: proxy host (may include port and/or scheme).
 *   For type 'nginx' it must be a full base URL of nginx that proxies requests to https://api.telegram.org
 *   (for example: 'https://telegram-proxy.example.com'). Requests will be sent to {host}/bot{token}/{method}.
 * - port: proxy port (ignored if host already contains port, not used for 'nginx')
 * - user, password: proxy credentials. For 'nginx' they are sent as HTTP Basic auth.
 *
 * Prefix: if not empty, "[$prefix] " is added to the beginning of the text of each message
 * and to the caption of each document (when caption is not empty).
 */
class TelegramBotApi {
    
    public const DEFAULT_API_URL = 'https://api.telegram.org';
    
    protected const SOCKS_TYPES = [
        'socks4',
        'socks4a',
        'socks5',
        'socks5h',
    ];
    protected const HTTP_PROXY_TYPES = [
        'http',
        'https',
    ];
    
    /** @var string */
    protected $token;
    
    /** @var string */
    protected $baseUrl = self::DEFAULT_API_URL;
    
    /** @var string|null */
    protected $proxyUrl = null;
    
    /** @var array|null [user, password] for nginx proxy */
    protected $basicAuth = null;
    
    /** @var string */
    protected $prefix = '';
    
    /** @var int */
    protected $timeout = 30;
    
    /** @var int */
    protected $connectTimeout = 10;
    
    public function __construct(string $token, ?array $proxy = null, ?string $prefix = null) {
        $this->token = $token;
        $this->prefix = trim((string)$prefix);
        if (!empty($proxy)) {
            $this->setupProxy($proxy);
        }
    }
    
    public function setTimeout(int $timeout, ?int $connectTimeout = null): self {
        $this->timeout = $timeout;
        if ($connectTimeout !== null) {
            $this->connectTimeout = $connectTimeout;
        }
        return $this;
    }
    
    /**
     * Proxy that will be used by Guzzle (null when no proxy or 'nginx' type used)
     */
    public function getProxyUrl(): ?string {
        return $this->proxyUrl;
    }
    
    /**
     * Add "[$prefix] " to the beginning of the text (if prefix is set)
     */
    public function addPrefix(string $text, ?string $parseMode = null): string {
        if ($this->prefix === '') {
            return $text;
        }
        $prefix = strtoupper((string)$parseMode) === 'HTML'
            ? htmlspecialchars($this->prefix, ENT_NOQUOTES)
            : $this->prefix;
        return "[{$prefix}] {$text}";
    }
    
    public function getApiBaseUrl(): string {
        return $this->baseUrl;
    }
    
    protected function setupProxy(array $proxy): void {
        $host = trim((string)Arr::get($proxy, 'host', ''));
        if ($host === '') {
            return;
        }
        $type = strtolower((string)Arr::get($proxy, 'type') ?: 'http');
        $user = (string)Arr::get($proxy, 'user', '');
        $password = (string)Arr::get($proxy, 'password', '');
        
        if ($type === 'nginx') {
            if (stripos($host, 'http') === 0) {
                $this->baseUrl = rtrim($host, '/');
                if ($user !== '' && $password !== '') {
                    $this->basicAuth = [
                        $user,
                        $password,
                    ];
                }
            }
            return;
        }
        
        if (!in_array($type, array_merge(static::SOCKS_TYPES, static::HTTP_PROXY_TYPES), true)) {
            throw new \InvalidArgumentException('Unsupported Telegram proxy type: ' . $type);
        }
        
        // remove scheme from host if provided: scheme is defined by proxy type
        $host = preg_replace('%^[a-z0-9+.-]+://%i', '', $host);
        $host = rtrim($host, '/');
        $port = Arr::get($proxy, 'port');
        if (!empty($port) && !preg_match('%:\d+$%', $host)) {
            $host .= ':' . $port;
        }
        
        $credentials = '';
        if ($user !== '') {
            $credentials = rawurlencode($user) . ($password !== '' ? ':' . rawurlencode($password) : '') . '@';
        }
        $this->proxyUrl = $type . '://' . $credentials . $host;
    }
    
    protected function makeRequest(): PendingRequest {
        $options = [
            'connect_timeout' => $this->connectTimeout,
        ];
        if ($this->proxyUrl) {
            $options['proxy'] = $this->proxyUrl;
        }
        $request = Http::withOptions($options)
            ->timeout($this->timeout);
        if ($this->basicAuth) {
            $request = $request->withBasicAuth($this->basicAuth[0], $this->basicAuth[1]);
        }
        return $request;
    }
    
    public function getMethodUrl(string $method): string {
        return $this->baseUrl . '/bot' . $this->token . '/' . $method;
    }
    
    /**
     * Call any Telegram Bot API method.
     * @param string $method - for example: 'sendMessage'
     * @param array $params - null values are ignored
     * @param array $files - [field name => ['contents' => string|resource, 'filename' => string]]
     * @return mixed - "result" field of Telegram response
     * @throws TelegramBotApiException
     */
    public function call(string $method, array $params = [], array $files = []) {
        $params = array_filter($params, static function ($value) {
            return $value !== null;
        });
        $request = $this->makeRequest()->async();
        if (empty($files)) {
            $promise = $request->asJson()
                ->post($this->getMethodUrl($method), $params);
        } else {
            // multipart/form-data accepts only scalar values (booleans must be strings)
            $params = array_map(static function ($value) {
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }
                return is_array($value) ? json_encode($value) : $value;
            }, $params);
            foreach ($files as $field => $file) {
                $request = $request->attach($field, $file['contents'], $file['filename'] ?? null);
            }
            $promise = $request->post($this->getMethodUrl($method), $params);
        }

        // Request is sent asynchronously and we wait for the result here.
        // Laravel resolves the promise with an exception object (instead of throwing it) on network errors.
        try {
            $response = $promise->wait();
        } catch (\Throwable $exception) {
            throw new TelegramBotApiException($this->hideToken($exception->getMessage()), 0, [], $exception);
        }
        if (!($response instanceof Response)) {
            $exception = $response instanceof \Throwable ? $response : null;
            throw new TelegramBotApiException(
                $this->hideToken($exception ? $exception->getMessage() : 'Unknown error'),
                0,
                [],
                $exception
            );
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new TelegramBotApiException(
                'Invalid response from Telegram API (HTTP status ' . $response->status() . ')',
                $response->status()
            );
        }
        if (empty($data['ok'])) {
            throw new TelegramBotApiException(
                (string)Arr::get($data, 'description', 'Unknown Telegram API error'),
                (int)Arr::get($data, 'error_code', $response->status()),
                (array)Arr::get($data, 'parameters', [])
            );
        }
        return $data['result'] ?? null;
    }
    
    /**
     * Bot token is a part of URL so it must not leak to logs
     */
    protected function hideToken(string $message): string {
        return $this->token === '' ? $message : str_replace($this->token, '***', $message);
    }
    
    /**
     * @param int|string $chatId
     * @return array - sent message
     * @throws TelegramBotApiException
     */
    public function sendMessage($chatId, string $text, ?string $parseMode = null, bool $disableNotification = false): array {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $this->addPrefix($text, $parseMode),
            'parse_mode' => $parseMode,
            'disable_notification' => $disableNotification,
        ]);
    }
    
    /**
     * @param int|string $chatId
     * @param string $contents - file contents
     * @return array - sent message
     * @throws TelegramBotApiException
     */
    public function sendDocument(
        $chatId,
        string $contents,
        string $filename,
        string $caption = '',
        ?string $parseMode = null,
        bool $disableNotification = false
    ): array {
        return $this->call(
            'sendDocument',
            [
                'chat_id' => $chatId,
                'caption' => $caption === '' ? $caption : $this->addPrefix($caption, $parseMode),
                'parse_mode' => $parseMode,
                'disable_notification' => $disableNotification,
            ],
            [
                'document' => [
                    'contents' => $contents,
                    'filename' => $filename,
                ],
            ]
        );
    }
}
