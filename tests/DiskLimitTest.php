<?php

use App\Repositories\Daemon\DaemonServerRepository;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;

require_once __DIR__ . '/ModpackManagerTestCase.php';
require_once __DIR__ . '/Helpers.php';

uses(ModpackManagerTestCase::class);

const MIB = 1024 * 1024;

/** Fake Wings details reporting $usedBytes of disk in use. */
function diskDaemon(?int $usedBytes): void
{
    $daemon = Mockery::mock(DaemonServerRepository::class);
    $daemon->shouldReceive('setServer')->andReturnSelf();
    $daemon->shouldReceive('getDetails')->andReturn(['utilization' => ['disk_bytes' => $usedBytes]]);
    $daemon->shouldNotReceive('power');
    app()->instance(DaemonServerRepository::class, $daemon);
}

function diskRecord(object $test, int $diskMiB): ModpackInstall
{
    $server = $test->createServerModel(['disk' => $diskMiB]);

    return ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => '1', 'modpack_name' => 'Pack',
        'status' => 'installing', 'steps' => (new ModpackInstall())->buildInitialSteps(),
    ]);
}

/** A file repository that fails the test if anything is written. */
function untouchedRepo(): RetryingDaemonFileRepository
{
    $repo = Mockery::mock(RetryingDaemonFileRepository::class);
    $repo->shouldReceive('setServer')->andReturnSelf();
    $repo->shouldNotReceive('pull', 'putContent', 'deleteFiles', 'renameFiles', 'decompressFile');

    return $repo;
}

it('refuses a pack that is larger than the whole disk limit', function () {
    diskDaemon(0);
    $record = diskRecord($this, 100);

    expect(fn () => callPrivate(installService(), 'assertFitsDisk', [$record, 200 * MIB, 'The pack\'s files']))
        ->toThrow(RuntimeException::class, 'more than this server\'s whole disk limit of 100');
});

it('does not check servers without a disk limit', function () {
    diskDaemon(0);
    $record = diskRecord($this, 0);

    expect(callPrivate(installService(), 'assertFitsDisk', [$record, 500_000 * MIB, 'The pack\'s files']))->toBeNull();
});

it('warns, but does not refuse, when the pack probably does not fit in the free space', function () {
    diskDaemon(90 * MIB);
    $record = diskRecord($this, 100);

    callPrivate(installService(), 'assertFitsDisk', [$record, 50 * MIB, 'The pack\'s files']);

    expect(implode("\n", $record->fresh()->debug_log ?? []))->toContain('WARNING: The pack\'s files need about')
        ->toContain('looks free');
});

it('stays quiet when the pack fits', function () {
    diskDaemon(10 * MIB);
    $record = diskRecord($this, 100);

    callPrivate(installService(), 'assertFitsDisk', [$record, 50 * MIB, 'The pack\'s files']);

    expect(implode("\n", $record->fresh()->debug_log ?? []))->not->toContain('WARNING');
});

it('refuses a file-list pack before the server is stopped when its declared size is over the limit', function () {
    diskDaemon(0);
    $record = diskRecord($this, 100);
    $service = installService(untouchedRepo());
    callPrivate($service, 'resolvePlan', [$record, ['provider' => 'modrinth', 'mrpack_url' => 'https://cdn.modrinth.com/data/a/b/p.mrpack']]);

    $plan = ['mode' => 'atlauncher', 'files' => [
        ['url' => 'https://cdn.modrinth.com/data/a/1.jar', 'name' => '1.jar', 'size' => 60 * MIB],
        ['url' => 'https://cdn.modrinth.com/data/a/2.jar', 'name' => '2.jar', 'size' => 60 * MIB],
    ]];

    expect(fn () => callPrivate($service, 'preflightPlan', [$record, $plan]))
        ->toThrow(RuntimeException::class, 'whole disk limit');
});

it('refuses manifest downloads whose declared sizes exceed the limit before Wings pulls anything', function () {
    diskDaemon(0);
    $record = diskRecord($this, 100);
    $service = installService(untouchedRepo());
    callPrivate($service, 'resolvePlan', [$record, ['provider' => 'modrinth', 'mrpack_url' => 'https://cdn.modrinth.com/data/a/b/p.mrpack']]);

    $downloads = [
        ['url' => 'https://cdn.modrinth.com/data/a/1.jar', 'dir' => '/mods', 'name' => '1.jar', 'size' => 80 * MIB],
        ['url' => 'https://cdn.modrinth.com/data/a/2.jar', 'dir' => '/mods', 'name' => '2.jar', 'size' => 80 * MIB],
    ];

    expect(fn () => callPrivate($service, 'pullFilesThrottled', [$record, $downloads]))
        ->toThrow(RuntimeException::class, 'whole disk limit');
});
