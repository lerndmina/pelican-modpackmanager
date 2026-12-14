<?php

use App\Enums\SubuserPermission;
use Cosmii02\ModpackManager\Filament\Server\Pages\ModpackBrowserPage;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Services\ModpackInstallService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

function installService(?RetryingDaemonFileRepository $repo = null): ModpackInstallService
{
    $repo ??= Mockery::mock(RetryingDaemonFileRepository::class)->shouldIgnoreMissing();

    return new ModpackInstallService($repo);
}

function callPrivate(object $object, string $method, array $args)
{
    $ref = new ReflectionMethod($object, $method);

    return $ref->invokeArgs($object, $args);
}

/** Read a private property (for asserting service state). */
function readPrivate(object $object, string $property)
{
    return (new ReflectionProperty($object, $property))->getValue($object);
}

const FAKE_MRPACK_URL = 'https://cdn.modrinth.com/data/abc12345/versions/v1/Pack-1.0.mrpack';

/** Fake Modrinth answers for one modpack project "abc12345" with one version "v1". */
function fakeModrinthPack(): void
{
    Http::fake([
        'api.modrinth.com/v2/project/abc12345/version*' => Http::response([[
            'id' => 'v1', 'name' => 'Pack 1.0', 'version_number' => '1.0', 'date_published' => '2026-01-01T00:00:00Z',
            'loaders' => ['fabric'], 'game_versions' => ['1.21.1'], 'version_type' => 'release',
            'files' => [['url' => FAKE_MRPACK_URL, 'filename' => 'Pack-1.0.mrpack', 'size' => 1_000_000, 'primary' => true, 'hashes' => []]],
        ]]),
        'api.modrinth.com/v2/project/abc12345' => Http::response([
            'id' => 'abc12345', 'slug' => 'pack', 'title' => 'Pack', 'description' => 'A pack', 'loaders' => ['fabric'],
        ]),
        '*' => Http::response([], 200),
    ]);
}

/**
 * The Modpacks page as a subuser with exactly $permissions, with a Modrinth pack
 * open and its version selected. Returns [$component, $server, $user].
 */
function modpackPageWithPackOpen(object $test, array $permissions): array
{
    config()->set('modpack-manager.required_egg_tags', []);
    fakeModrinthPack();
    [$user, $server] = $test->generateTestAccount($permissions);
    $test->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    $component = livewire(ModpackBrowserPage::class);

    if (in_array(SubuserPermission::SettingsReinstall, $permissions, true)) {
        $component->call('openModal', 'abc12345', 'modrinth')
            ->call('loadVersions')
            ->set('createBackup', false)
            ->set('deleteExisting', false);
    }

    return [$component, $server, $user];
}
