<?php

use Cosmii02\ModpackManager\Support\BlockedRequestException;
use Cosmii02\ModpackManager\Support\OutboundGuard;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/ModpackManagerTestCase.php';

uses(ModpackManagerTestCase::class);

beforeEach(function () {
    config()->set('modpack-manager.providers', ['modrinth' => true, 'curseforge' => true, 'ftb' => true, 'atlauncher' => true, 'spigot' => true, 'hangar' => true]);
    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');
});

it('rejects URLs that are not https, not on the allowlist, use IPs, ports or credentials', function (string $url) {
    expect(fn () => OutboundGuard::assertUrl($url, ['cdn.modrinth.com']))->toThrow(BlockedRequestException::class);
})->with([
    'http' => 'http://cdn.modrinth.com/data/x.jar',
    'other host' => 'https://evil.example/x.jar',
    'suffix trick' => 'https://cdn.modrinth.com.evil.example/x.jar',
    'ipv4 literal' => 'https://127.0.0.1/x',
    'ipv6 literal' => 'https://[::1]/x',
    'decimal ip' => 'https://2130706433/x',
    'port' => 'https://cdn.modrinth.com:8443/x',
    'credentials' => 'https://user:pass@cdn.modrinth.com/x',
    'ftp' => 'ftp://cdn.modrinth.com/x',
    'file' => 'file:///etc/passwd',
    'gopher' => 'gopher://cdn.modrinth.com/x',
    'empty' => '',
]);

it('accepts allowlisted https URLs', function () {
    expect((string) OutboundGuard::assertUrl('https://CDN.modrinth.com:443/data/a/b.jar', ['cdn.modrinth.com']))->toContain('cdn.modrinth.com');
});

it('classifies private, loopback, link-local, CGNAT and metadata addresses as non-public', function (string $ip, bool $public) {
    expect(OutboundGuard::isPublicIp($ip))->toBe($public);
})->with([
    ['127.0.0.1', false], ['10.1.2.3', false], ['172.20.0.1', false], ['192.168.1.1', false],
    ['169.254.169.254', false], ['100.64.0.1', false], ['100.127.255.254', false], ['0.0.0.0', false],
    ['198.18.0.1', false], ['224.0.0.1', false], ['255.255.255.255', false],
    ['::1', false], ['fd00::1', false], ['fe80::1', false], ['::ffff:127.0.0.1', false], ['64:ff9b::a00:1', false],
    ['8.8.8.8', true], ['104.16.1.1', true], ['2606:4700::1', true],
]);

it('blocks an allowlisted host that resolves to a private address', function (string $ip) {
    OutboundGuard::resolveUsing(fn () => ['93.184.215.14', $ip]);
    $hits = 0;
    Http::fake(function () use (&$hits) {
        $hits++;

        return Http::response();
    });

    expect(fn () => OutboundGuard::api('modrinth')->get('https://api.modrinth.com/v2/search'))
        ->toThrow(ConnectionException::class, 'non-public address')
        ->and($hits)->toBe(0);
})->with(['127.0.0.1', '10.0.0.5', '169.254.169.254', '100.100.100.100', '::1']);

it('pins curl to the checked address, forces https and turns off redirects', function () {
    OutboundGuard::resolveUsing(fn () => ['2606:4700::6810:1', '104.16.1.1']);
    $seen = null;
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen = $options;

        return Http::response(['ok' => true]);
    });

    OutboundGuard::api('modrinth')->get('https://api.modrinth.com/v2/search')->throw();

    expect($seen['curl'][CURLOPT_RESOLVE])->toBe(['api.modrinth.com:443:104.16.1.1'])
        ->and($seen['protocols'])->toBe(['https'])
        ->and($seen['allow_redirects'])->toBeFalse()
        ->and($seen['timeout'])->toBeLessThanOrEqual(OutboundGuard::MAX_TIMEOUT)
        ->and($seen['progress'])->toBeCallable();
});

it('aborts the transfer from the progress callback once it passes the size cap', function () {
    $seen = null;
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen = $options;

        return Http::response('x');
    });

    OutboundGuard::guard(Http::timeout(10), ['cdn.modrinth.com'], 'modrinth', 1000)->get('https://cdn.modrinth.com/a');

    expect(($seen['progress'])(0, 999, 0, 0))->toBeFalse()
        ->and(($seen['progress'])(0, 1001, 0, 0))->toBeTrue()
        ->and(($seen['progress'])(5000, 0, 0, 0))->toBeTrue();
});

it('rejects a response body larger than the cap', function () {
    Http::fake(['*' => Http::response(str_repeat('a', 2048))]);

    expect(fn () => OutboundGuard::guard(Http::timeout(10), ['cdn.modrinth.com'], 'modrinth', 1024)->get('https://cdn.modrinth.com/a'))
        ->toThrow(ConnectionException::class, 'size limit');
});

it('follows redirects only to allowlisted hosts and re-checks every hop', function () {
    Http::fake([
        'https://api.spiget.org/*' => Http::response('', 302, ['Location' => 'https://cdn.spiget.org/file/1.jar']),
        'https://cdn.spiget.org/*' => Http::response('jar-bytes'),
    ]);

    $body = OutboundGuard::guard(Http::timeout(10), ['api.spiget.org', 'cdn.spiget.org'], 'spigot')->get('https://api.spiget.org/v2/resources/1/download')->body();
    expect($body)->toBe('jar-bytes');

    Http::fake([
        'https://hangar.papermc.io/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
    ]);
    expect(fn () => OutboundGuard::guard(Http::timeout(10), ['hangar.papermc.io'], 'hangar')->get('https://hangar.papermc.io/api/v1/x'))
        ->toThrow(ConnectionException::class, 'only https');
});

it('blocks redirects to hosts off the allowlist and drops API keys on host change', function () {
    Http::fake([
        'https://api.curseforge.com/*' => Http::response('', 301, ['Location' => 'https://edge.forgecdn.net/files/1/2/a.zip']),
        'https://edge.forgecdn.net/*' => Http::response('zip'),
    ]);

    OutboundGuard::guard(Http::withHeaders(['x-api-key' => 'secret'])->timeout(10), ['api.curseforge.com', 'edge.forgecdn.net'], 'curseforge')
        ->get('https://api.curseforge.com/v1/x');

    Http::assertSent(fn (Request $r) => $r->url() === 'https://edge.forgecdn.net/files/1/2/a.zip' && !$r->hasHeader('x-api-key'));

    expect(fn () => OutboundGuard::guard(Http::timeout(10), ['api.curseforge.com'], 'curseforge')->get('https://api.curseforge.com/v1/x'))
        ->toThrow(ConnectionException::class, 'not on the allowlist');
});

it('stops after too many redirects', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://cdn.modrinth.com/loop'])]);

    expect(fn () => OutboundGuard::guard(Http::timeout(10), ['cdn.modrinth.com'], 'modrinth')->get('https://cdn.modrinth.com/start'))
        ->toThrow(ConnectionException::class, 'too many redirects');
});

it('refuses requests for a disabled provider', function () {
    config()->set('modpack-manager.providers.ftb', false);
    $hits = 0;
    Http::fake(function () use (&$hits) {
        $hits++;

        return Http::response();
    });

    expect(fn () => OutboundGuard::api('ftb')->get('https://api.feed-the-beast.com/v1/modpacks/public/modpack/1'))
        ->toThrow(ConnectionException::class, 'disabled')
        ->and($hits)->toBe(0);
});

it('guards pooled requests individually', function () {
    Http::fake(['https://files.feed-the-beast.com/*' => Http::response('ok')]);

    $responses = Http::pool(fn (Pool $pool) => [
        OutboundGuard::guard($pool->as('good'), ['files.feed-the-beast.com'], 'ftb')->get('https://files.feed-the-beast.com/a.txt'),
        OutboundGuard::guard($pool->as('bad'), ['files.feed-the-beast.com'], 'ftb')->get('https://10.0.0.1/a.txt'),
    ]);

    expect($responses['good']->body())->toBe('ok')
        ->and($responses['bad'])->toBeInstanceOf(ConnectionException::class);
    Http::assertSentCount(1);
});

it('checks URLs handed to Wings against the provider download allowlist', function () {
    expect(OutboundGuard::assertDownloadUrl('https://cdn.modrinth.com/data/x.jar', 'modrinth'))->toBeString();
    expect(fn () => OutboundGuard::assertDownloadUrl('https://evil.example/x.jar', 'modrinth'))->toThrow(BlockedRequestException::class);
    expect(fn () => OutboundGuard::assertDownloadUrl('https://cdn.modrinth.com/data/x.jar', 'curseforge'))->toThrow(BlockedRequestException::class);

    config()->set('modpack-manager.providers.modrinth', false);
    expect(fn () => OutboundGuard::assertDownloadUrl('https://cdn.modrinth.com/data/x.jar', 'modrinth'))->toThrow(RuntimeException::class, 'disabled');
});
