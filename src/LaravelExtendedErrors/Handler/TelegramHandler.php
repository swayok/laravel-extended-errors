<?php

namespace LaravelExtendedErrors\Handler;

use LaravelExtendedErrors\Jobs\SendTelegramLogMessage;
use LaravelExtendedErrors\Utils\TelegramBotApiException;
use LaravelExtendedErrors\Utils\TelegramBotApi;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;

class TelegramHandler extends AbstractProcessingHandler {

    /**
     * @var int|null
     */
    protected $chatId;

    /**
     * @var TelegramBotApi|null
     */
    protected $botApi;

    protected $levels = [
        Logger::DEBUG => 'Debug',
        Logger::INFO => 'Info',
        Logger::NOTICE => 'Notice',
        Logger::WARNING => 'Warning',
        Logger::ERROR => 'Error',
        Logger::CRITICAL => 'Critical',
        Logger::ALERT => 'Alert',
        Logger::EMERGENCY => 'Emergency',
    ];

    public const PARSE_MODE_HTML = 'HTML';
    public const PARSE_MODE_MARKDOWN = 'Markdown';

    /** Send within current process and wait for the result (default). */
    public const ASYNC_OFF = false;
    /** Dispatch a queued job. Requires a queue worker to be running. */
    public const ASYNC_QUEUE = 'queue';

    /** Limits (in characters) are lower than limits of Telegram API: 1024 for caption and 4096 for text. */
    protected const MAX_CAPTION_LENGTH = 400;
    protected const MAX_TEXT_LENGTH = 3500;

    /** Used only when record cannot be queued: it blocks current request, so it must be short. */
    protected const DIRECT_SENDING_TIMEOUT = 5;

    /**
     * @var string|false
     */
    protected $async;

    /**
     * @var string|null
     */
    protected $asyncQueue;

    /**
     * @var int
     */
    protected $timeout;

    static protected $isSendingDisabled = false;

    /**
     * @param int $level
     * @param string|null $token
     * @param int|null $chatId
     * @param bool $bubble
     * @param array|null $proxy
     * @param string|null $messagePrefix - adds "[$messagePrefix] " to the beginning of messages
     * @param string|false $async - one of ASYNC_* constants
     * @param string|null $asyncQueue - name of the queue used when $async is ASYNC_QUEUE (null - default queue)
     * @param int $timeout - timeout for a single request to Telegram API (seconds)
     */
    public function __construct(
        int $level,
        ?string $token = null,
        ?int $chatId = null,
        bool $bubble = false,
        ?array $proxy = null,
        ?string $messagePrefix = null,
        string|bool|null $async = self::ASYNC_OFF,
        ?string $asyncQueue = null,
        int $timeout = 60
    ) {
        $async = $async ?: static::ASYNC_OFF;
        if (!in_array($async, [static::ASYNC_OFF, static::ASYNC_QUEUE], true)) {
            throw new \InvalidArgumentException(
                'Invalid "async" option for telegram log channel: ' . var_export($async, true)
                . '. Expected false or "' . static::ASYNC_QUEUE . '".'
            );
        }
        $this->async = $async;
        $this->asyncQueue = $asyncQueue;
        $this->timeout = $timeout;
        if ($token && $chatId) {
            $this->chatId = $chatId;
            $this->initBotApi($token, $proxy, $messagePrefix);
        }

        parent::__construct($level, $bubble);
    }

    /**
     * Log records created within $callback will not be sent to Telegram.
     * Required to log problems with Telegram without creating an infinite loop.
     */
    static public function withoutSending(\Closure $callback): void {
        $prevValue = static::$isSendingDisabled;
        static::$isSendingDisabled = true;
        try {
            $callback();
        } finally {
            static::$isSendingDisabled = $prevValue;
        }
    }

    /**
     * @param string $token
     * @param array|null $proxy - see TelegramBotApi for supported options
     * @param string|null $prefix
     */
    protected function initBotApi(string $token, ?array $proxy = null, ?string $prefix = null) {
        $this->botApi = new TelegramBotApi($token, $proxy, $prefix);
    }

    /**
     * @param array $record
     */
    protected function write(array $record): void {
        if (!$this->botApi || static::$isSendingDisabled) {
            return;
        }
        try {
            $levelName = $this->levels[$record['level']];
            $messagePrefix = "*{$levelName}* @ " . gethostname() . ': ';
            // Invalid UTF-8 is not accepted by Telegram API.
            $message = mb_scrub((string)$record['message'], 'UTF-8');
            $textWithoutFile = mb_substr($messagePrefix . $message, 0, static::MAX_TEXT_LENGTH, 'UTF-8')
                . "\n\n" . date('Y-m-d H:i:s') . '. Report file was not sent. Review file log.';
            try {
                $job = new SendTelegramLogMessage(
                    clone $this->botApi,
                    $this->chatId,
                    $this->getFormatter()->format($record),
                    strtolower($levelName) . '_message_' . date('Y-m-d_H-i-s') . '.html',
                    mb_substr($messagePrefix . $message, 0, static::MAX_CAPTION_LENGTH, 'UTF-8'),
                    $textWithoutFile,
                    $this->timeout
                );
                if ($this->async === static::ASYNC_QUEUE) {
                    app(Dispatcher::class)->dispatch($job->onQueue($this->asyncQueue));
                } else {
                    $job->handle();
                }
            } catch (\Throwable $exception) {
                // For example: Redis is not available.
                $this->logException($exception);
                $this->sendTextDirectly($textWithoutFile);
            }
        } catch (\Throwable $exception) {
            $this->logException($exception);
        }
    }

    /**
     * @throws TelegramBotApiException
     */
    protected function sendTextDirectly(string $text): void {
        $botApi = clone $this->botApi;
        $botApi
            ->setTimeout(static::DIRECT_SENDING_TIMEOUT, static::DIRECT_SENDING_TIMEOUT)
            ->sendMessage($this->chatId, $text);
    }

    protected function logException(\Throwable $exception): void {
        static::withoutSending(static function () use ($exception) {
            Log::critical($exception);
        });
    }
}
