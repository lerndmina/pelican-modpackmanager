<?php

use App\Enums\ContainerStatus;
use App\Repositories\Daemon\DaemonServerRepository;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Support\BlockedRequestException;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/ModpackManagerTestCase.php';
require_once __DIR__ . '/Helpers.php';

uses(ModpackManagerTestCase::class);

const GOOD_MRPACK = 'https://cdn.modrinth.com/data/abc/versions/def/pack.mrpack';

/**
 * Bind a fake Wings power API. $states is returned in order by getState();
 * every call is appended to $calls so tests can check ordering.
 */
function fakeDaemon(array $states, array &$calls): DaemonServerRepository
{
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->shouldReceive('setServer')->andReturnSelf();
    $daemon->shouldReceive('getState')->andReturnUsing(function () use (&$states, &$calls) {
        $calls[] = 'getState';

        return array_key_exists(0, $states) ? array_shift($states) : ContainerStatus::Offline;
    });
    $daemon->shouldReceive('power')->andReturnUsing(function (string $action) use (&$calls) {
        $calls[] = "power:{$action}";

        return Mockery::mock(\Illuminate\Http\Client\Response::class);
    });
    app()->instance(DaemonServerRepository::class, $daemon);

    return $daemon;
}

/** A file repository that records every call and must not be touched unless allowed. */
function recordingFileRepo(array &$calls): RetryingDaemonFileRepository
{
    $repo = Mockery::mock(RetryingDaemonFileRepository::class);
    $repo->shouldReceive('setServer')->andReturnSelf();
    $repo->shouldReceive('getContent', 'deleteFiles', 'pull', 'putContent', 'getDirectory', 'createDirectory', 'renameFiles', 'decompressFile')
        ->andReturnUsing(function () use (&$calls) {
            $calls[] = 'files';

            throw new RuntimeException('not found');
        });

    return $repo;
}

function stopTestRecord(object $test, string $provider = 'modrinth'): ModpackInstall
{
    $server = $test->createServerModel();

    return ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => $provider, 'modpack_id' => '1', 'modpack_name' => 'Pack',
        'status' => 'installing', 'steps' => (new ModpackInstall())->buildInitialSteps(),
    ]);
}

beforeEach(function () {
    Sleep::fake();
});

it('lists stopping the server as the first install step', function () {
    expect(array_key_first(ModpackInstall::STEPS))->toBe('stop_server');
});

it('refuses before touching any file when Wings cannot report the power state', function () {
    $calls = [];
    fakeDaemon([null], $calls);
    $record = stopTestRecord($this);

    $service = installService(recordingFileRepo($calls));

    expect(fn () => $service->install($record, ['create_backup' => false], ['provider' => 'modrinth', 'mrpack_url' => GOOD_MRPACK]))
        ->toThrow(RuntimeException::class, 'Could not confirm the server is stopped');

    $record->refresh();
    expect($calls)->toBe(['getState'])
        ->and($record->status)->toBe('failed')
        ->and($record->error_message)->toContain('Nothing on the server was changed')
        ->and($record->steps['stop_server'])->toBe(ModpackInstall::STEP_FAILED);
});

it('stops a running server and waits for it before any file is read or changed', function () {
    $calls = [];
    // Running -> stop -> Stopping -> Offline, then offline at every checkpoint until
    // Wings stops answering just after the first destructive step.
    fakeDaemon([
        ContainerStatus::Running, ContainerStatus::Stopping, ContainerStatus::Offline,
        ContainerStatus::Offline, ContainerStatus::Offline, ContainerStatus::Offline, ContainerStatus::Offline,
        null,
    ], $calls);
    $record = stopTestRecord($this);

    $service = installService(recordingFileRepo($calls));

    expect(fn () => $service->install($record, ['create_backup' => false], ['provider' => 'modrinth', 'mrpack_url' => GOOD_MRPACK]))
        ->toThrow(RuntimeException::class, 'Could not confirm the server is stopped');

    $firstFileCall = array_search('files', $calls, true);
    $stopCall = array_search('power:stop', $calls, true);
    expect($stopCall)->not->toBeFalse()
        ->and($firstFileCall)->not->toBeFalse()
        ->and($stopCall)->toBeLessThan($firstFileCall)
        // The server reported offline (third getState) before the first file call.
        ->and(array_slice($calls, 0, 4))->toBe(['getState', 'power:stop', 'getState', 'getState'])
        ->and(array_count_values($calls)['power:stop'])->toBe(1);

    $record->refresh();
    expect($record->steps['stop_server'])->toBe(ModpackInstall::STEP_DONE)
        ->and($record->error_message)->toContain('only partly installed')
        ->and($record->error_message)->toContain('may already have been deleted or replaced')
        ->and($record->error_message)->toContain('no backup was made');
});

it('stops the server again when it is started during the install', function () {
    $calls = [];
    fakeDaemon([
        ContainerStatus::Offline,                         // initial
        ContainerStatus::Offline,                         // before deleting backups
        ContainerStatus::Running, ContainerStatus::Offline, // started meanwhile, stopped again
        ContainerStatus::Offline, ContainerStatus::Offline,
        null,
    ], $calls);
    $record = stopTestRecord($this);

    $service = installService(recordingFileRepo($calls));

    expect(fn () => $service->install($record, ['create_backup' => false], ['provider' => 'modrinth', 'mrpack_url' => GOOD_MRPACK]))
        ->toThrow(RuntimeException::class);

    $record->refresh();
    expect(array_count_values($calls)['power:stop'] ?? 0)->toBe(1)
        ->and(implode("\n", array_map(fn ($l) => is_array($l) ? ($l['message'] ?? json_encode($l)) : (string) $l, $record->debug_log ?? [])))
        ->toContain('the server was started while the install was running');
});

it('halts without changing files when the server will not stop in time', function () {
    $calls = [];
    fakeDaemon(array_fill(0, 500, ContainerStatus::Running), $calls);
    $record = stopTestRecord($this);

    $service = installService(recordingFileRepo($calls));

    expect(fn () => $service->install($record, ['create_backup' => false], ['provider' => 'modrinth', 'mrpack_url' => GOOD_MRPACK]))
        ->toThrow(RuntimeException::class, 'did not stop within 3 minutes');

    $record->refresh();
    expect(in_array('files', $calls, true))->toBeFalse()
        // Graceful stop is re-sent every 30 s, never a kill.
        ->and(in_array('power:kill', $calls, true))->toBeFalse()
        ->and(array_count_values($calls)['power:stop'])->toBe(6)
        ->and($record->error_message)->toContain('Nothing on the server was changed');
});

it('checks the plan before the server is stopped', function (array $spec, string $exception, string $message) {
    $calls = [];
    fakeDaemon([ContainerStatus::Running], $calls);
    $record = stopTestRecord($this, $spec['provider']);

    $service = installService(recordingFileRepo($calls));

    expect(fn () => $service->install($record, [], $spec))
        ->toThrow($exception, $message);

    $record->refresh();
    expect($calls)->toBe([])
        ->and($record->error_message)->toContain('Nothing on the server was changed');
})->with([
    'off-list archive host' => [['provider' => 'modrinth', 'mrpack_url' => 'https://evil.example/pack.mrpack'], BlockedRequestException::class, 'allowlist'],
    'plain http archive' => [['provider' => 'modrinth', 'mrpack_url' => 'http://cdn.modrinth.com/pack.mrpack'], BlockedRequestException::class, 'https'],
    'disabled source' => [['provider' => 'ftb', 'pack_id' => 1, 'version_id' => 2], RuntimeException::class, 'disabled on this panel'],
]);

it('rejects unsafe file paths and hosts in a file-list plan before stopping the server', function (array $file, string $message) {
    $calls = [];
    fakeDaemon([ContainerStatus::Running], $calls);
    $record = stopTestRecord($this, 'atlauncher');
    $service = installService(recordingFileRepo($calls));
    callPrivate($service, 'resolvePlan', [$record, ['provider' => 'modrinth', 'mrpack_url' => GOOD_MRPACK]]);

    expect(fn () => callPrivate($service, 'preflightPlan', [$record, ['mode' => 'atlauncher', 'files' => [$file]]]))
        ->toThrow(RuntimeException::class, $message);
    expect($calls)->toBe([]);
})->with([
    'path escape' => [['url' => 'https://cdn.modrinth.com/a.jar', 'name' => 'a.jar', 'dir' => '../../etc'], 'unsafe path'],
    'IP-literal file host' => [['url' => 'https://169.254.169.254/a.jar', 'name' => 'a.jar'], 'IP addresses are not allowed'],
    'off-list file host' => [['url' => 'https://evil.example/a.jar', 'name' => 'a.jar'], 'allowlist'],
]);

it('names the install backup when a later step fails', function () {
    $service = installService();
    (new ReflectionProperty($service, 'filesTouched'))->setValue($service, true);
    (new ReflectionProperty($service, 'backupName'))->setValue($service, 'Before modpack install — Pack');

    expect(callPrivate($service, 'stateAfterFailure', []))
        ->toContain('restore the backup "Before modpack install — Pack"')
        ->toContain('Do not start it');
});
