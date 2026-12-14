<?php

use App\Enums\SubuserPermission;
use App\Models\Subuser;
use Cosmii02\ModpackManager\Filament\Server\Pages\ModBrowserPage;
use Cosmii02\ModpackManager\Filament\Server\Pages\ModpackBrowserPage;
use Cosmii02\ModpackManager\Jobs\InstallModpackJob;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

require_once __DIR__ . '/ModpackManagerTestCase.php';
require_once __DIR__ . '/Helpers.php';

uses(ModpackManagerTestCase::class);

const FULL_INSTALLER = [
    SubuserPermission::SettingsReinstall,
    SubuserPermission::FileRead,
    SubuserPermission::FileCreate,
    SubuserPermission::FileUpdate,
    SubuserPermission::FileDelete,
];

function openPluginPage(object $test, string $page, array $permissions)
{
    config()->set('modpack-manager.required_egg_tags', []);
    Http::fake(fn () => Http::response([], 200));
    [$user, $server] = $test->generateTestAccount($permissions);
    $test->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    return [livewire($page), $server, $user];
}

/** A file repository whose root holds the given folders; $worlds also contain a level.dat. */
function worldRepo(array $rootDirs, array $worlds, array $extracted = []): RetryingDaemonFileRepository
{
    $repo = Mockery::mock(RetryingDaemonFileRepository::class)->shouldIgnoreMissing();
    $repo->shouldReceive('getDirectory')->andReturnUsing(function (string $dir) use ($rootDirs, $worlds, $extracted) {
        $dir = '/' . trim($dir, '/');
        if ($dir === '/') {
            return array_map(fn ($name) => ['name' => $name, 'directory' => true], $rootDirs);
        }
        if (isset($extracted[$dir])) {
            return array_map(fn ($name) => ['name' => $name, 'directory' => true], $extracted[$dir]);
        }
        if (in_array(ltrim($dir, '/'), $worlds, true)) {
            return [['name' => 'level.dat', 'directory' => false]];
        }

        return [];
    });

    return $repo;
}

// ─── Who may use the pages ──────────────────────────────────────────────────

it('refuses the page to a subuser without the reinstall permission', function (string $page) {
    config()->set('modpack-manager.required_egg_tags', []);
    Http::fake(fn () => Http::response([], 200));
    [$user, $server] = $this->generateTestAccount([SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate, SubuserPermission::FileDelete]);
    $this->actingAs($user);
    Filament::setCurrentPanel('server');
    Filament::setTenant($server);

    expect($page::canAccess())->toBeFalse();
    livewire($page)->assertForbidden();
})->with([
    'modpacks' => [ModpackBrowserPage::class],
    'mods' => [ModBrowserPage::class],
]);

it('refuses an install when the reinstall permission is revoked after the page was opened', function () {
    Queue::fake();
    [$page, $server, $user] = modpackPageWithPackOpen($this, FULL_INSTALLER);

    Subuser::query()->where('server_id', $server->id)->where('user_id', $user->id)
        ->update(['permissions' => [SubuserPermission::FileRead->value]]);
    // A real request loads the tenant afresh; the test keeps one model in memory.
    // (Pelican also memoises permission checks in the per-request Context.)
    Filament::getTenant()->unsetRelation('subusers');
    \Illuminate\Support\Facades\Context::flush();

    $page->call('startInstall')->assertForbidden();
    Queue::assertNothingPushed();
    expect(ModpackInstall::query()->where('server_id', $server->id)->count())->toBe(0);
});

it('requires file permissions to install a modpack', function (array $permissions, array $set, bool $allowed) {
    Queue::fake();
    [$page, $server] = modpackPageWithPackOpen($this, $permissions);
    foreach ($set as $property => $value) {
        $page->set($property, $value);
    }

    $page->call('startInstall')->call('startInstall');

    if ($allowed) {
        Queue::assertPushed(InstallModpackJob::class, 1);
    } else {
        $page->assertForbidden();
        Queue::assertNothingPushed();
    }
})->with([
    'reinstall only' => [[SubuserPermission::SettingsReinstall, SubuserPermission::FileRead], [], false],
    'no file update' => [[SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate], [], false],
    'create + update, keep everything' => [[SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate], [], true],
    'wipe without delete' => [[SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate], ['deleteExisting' => true], false],
    'delete world without delete' => [[SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate], ['deleteWorld' => true], false],
    'wipe with delete' => [FULL_INSTALLER, ['deleteExisting' => true], true],
    'backup without backup permission' => [FULL_INSTALLER, ['createBackup' => true], false],
]);

it('requires the matching file permission for single mod changes', function (string $method, array $args, array $permissions) {
    [$page] = openPluginPage($this, ModBrowserPage::class, $permissions);

    $page->call($method, ...$args)->assertForbidden();
})->with([
    'install without create' => ['installItem', [], [SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileUpdate]],
    'remove without delete' => ['removeInstalledFile', ['a.jar'], [SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate]],
    'toggle without update' => ['toggleInstalledFile', ['a.jar'], [SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileDelete]],
]);

// ─── CurseForge key ──────────────────────────────────────────────────────────

it('never sends the CurseForge key to the browser', function (string $page) {
    $key = 'cf-key-must-stay-server-side-12345';
    config()->set('modpack-manager.curseforge_api_key', $key);
    config()->set('modpack-manager.providers', ['modrinth' => true, 'curseforge' => true]);
    [$component] = openPluginPage($this, $page, FULL_INSTALLER);

    $component->assertDontSee($key, false);
    expect(json_encode($component->instance()->all()))->not->toContain($key)
        ->and($component->html())->not->toContain($key);
})->with([
    'modpacks' => [ModpackBrowserPage::class],
    'mods' => [ModBrowserPage::class],
]);

// ─── Confirmation text ───────────────────────────────────────────────────────

it('says the world is kept and the server is stopped when nothing is wiped', function () {
    [$page] = modpackPageWithPackOpen($this, FULL_INSTALLER);
    $page->call('startInstall');

    $review = $page->instance()->getInstallReview();
    expect($review['stopsServer'])->toBeTrue()
        ->and($review['deleteWorld'])->toBeFalse()
        ->and($review['worldsToDelete'])->toBe([]);

    $page->assertSee('Stops the server first')
        ->assertSee('Keeps your world')
        ->assertSee('Deletes no files')
        ->assertDontSee('Permanently deletes the world');
});

it('lists the exact world folders and backups that will be deleted', function () {
    [$page] = modpackPageWithPackOpen($this, [...FULL_INSTALLER, SubuserPermission::BackupRead, SubuserPermission::BackupDelete]);
    $instance = $page->instance();
    $instance->detectedWorlds = ['world', 'world_nether'];
    $instance->availableBackups = [['id' => 7, 'name' => 'Sunday backup'], ['id' => 8, 'name' => 'Other']];
    $instance->deleteWorld = true;
    $instance->deleteExisting = true;
    $instance->deleteBackups = true;
    $instance->selectedBackupIds = [7];

    $review = $instance->getInstallReview();

    expect($review['worldsToDelete'])->toBe(['world', 'world_nether'])
        ->and($review['backupNames'])->toBe(['Sunday backup'])
        ->and($review['preservedFiles'])->toContain('ops.json', 'whitelist.json');

});

// ─── Worlds are never overwritten ────────────────────────────────────────────

it('finds every root folder that holds a level.dat as a world', function () {
    $service = installService(worldRepo(['world', 'mods', 'skyblock', 'config'], ['world', 'skyblock']));

    expect(array_keys(callPrivate($service, 'detectWorldFolders', [])))->toBe(['world', 'skyblock']);
});

it('drops pack downloads that would land inside a kept world', function () {
    $service = installService();
    (new ReflectionProperty($service, 'protectedWorlds'))->setValue($service, ['world' => true]);

    $kept = callPrivate($service, 'withoutProtectedWorldPaths', [[
        ['dir' => '/mods', 'name' => 'a.jar'],
        ['dir' => '/world/region', 'name' => 'r.0.0.mca'],
        ['dir' => '/', 'name' => 'world'],
        ['dir' => '/worlds', 'name' => 'x.txt'],
    ]]);

    expect(array_column($kept, 'name'))->toBe(['a.jar', 'x.txt'])
        ->and(readPrivate($service, 'skippedWorldPaths'))->toBe(['world/region/r.0.0.mca', 'world']);
});

it('leaves a world folder shipped in the pack archive behind instead of merging it', function () {
    $service = installService(worldRepo(['world', 'mods'], ['world'], ['/overrides' => ['world', 'config', 'mods']]));
    (new ReflectionProperty($service, 'protectedWorlds'))->setValue($service, ['world' => true]);

    expect(callPrivate($service, 'protectedWorldSkips', ['/overrides']))->toBe(['world']);
});

it('protects nothing when the user chose to delete the world', function () {
    // stepDeleteWorlds runs first, so the deleted world is gone when worlds are detected.
    $service = installService(worldRepo(['mods'], []));

    expect(callPrivate($service, 'detectWorldFolders', []))->toBe([]);
});

// ─── Backups ─────────────────────────────────────────────────────────────────

it('respects the server backup limit and stops before any file changes', function () {
    $server = $this->createServerModel(['backup_limit' => 0]);
    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => '1', 'modpack_name' => 'Pack',
        'status' => 'installing', 'steps' => (new ModpackInstall())->buildInitialSteps(),
    ]);
    $service = installService();

    expect(fn () => callPrivate($service, 'stepCreateBackup', [$record, ['create_backup' => true]]))
        ->toThrow(RuntimeException::class, 'backup limit reached');
    expect(readPrivate($service, 'filesTouched'))->toBeFalse();
});
