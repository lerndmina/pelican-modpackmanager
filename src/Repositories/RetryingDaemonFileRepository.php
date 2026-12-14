<?php

namespace Cosmii02\ModpackManager\Repositories;

use App\Repositories\Daemon\DaemonFileRepository;
use Cosmii02\ModpackManager\Support\BlockedRequestException;
use Cosmii02\ModpackManager\Support\OutboundGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Retries Wings calls that failed before the request was sent (DNS lookup, TCP connect,
 * TLS handshake), so retrying is safe even for renames and deletes. An install makes many
 * daemon calls, each with its own DNS lookup, and one resolver hiccup must not fail the job.
 */
class RetryingDaemonFileRepository extends DaemonFileRepository
{
    private const RETRY_DELAYS_MS = [500, 2000, 5000];

    public function getHttpClient(array $headers = []): PendingRequest
    {
        return parent::getHttpClient($headers)->retry(
            self::RETRY_DELAYS_MS,
            when: fn (Throwable $e) => self::failedBeforeSending($e),
        );
    }

    /**
     * Last line of defence for remote downloads: Wings is only ever asked to pull
     * https URLs on the download allowlist of an enabled provider, into a plain
     * file name. Call sites also check the URL against their own provider.
     */
    public function pull(string $url, ?string $directory, array $params = []): Response
    {
        OutboundGuard::assertUrl($url, OutboundGuard::enabledDownloadHosts());

        $name = $params['filename'] ?? null;
        if ($name !== null && (!is_string($name) || $name === '' || $name === '.' || $name === '..'
            || strpbrk($name, "/\\\0") !== false)) {
            throw new BlockedRequestException('Refusing to download into an unsafe file name.');
        }

        return parent::pull($url, $directory, $params);
    }

    public static function failedBeforeSending(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            && preg_match('/cURL error (6|7|35):|cURL error 28: (Resolving|Connection) timed out/i', $e->getMessage()) === 1;
    }
}
