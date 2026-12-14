<?php

use App\Enums\SubuserPermission;
use Cosmii02\ModpackManager\Filament\Server\Pages\ModBrowserPage;
use Cosmii02\ModpackManager\Filament\Server\Pages\ModpackBrowserPage;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Services\ATLauncherService;
use Cosmii02\ModpackManager\Services\CurseForgeService;
use Cosmii02\ModpackManager\Services\FtbService;
use Cosmii02\ModpackManager\Services\HangarService;
use Cosmii02\ModpackManager\Services\ModrinthService;
use Cosmii02\ModpackManager\Services\SpigetService;
use Cosmii02\ModpackManager\Support\BlockedRequestException;
use Cosmii02\ModpackManager\Support\OutboundGuard;
use Cosmii02\ModpackManager\Support\Providers;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

require_once __DIR__ . '/ModpackManagerTestCase.php';
require_once __DIR__ . '/Helpers.php';

uses(ModpackManagerTestCase::class);

const ALL_PROVIDERS_ON = ['modrinth' => true, 'curseforge' => true, 'ftb' => true, 'atlauncher' => true, 'spigot' => true, 'hangar' => true];

/** Evaluate the shipped config file's provider switches with the given env values. */
function providerConfigWith(array $env): array
{
    $keys = array_map(fn ($p) => 'MODPACK_MANAGER_PROVIDER_' . strtoupper($p), Providers::ALL);
    foreach ($keys as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
    foreach ($env as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return (require dirname(__DIR__) . '/config/modpack-manager.php')['providers'];
    } finally {
        foreach ($keys as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }
}

// ─── Defaults and switches ───────────────────────────────────────────────────

it('enables only Modrinth and CurseForge by default', function () {
    expect(providerConfigWith([]))->toBe([
        'modrinth' => true, 'curseforge' => true, 'ftb' => false, 'atlauncher' => false, 'spigot' => false, 'hangar' => false,
    ]);
});

it('only changes a provider default for a real boolean env value', function () {
    $config = providerConfigWith([
        'MODPACK_MANAGER_PROVIDER_FTB' => 'true',
        'MODPACK_MANAGER_PROVIDER_ATLAUNCHER' => 'maybe',
        'MODPACK_MANAGER_PROVIDER_MODRINTH' => 'false',
        'MODPACK_MANAGER_PROVIDER_HANGAR' => '',
    ]);

    expect($config['ftb'])->toBeTrue()
        ->and($config['atlauncher'])->toBeFalse()
        ->and($config['modrinth'])->toBeFalse()
        ->and($config['hangar'])->toBeFalse();
});

it('hides CurseForge while no API key is set', function () {
    config()->set('modpack-manager.providers', ALL_PROVIDERS_ON);
    config()->set('modpack-manager.curseforge_api_key', '');
    expect(Providers::enabled('curseforge'))->toBeFalse()
        ->and(Providers::configured('curseforge'))->toBeTrue()
        ->and(Providers::enabled('unknown'))->toBeFalse();

    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');
    expect(Providers::enabled('curseforge'))->toBeTrue();
});

it('refuses to build a client for a disabled provider', function (string $class) {
    config()->set('modpack-manager.providers', ['modrinth' => false, 'curseforge' => false]);
    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');

    expect(fn () => app($class)->search(''))->toThrow(RuntimeException::class, 'disabled on this panel');
})->with([
    ModrinthService::class, CurseForgeService::class, FtbService::class, ATLauncherService::class, SpigetService::class, HangarService::class,
]);

// ─── Every provider client goes through the guard ────────────────────────────

it('sends every provider API call through the outbound guard', function (string $class, string $host) {
    config()->set('modpack-manager.providers', ALL_PROVIDERS_ON);
    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');
    $hits = 0;
    Http::fake(function () use (&$hits) {
        $hits++;

        return Http::response([], 200);
    });

    // The provider's own API host now resolves to a private address: the guard must stop it.
    OutboundGuard::resolveUsing(fn (string $h) => $h === $host ? ['10.0.0.5'] : ['93.184.215.14']);

    try {
        app($class)->search('');
    } catch (Throwable) {
        // A blocked call may surface as an exception or as an empty result.
    }

    expect($hits)->toBe(0);
})->with([
    [ModrinthService::class, 'api.modrinth.com'],
    [CurseForgeService::class, 'api.curseforge.com'],
    [FtbService::class, 'api.feed-the-beast.com'],
    [ATLauncherService::class, 'api.atlauncher.com'],
    [SpigetService::class, 'api.spiget.org'],
    [HangarService::class, 'hangar.papermc.io'],
]);

// ─── Spiget and Hangar links ─────────────────────────────────────────────────

it('only hands Wings a Spiget download that redirects to the Spiget CDN', function (string $location, bool $resolved) {
    config()->set('modpack-manager.providers', ALL_PROVIDERS_ON);
    $api = 'https://api.spiget.org/v2/resources/6245/download';
    $followed = 0;
    Http::fake(function (Request $request) use ($api, $location, &$followed) {
        if ($request->url() === $api) {
            return Http::response('', 302, ['Location' => $location]);
        }
        $followed++;

        return Http::response('jar', 200);
    });

    $url = app(SpigetService::class)->resolveDownloadUrl($api);

    expect($url)->toBe($resolved ? $location : $api)
        ->and($followed)->toBe(0); // the panel never downloads the file itself
})->with([
    'spiget cdn' => ['https://cdn.spiget.org/file/spiget-resources/6245.jar', true],
    'github' => ['https://github.com/x/y/releases/download/1/y.jar', false],
    'metadata' => ['http://169.254.169.254/latest/meta-data/', false],
]);

it('drops Spigot and Hangar external links that are not on their download allowlist', function () {
    config()->set('modpack-manager.providers', ALL_PROVIDERS_ON);

    $spiget = callPrivate(app(SpigetService::class), 'downloadSource', [[
        'id' => 1, 'external' => true, 'file' => ['externalUrl' => 'https://evil.example/plugin.jar'],
    ]]);
    $hangarExternal = callPrivate(app(HangarService::class), 'fileFor', [[
        'externalUrl' => 'https://github.com/x/y/releases/download/1/y.jar',
    ]]);
    $hangarOffList = callPrivate(app(HangarService::class), 'fileFor', [[
        'downloadUrl' => 'https://evil.example/y.jar', 'fileInfo' => ['name' => 'y.jar'],
    ]]);
    $hangarCdn = callPrivate(app(HangarService::class), 'fileFor', [[
        'downloadUrl' => 'https://hangarcdn.papermc.io/plugins/a/b/versions/1/PAPER/b.jar', 'fileInfo' => ['name' => 'b.jar'],
    ]]);

    expect($spiget)->toBe([null, null])
        ->and($hangarExternal[0])->toBeNull()
        ->and($hangarOffList[0])->toBeNull()
        ->and($hangarCdn)->toBe(['https://hangarcdn.papermc.io/plugins/a/b/versions/1/PAPER/b.jar', 'b.jar']);
});

// ─── Wings pulls ─────────────────────────────────────────────────────────────

it('only lets Wings pull allowlisted URLs of enabled providers into plain file names', function (string $url, ?string $name, bool $allowed) {
    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');
    $pulls = 0;
    Http::fake(function (Request $request) use (&$pulls) {
        if (str_contains($request->url(), '/files/pull')) {
            $pulls++;
        }

        return Http::response(['identifier' => 'x'], 200);
    });

    $repo = app(RetryingDaemonFileRepository::class);
    $repo->setServer($this->createServerModel());
    $call = fn () => $repo->pull($url, '/mods', array_filter(['filename' => $name]));

    if ($allowed) {
        $call();
        expect($pulls)->toBe(1);
    } else {
        expect($call)->toThrow(BlockedRequestException::class);
        expect($pulls)->toBe(0);
    }
})->with([
    'modrinth cdn' => ['https://cdn.modrinth.com/data/a/versions/b/c.jar', 'c.jar', true],
    'forgecdn' => ['https://edge.forgecdn.net/files/1/2/c.jar', 'c.jar', true],
    'ftb is off by default' => ['https://cdn.feed-the-beast.com/blob/aa/c.jar', 'c.jar', false],
    'random host' => ['https://evil.example/c.jar', 'c.jar', false],
    'internal' => ['http://10.0.0.1/c.jar', 'c.jar', false],
    'path in name' => ['https://cdn.modrinth.com/data/a/c.jar', '../../c.jar', false],
    'dotdot name' => ['https://cdn.modrinth.com/data/a/c.jar', '..', false],
]);

it('checks the whole download list before Wings fetches anything', function (array $download, string $message) {
    $repo = Mockery::mock(RetryingDaemonFileRepository::class);
    $repo->shouldNotReceive('pull', 'putContent', 'createDirectory');
    $server = $this->createServerModel();
    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => '1', 'modpack_name' => 'Pack', 'status' => 'installing',
    ]);
    $good = ['url' => 'https://cdn.modrinth.com/data/a/versions/b/ok.jar', 'dir' => '/mods', 'name' => 'ok.jar', 'size' => 10];

    expect(fn () => callPrivate(installService($repo), 'pullFilesThrottled', [$record, [$good, $download]]))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'off-list url' => [['url' => 'https://evil.example/a.jar', 'dir' => '/mods', 'name' => 'a.jar', 'size' => 1], 'not on the allowlist'],
    'climbing dir' => [['url' => 'https://cdn.modrinth.com/data/a.jar', 'dir' => '/mods/../../etc', 'name' => 'a.jar', 'size' => 1], 'unsafe path'],
    'zero-byte climbing' => [['url' => 'https://cdn.modrinth.com/data/a.jar', 'dir' => '/..', 'name' => 'x', 'size' => 0], 'unsafe path'],
]);

it('rejects unsafe paths from pack manifests', function (string $path, bool $safe) {
    $call = fn () => callPrivate(installService(), 'assertSafeRelativePath', [$path]);

    $safe ? expect($call())->toBeNull() : expect($call)->toThrow(RuntimeException::class, 'unsafe path');
})->with([
    ['mods/a.jar', true],
    ['config/sub/b.toml', true],
    ['/mods/a.jar', true], // leading slash is trimmed: still inside the server root
    ['../a.jar', false],
    ['mods/../../a.jar', false],
    ['mods\\..\\..\\a.jar', false],
    ["mods/a\0.jar", false],
    ['C:/a.jar', false],
    ['mods/..', false],
    ['', false],
]);

it('refuses the archive download when the URL is not on the provider allowlist', function () {
    $repo = Mockery::mock(RetryingDaemonFileRepository::class);
    $repo->shouldNotReceive('pull');
    $server = $this->createServerModel();
    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => '1', 'modpack_name' => 'Pack', 'status' => 'installing',
    ]);

    expect(fn () => callPrivate(installService($repo), 'stepDownload', [$record, 'https://evil.example/pack.mrpack']))
        ->toThrow(BlockedRequestException::class);
});

it('refuses to run an install whose provider has been switched off', function () {
    $server = $this->createServerModel();
    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'ftb', 'modpack_id' => '1', 'modpack_name' => 'Pack', 'status' => 'installing',
    ]);

    expect(fn () => callPrivate(installService(), 'resolvePlan', [$record, ['provider' => 'ftb', 'pack_id' => 1, 'version_id' => 2]]))
        ->toThrow(RuntimeException::class, 'disabled on this panel');
});

it('only fetches server icons from the provider image hosts', function (string $url, int $expectedHits) {
    $hits = 0;
    Http::fake(function () use (&$hits) {
        $hits++;

        return Http::response('not-an-image', 200, ['Content-Type' => 'text/plain']);
    });
    $server = $this->createServerModel();
    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => '1', 'modpack_name' => 'Pack',
        'status' => 'installing', 'modpack_icon_url' => $url,
    ]);

    callPrivate(installService(), 'syncServerIcon', [$record]);

    expect($hits)->toBe($expectedHits);
})->with([
    'modrinth cdn' => ['https://cdn.modrinth.com/data/a/icon.png', 1],
    'other host' => ['https://evil.example/icon.png', 0],
    'metadata' => ['http://169.254.169.254/latest/meta-data/', 0],
    'another provider' => ['https://media.forgecdn.net/avatars/1/icon.png', 0],
]);

// ─── Pages ───────────────────────────────────────────────────────────────────

/** A Livewire test for a plugin page with a fake Wings and fake (empty) provider APIs. */
function pageAs(object $test, string $page)
{
    config()->set('modpack-manager.required_egg_tags', []);
    Http::fake(fn () => Http::response([], 200));
    [$user, $server] = $test->generateTestAccount([SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate]);
    $test->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    return livewire($page);
}

it('re-checks the provider, URL and file name of a single mod install', function (string $mode, mixed $provider, string $url, mixed $name, bool $ok) {
    config()->set('modpack-manager.providers', ['modrinth' => true, 'curseforge' => true, 'hangar' => false]);
    config()->set('modpack-manager.curseforge_api_key', 'test-key-not-real');
    $page = new ModBrowserPage();
    $page->mode = $mode;
    $call = fn () => callPrivate($page, 'assertSafeDownload', [$provider, $url, $name]);

    $ok ? expect($call())->toBeNull() : expect($call)->toThrow(RuntimeException::class);
})->with([
    'modrinth jar' => ['mods', 'modrinth', 'https://cdn.modrinth.com/data/a/x.jar', 'x.jar', true],
    'curseforge jar' => ['mods', 'curseforge', 'https://edge.forgecdn.net/files/1/2/x.jar', 'x.jar', true],
    'internal url' => ['mods', 'modrinth', 'http://10.0.0.1/x.jar', 'x.jar', false],
    'other provider host' => ['mods', 'modrinth', 'https://edge.forgecdn.net/files/1/2/x.jar', 'x.jar', false],
    'path in name' => ['mods', 'modrinth', 'https://cdn.modrinth.com/data/a/x.jar', '../../x.jar', false],
    'empty name' => ['mods', 'modrinth', 'https://cdn.modrinth.com/data/a/x.jar', '', false],
    'disabled provider' => ['plugins', 'hangar', 'https://hangarcdn.papermc.io/plugins/a/x.jar', 'x.jar', false],
    'plugin source in mods mode' => ['mods', 'spigot', 'https://cdn.spiget.org/file/spiget-resources/1.jar', '1.jar', false],
    'no provider' => ['mods', null, 'https://cdn.modrinth.com/data/a/x.jar', 'x.jar', false],
]);

it('offers only enabled modpack sources and ignores a disabled one', function () {
    config()->set('modpack-manager.curseforge_api_key', '');
    $page = pageAs($this, ModpackBrowserPage::class);

    expect($page->instance()->availableProviders())->toBe(['modrinth']);

    $page->call('setProvider', 'ftb')->assertSet('provider', 'all')
        ->call('setProvider', 'modrinth')->assertSet('provider', 'modrinth');
});
