<?php

namespace LaravelExtendedErrors\Jobs;

use LaravelExtendedErrors\Handler\TelegramHandler;
use LaravelExtendedErrors\Utils\TelegramBotApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Sends log record to Telegram: zipped report file with a caption or only text if file sending failed.
 *
 * Big files may time out on slow connections or proxies. Zipped report is about 10 times smaller.
 *
 * There must be no exceptions thrown from this job: queue worker logs exceptions,
 * so it would create one more job of this type for each failed one.
 *
 * Encrypted because report contains cookies and personal data, and API object contains bot token.
 */
class SendTelegramLogMessage implements ShouldQueue, ShouldBeEncrypted {

    use InteractsWithQueue,
        Queueable;

    /** There must be no retries: record is already in file log and duplicates are not welcome. */
    public int $tries = 1;

    /** Must be big enough to try sending both file and text. */
    public int $timeout;

    private string $compressedReport;

    /**
     * @param int|string $chatId
     * @param int $requestTimeout - timeout for a single request to Telegram API (seconds)
     */
    public function __construct(
        private TelegramBotApi $botApi,
        private $chatId,
        string $report,
        private string $fileName,
        private string $caption,
        private string $textWithoutFile,
        int $requestTimeout
    ) {
        $this->botApi->setTimeout($requestTimeout);
        $this->timeout = $requestTimeout * 2 + 30;
        $this->compressedReport = gzcompress($report);
    }

    public function handle(): void {
        try {
            $this->botApi->sendDocument($this->chatId, $this->makeZip(), $this->fileName . '.zip', $this->caption);
        } catch (\Throwable $exception) {
            $this->logFailure('Failed to send log record with file to Telegram', $exception);
            $this->sendTextWithoutFile();
        }
    }

    /**
     * @return string - contents of zip archive with report file
     */
    private function makeZip(): string {
        $path = tempnam(sys_get_temp_dir(), 'telegram_log_');
        if ($path === false) {
            throw new \RuntimeException('Failed to create temporary file for zip archive');
        }
        try {
            $zip = new \ZipArchive();
            if (
                $zip->open($path, \ZipArchive::OVERWRITE) !== true
                || !$zip->addFromString($this->fileName, gzuncompress($this->compressedReport))
                || !$zip->close()
            ) {
                throw new \RuntimeException('Failed to create zip archive');
            }
            return file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function sendTextWithoutFile(): void {
        try {
            $this->botApi->sendMessage($this->chatId, $this->textWithoutFile);
        } catch (\Throwable $exception) {
            $this->logFailure('Failed to send log record without file to Telegram', $exception);
        }
    }

    private function logFailure(string $message, \Throwable $exception): void {
        TelegramHandler::withoutSending(function () use ($message, $exception) {
            Log::debug($message . ': ' . $exception->getMessage(), [
                'file_name' => $this->fileName,
                'caption' => $this->caption,
            ]);
        });
    }
}
