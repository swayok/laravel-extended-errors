<?php

namespace LaravelExtendedErrors\Utils;

class TelegramBotApiException extends \RuntimeException {

    /** @var array */
    protected $responseParameters = [];

    public function __construct(string $message, int $code = 0, array $responseParameters = [], ?\Throwable $previous = null) {
        parent::__construct($message, $code, $previous);
        $this->responseParameters = $responseParameters;
    }

    /**
     * Value of "parameters" field from Telegram error response (for example: retry_after, migrate_to_chat_id)
     */
    public function getResponseParameters(): array {
        return $this->responseParameters;
    }
}
