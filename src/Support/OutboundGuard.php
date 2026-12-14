<?php

namespace Cosmii02\ModpackManager\Support;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Every HTTP request the panel makes on behalf of a server user goes through here, so a server user can never
 * make the panel fetch an address they chose. A request is only sent when:
 *
 *  - its provider is enabled,
 *  - it is https on port 443 with no user info, to a host on that provider's allowlist (exact match, no IP literals),
 *  - every address the host resolves to is public (no private, loopback, link-local, CGNAT, metadata, multicast
 *    or reserved ranges), and curl is pinned to the checked address so a second DNS answer cannot differ,
 *  - every redirect hop passes the same checks (Guzzle's own redirect following is switched off),
 *  - the body stays under a size cap and the transfer under a time cap.
 *
 * URLs handed to Wings to download are checked with assertDownloadUrl() against the same allowlists.
 */
final class OutboundGuard
{
    /** Provider APIs the panel calls. */
    public const API_HOSTS = [
        'modrinth' => ['api.modrinth.com'],
        'curseforge' => ['api.curseforge.com', 'www.curseforge.com'],
        'ftb' => ['api.feed-the-beast.com'],
        'atlauncher' => ['api.atlauncher.com', 'download.nodecdn.net'],
        'spigot' => ['api.spiget.org'],
        'hangar' => ['hangar.papermc.io'],
    ];

    /** Where pack and mod files may be downloaded from (by Wings, or by the panel for FTB files Wings cannot pull). */
    public const DOWNLOAD_HOSTS = [
        // The .mrpack format allows these four hosts for file downloads.
        'modrinth' => ['cdn.modrinth.com', 'github.com', 'raw.githubusercontent.com', 'gitlab.com'],
        'curseforge' => ['edge.forgecdn.net', 'mediafilez.forgecdn.net'],
        'ftb' => ['files.feed-the-beast.com', 'cdn.feed-the-beast.com', 'dist.modpacks.ch', 'edge.forgecdn.net', 'mediafilez.forgecdn.net'],
        'atlauncher' => ['download.nodecdn.net', 'edge.forgecdn.net', 'mediafilez.forgecdn.net', 'cdn.modrinth.com'],
        'spigot' => ['cdn.spiget.org'],
        'hangar' => ['hangarcdn.papermc.io'],
    ];

    /** Pack artwork the panel copies onto the server icon. */
    public const IMAGE_HOSTS = [
        'modrinth' => ['cdn.modrinth.com'],
        'curseforge' => ['media.forgecdn.net'],
        'ftb' => ['cdn.feed-the-beast.com', 'apps.modpacks.ch'],
        'atlauncher' => ['cdn.atlcdn.net', 'download.nodecdn.net'],
        'spigot' => ['api.spiget.org'],
        'hangar' => ['hangarcdn.papermc.io'],
    ];

    /** Loader metadata and official eggs, only used when an admin enables egg switching. */
    public const LOADER_HOSTS = ['maven.neoforged.net', 'raw.githubusercontent.com'];

    public const API_MAX_BYTES = 32 * 1024 * 1024;
    public const DOWNLOAD_MAX_BYTES = 256 * 1024 * 1024;
    public const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_REDIRECTS = 5;
    public const MAX_TIMEOUT = 120;

    /** Ranges filter_var's NO_PRIV/NO_RES flags do not cover on every PHP version. */
    private const BLOCKED_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23',
        '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var (Closure(string): array<int, string>)|null */
    private static ?Closure $resolver = null;

    /** @var array<string, array{0: float, 1: array<int, string>}> */
    private static array $dnsCache = [];

    /** Replace DNS resolution (tests). Pass null to restore the system resolver. */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
        self::$dnsCache = [];
    }

    /** @return array<int, string> */
    public static function apiHosts(string $provider): array
    {
        return self::API_HOSTS[$provider] ?? [];
    }

    /** @return array<int, string> */
    public static function downloadHosts(string $provider): array
    {
        return self::DOWNLOAD_HOSTS[$provider] ?? [];
    }

    /** @return array<int, string> */
    public static function imageHosts(string $provider): array
    {
        return self::IMAGE_HOSTS[$provider] ?? [];
    }

    /** Download hosts of every enabled provider: the last line of defence for any Wings pull. */
    public static function enabledDownloadHosts(): array
    {
        $hosts = [];
        foreach (Providers::ALL as $provider) {
            if (Providers::enabled($provider)) {
                $hosts = array_merge($hosts, self::downloadHosts($provider));
            }
        }

        return array_values(array_unique($hosts));
    }

    /** A plain HTTP client for a provider's API, with the guard attached. */
    public static function api(string $provider, int $timeout = 30, int $maxBytes = self::API_MAX_BYTES): PendingRequest
    {
        return self::guard(Http::timeout(min($timeout, self::MAX_TIMEOUT))->connectTimeout(10), self::apiHosts($provider), $provider, $maxBytes);
    }

    /**
     * Attach the guard to a pending request (works for pooled requests too).
     *
     * @param  array<int, string>  $hosts
     */
    public static function guard(PendingRequest $request, array $hosts, ?string $provider, int $maxBytes = self::API_MAX_BYTES, bool $followRedirects = true): PendingRequest
    {
        return $request
            ->withOptions(['allow_redirects' => false])
            ->withMiddleware(self::middleware($hosts, $provider, $maxBytes, $followRedirects));
    }

    /**
     * Check a URL that Wings will download. Throws when the provider is off or the URL is not on its allowlist.
     */
    public static function assertDownloadUrl(string $url, string $provider): string
    {
        Providers::assertEnabled($provider);
        self::assertUrl($url, self::downloadHosts($provider));

        return $url;
    }

    /** Non-throwing variant of assertDownloadUrl(), for filtering lists. */
    public static function isAllowedDownload(string $url, string $provider): bool
    {
        try {
            self::assertDownloadUrl($url, $provider);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Static URL checks (no DNS): https, port 443, no user info, host on the allowlist, not an IP literal.
     *
     * @param  array<int, string>  $hosts
     */
    public static function assertUrl(string $url, array $hosts): Uri
    {
        try {
            $uri = new Uri($url);
        } catch (Throwable) {
            throw new BlockedRequestException('Blocked request to a malformed URL.');
        }

        $host = strtolower($uri->getHost());
        $shown = $host !== '' ? $host : 'an empty host';

        if (strtolower($uri->getScheme()) !== 'https') {
            throw new BlockedRequestException("Blocked request to {$shown}: only https is allowed.");
        }
        if ($uri->getUserInfo() !== '') {
            throw new BlockedRequestException("Blocked request to {$shown}: URLs with credentials are not allowed.");
        }
        if ($uri->getPort() !== null && $uri->getPort() !== 443) {
            throw new BlockedRequestException("Blocked request to {$shown}: only port 443 is allowed.");
        }
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            throw new BlockedRequestException("Blocked request to {$shown}: IP addresses are not allowed.");
        }
        if (!in_array($host, array_map('strtolower', $hosts), true)) {
            throw new BlockedRequestException("Blocked request to {$host}: host is not on the allowlist.");
        }

        return $uri;
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        return !IpUtils::checkIp($ip, self::BLOCKED_RANGES);
    }

    /**
     * Resolve a host and insist that every address is public.
     *
     * @return array<int, string>
     */
    public static function resolvePublic(string $host): array
    {
        $cached = self::$dnsCache[$host] ?? null;
        if ($cached !== null && $cached[0] > microtime(true)) {
            $ips = $cached[1];
        } else {
            $ips = self::$resolver !== null ? (self::$resolver)($host) : self::systemResolve($host);
            $ips = array_values(array_unique(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
            self::$dnsCache[$host] = [microtime(true) + 60, $ips];
        }

        if ($ips === []) {
            throw new BlockedRequestException("Blocked request to {$host}: it does not resolve.");
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new BlockedRequestException("Blocked request to {$host}: it resolves to a non-public address.");
            }
        }

        return $ips;
    }

    /** @return array<int, string> */
    private static function systemResolve(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            $ips = gethostbynamel($host) ?: [];
        }

        return $ips;
    }

    /**
     * Guzzle middleware that validates the request (and each redirect hop), pins DNS and caps the transfer.
     *
     * @param  array<int, string>  $hosts
     */
    public static function middleware(array $hosts, ?string $provider, int $maxBytes, bool $followRedirects = true): Closure
    {
        return function (callable $handler) use ($hosts, $provider, $maxBytes, $followRedirects): Closure {
            $send = function (RequestInterface $request, array $options, int $hops) use (&$send, $handler, $hosts, $provider, $maxBytes, $followRedirects) {
                $original = $options;

                try {
                    if ($provider !== null) {
                        Providers::assertEnabled($provider);
                    }
                    [$request, $options, $failure] = self::prepare($request, $options, $hosts, $maxBytes);
                } catch (Throwable $e) {
                    $blocked = $e instanceof BlockedRequestException ? $e : new BlockedRequestException($e->getMessage(), $e);

                    return Create::rejectionFor(new ConnectException($blocked->getMessage(), $request, $blocked));
                }

                return $handler($request, $options)->then(
                    function (ResponseInterface $response) use ($request, $original, $hops, $send, $maxBytes, $followRedirects) {
                        $status = $response->getStatusCode();
                        if ($followRedirects && in_array($status, [301, 302, 303, 307, 308], true) && $response->hasHeader('Location')) {
                            if ($hops >= self::MAX_REDIRECTS) {
                                throw new ConnectException('Blocked request: too many redirects.', $request);
                            }

                            $next = UriResolver::resolve($request->getUri(), new Uri($response->getHeaderLine('Location')));
                            $nextRequest = $request->withUri($next);
                            if (strtolower($next->getHost()) !== strtolower($request->getUri()->getHost())) {
                                // Never forward API keys or tokens to another host.
                                $nextRequest = $nextRequest->withoutHeader('Authorization')->withoutHeader('x-api-key')->withoutHeader('Cookie');
                            }
                            return $send($nextRequest, $original, $hops + 1);
                        }

                        $length = $response->getBody()->getSize();
                        if ($length !== null && $length > $maxBytes) {
                            throw new ConnectException("Blocked response from {$request->getUri()->getHost()}: larger than the size limit.", $request);
                        }

                        return $response;
                    },
                    function ($reason) use ($failure, $request) {
                        if ($failure->error instanceof BlockedRequestException) {
                            throw new ConnectException($failure->error->getMessage(), $request, $failure->error);
                        }
                        if ($failure->error !== null) {
                            // e.g. the install was cancelled from a progress callback
                            throw $failure->error;
                        }

                        return Create::rejectionFor($reason);
                    },
                );
            };

            return fn (RequestInterface $request, array $options) => $send($request, $options, 0);
        };
    }

    /**
     * @param  array<int, string>  $hosts
     * @return array{0: RequestInterface, 1: array<string, mixed>, 2: object{error: ?Throwable}}
     */
    private static function prepare(RequestInterface $request, array $options, array $hosts, int $maxBytes): array
    {
        $uri = self::assertUrl((string) $request->getUri(), $hosts);
        $host = strtolower($uri->getHost());
        $ips = self::resolvePublic($host);

        // Pin curl to the address we checked, preferring IPv4.
        $pin = null;
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $pin = $ip;
                break;
            }
        }
        $pin ??= '[' . $ips[0] . ']';

        $failure = new class { public ?Throwable $error = null; };
        $progress = $options['progress'] ?? null;

        // Size cap: Guzzle aborts the transfer when the progress callback returns true. Any progress callback the
        // caller set (e.g. a cancel check) still runs; if it throws, the transfer is aborted and its exception kept.
        $options['progress'] = function (int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded) use ($maxBytes, $progress, $failure, $host): bool {
            if ($downloaded > $maxBytes || $downloadTotal > $maxBytes) {
                $failure->error = new BlockedRequestException("Blocked response from {$host}: larger than the size limit.");

                return true;
            }

            if (is_callable($progress)) {
                try {
                    return (bool) $progress($downloadTotal, $downloaded, $uploadTotal, $uploaded);
                } catch (Throwable $e) {
                    $failure->error = $e;

                    return true;
                }
            }

            return false;
        };

        $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
        $curl[CURLOPT_RESOLVE] = ["{$host}:443:{$pin}"];

        $options['curl'] = $curl;
        $options['protocols'] = ['https'];
        $options['allow_redirects'] = false;
        $options['timeout'] = min((float) ($options['timeout'] ?? self::MAX_TIMEOUT) ?: self::MAX_TIMEOUT, self::MAX_TIMEOUT);
        $options['connect_timeout'] = min((float) ($options['connect_timeout'] ?? 10) ?: 10, 10);

        return [$request, $options, $failure];
    }
}
