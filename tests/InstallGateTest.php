<?php

use App\Enums\SubuserPermission;
use Cosmii02\ModpackManager\Jobs\InstallModpackJob;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Services\ModpackInstallService;
use Cosmii02\ModpackManager\Support\InstallGate;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/ModpackManagerTestCase.php';
require_once __DIR__ . '/Helpers.php';

uses(ModpackManagerTestCase::class);

const INSTALLER = [SubuserPermission::SettingsReinstall, SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate, SubuserPermission::FileDelete];

function addAttempt(int $serverId, string $ago): void
{
    DB::table(InstallGate::TABLE)->insert(['server_id' => $serverId, 'user_id' => null, 'created_at' => now()->sub($ago)]);
}

function activeRecord(int $serverId, string $status = 'installing', ?\DateTimeInterface $updatedAt = null): ModpackInstall
{
    $record = ModpackInstall::query()->create([
        'server_id' => $serverId, 'provider' => 'modrinth', 'modpack_id' => 'x', 'modpack_name' => 'Other', 'status' => $status,
    ]);
    if ($updatedAt !== null) {
        ModpackInstall::query()->whereKey($record->id)->toBase()->update(['updated_at' => $updatedAt]);
    }

    return $record->fresh();
}

beforeEach(function () {
    config()->set('modpack-manager.rate_limit', ['cooldown_minutes' => 10, 'daily_limit' => 5]);
});

it('defaults to a 10 minute cooldown and 5 installs a day', function () {
    $config = require dirname(__DIR__) . '/config/modpack-manager.php';

    expect($config['rate_limit'])->toBe(['cooldown_minutes' => 10, 'daily_limit' => 5]);
});

it('keeps attempts in the database, not the cache', function () {
    $server = $this->createServerModel();
    addAttempt($server->id, '1 minute');

    Artisan::call('cache:clear');

    expect(InstallGate::refusal($server))->toContain('install limit');
});

it('allows the first install on a server', function () {
    expect(InstallGate::refusal($this->createServerModel()))->toBeNull();
});

it('enforces the cooldown and says when the next install is allowed', function () {
    $this->travelTo(now()->setTime(12, 0));
    $server = $this->createServerModel();
    addAttempt($server->id, '3 minutes');

    expect(InstallGate::refusal($server))
        ->toContain('10 minutes between installs')
        ->toContain('in 7 minutes (at 12:07 UTC)');

    $this->travel(8)->minutes();
    expect(InstallGate::refusal($server))->toBeNull();
});

it('caps installs per rolling 24 hours', function () {
    $this->travelTo(now()->setTime(12, 0));
    $server = $this->createServerModel();
    foreach (['23 hours', '20 hours', '10 hours', '5 hours', '1 hour'] as $ago) {
        addAttempt($server->id, $ago);
    }

    // The oldest of the five leaves the window an hour from now.
    expect(InstallGate::refusal($server))
        ->toContain('at most 5 per 24 hours')
        ->toContain('in 60 minutes (at 13:00 UTC)');

    $this->travel(61)->minutes();
    expect(InstallGate::refusal($server))->toBeNull();
});

it('does not count other servers or attempts older than a day', function () {
    $server = $this->createServerModel();
    $other = $this->createServerModel();
    foreach (range(1, 6) as $i) {
        addAttempt($other->id, "{$i} minutes");
        addAttempt($server->id, (24 + $i) . ' hours');
    }

    expect(InstallGate::refusal($server))->toBeNull();
});

it('turns a limit off when it is set to 0', function () {
    config()->set('modpack-manager.rate_limit', ['cooldown_minutes' => 0, 'daily_limit' => 0]);
    $server = $this->createServerModel();
    foreach (range(1, 8) as $i) {
        addAttempt($server->id, "{$i} minutes");
    }

    expect(InstallGate::refusal($server))->toBeNull();
});

it('allows one install at a time per server', function (string $status) {
    $server = $this->createServerModel();
    activeRecord($server->id, $status);

    expect(InstallGate::refusal($server))->toContain('already running on this server');
})->with(['pending', 'installing', 'cancelling']);

it('ignores an abandoned install record', function () {
    $server = $this->createServerModel();
    activeRecord($server->id, 'installing', now()->subSeconds(InstallGate::STALE_AFTER_SECONDS + 60));

    expect(InstallGate::refusal($server))->toBeNull();
});

it('records the attempt and creates the install together, or neither', function () {
    $server = $this->createServerModel();

    [$result, $reason] = InstallGate::attempt($server, null, fn () => 'created');
    expect($result)->toBe('created')->and($reason)->toBeNull()
        ->and(DB::table(InstallGate::TABLE)->where('server_id', $server->id)->count())->toBe(1);

    $called = false;
    [$result, $reason] = InstallGate::attempt($server, null, function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeFalse()->and($result)->toBeNull()->and($reason)->toContain('install limit')
        ->and(DB::table(InstallGate::TABLE)->where('server_id', $server->id)->count())->toBe(1);
});

it('queues an install from the page and refuses the next one with the reason', function () {
    Queue::fake();
    [$page, $server] = modpackPageWithPackOpen($this, INSTALLER);

    $page->call('startInstall')->call('startInstall');
    Queue::assertPushed(InstallModpackJob::class, 1);
    expect(DB::table(InstallGate::TABLE)->where('server_id', $server->id)->count())->toBe(1);

    // A second install while the first is still queued is refused, not superseded.
    $page->call('openModal', 'abc12345', 'modrinth')->call('loadVersions')
        ->set('createBackup', false)->set('deleteExisting', false)
        ->call('startInstall')->call('startInstall')
        ->assertNotified('Install not started');

    Queue::assertPushed(InstallModpackJob::class, 1);
    $first = ModpackInstall::query()->where('server_id', $server->id)->sole();
    expect($first->status)->toBe('pending');

    // Once it has finished, the cooldown still applies.
    $first->update(['status' => 'installed']);
    $page->call('openModal', 'abc12345', 'modrinth')->call('loadVersions')
        ->set('createBackup', false)->set('deleteExisting', false)
        ->call('startInstall')->call('startInstall')
        ->assertNotified('Install not started');
    Queue::assertPushed(InstallModpackJob::class, 1);
});

it('does not run a queued install while another is running on the server', function () {
    $server = $this->createServerModel();
    activeRecord($server->id, 'installing');
    $queued = activeRecord($server->id, 'pending');

    $service = Mockery::mock(ModpackInstallService::class);
    $service->shouldNotReceive('install');

    (new InstallModpackJob($queued->id, [], ['provider' => 'modrinth', 'mrpack_url' => FAKE_MRPACK_URL]))->handle($service);

    $queued->refresh();
    expect($queued->status)->toBe('failed')
        ->and($queued->error_message)->toContain('Nothing on the server was changed');
});

it('blocks mod browser file changes during a modpack install', function () {
    [$user, $server] = $this->generateTestAccount(INSTALLER);
    activeRecord($server->id, 'installing');
    $this->actingAs($user);
    \Filament\Facades\Filament::setCurrentPanel('server');
    \Filament\Facades\Filament::setTenant($server);
    config()->set('modpack-manager.required_egg_tags', []);
    \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response([], 200));

    Pest\Livewire\livewire(\Cosmii02\ModpackManager\Filament\Server\Pages\ModBrowserPage::class)
        ->call('removeInstalledFile', 'a.jar')
        ->assertNotified('A modpack install is running on this server');
});
