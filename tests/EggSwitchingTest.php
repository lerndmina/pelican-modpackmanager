<?php

use App\Models\Egg;
use App\Models\Server;
use App\Models\ServerVariable;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Services\ModpackInstallService;
use Cosmii02\ModpackManager\Support\EggSwitching;
use Cosmii02\ModpackManager\Tests\ModpackManagerTestCase;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/ModpackManagerTestCase.php';

uses(ModpackManagerTestCase::class);

/** Evaluate the shipped config file with the given env value (null = unset). */
function eggSwitchingConfigWith(?string $value): bool
{
    $key = 'MODPACK_MANAGER_DISABLE_EGG_SWITCHING';
    $previous = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];

    if ($value === null) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    } else {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return (require dirname(__DIR__) . '/config/modpack-manager.php')['disable_egg_switching'];
    } finally {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        if ($previous[0] !== false) {
            putenv("{$key}={$previous[0]}");
        }
    }
}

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

it('keeps egg switching disabled unless an admin explicitly turns it off', function (?string $env, bool $disabled) {
    expect(eggSwitchingConfigWith($env))->toBe($disabled);
})->with([
    'unset' => [null, true],
    'empty' => ['', true],
    'garbage' => ['maybe', true],
    'true' => ['true', true],
    'explicit false' => ['false', false],
    'explicit 0' => ['0', false],
    'explicit off' => ['off', false],
]);

it('treats anything but a real false in config as disabled', function (mixed $value, bool $disabled) {
    config()->set('modpack-manager.disable_egg_switching', $value);
    expect(EggSwitching::disabled())->toBe($disabled);
})->with([
    [null, true], [true, true], ['false', true], [0, true], [false, false],
]);

it('refuses every egg, startup, image and variable mutation when switching is disabled', function (string $method) {
    config()->set('modpack-manager.disable_egg_switching', true);
    $service = installService();
    $server = $this->createServerModel();

    $args = [];
    foreach ((new ReflectionMethod($service, $method))->getParameters() as $p) {
        $type = $p->getType()?->getName();
        $args[] = match (true) {
            $type === ModpackInstall::class => new ModpackInstall(['server_id' => $server->id]),
            $type === Server::class => $server,
            $type === Egg::class => $server->egg,
            $type === 'array' => ['mode' => 'curseforge_build', 'loader' => 'forge', 'mc' => '1.20.1', 'version' => '47.2.0'],
            $p->allowsNull() => null,
            default => 'forge',
        };
    }

    expect(fn () => callPrivate($service, $method, $args))
        ->toThrow(RuntimeException::class, 'Egg switching is disabled');
})->with([
    'configureSelfContainedPack',
    'configureLoaderEggAndReinstall',
    'switchToLoaderEgg',
    'applyLoaderVariables',
    'latestNeoForgeForMc',
    'applyServerPackCreatorTweaks',
    'configurePostReinstallLauncher',
    'prepareOfficialQuiltEgg',
    'findOfficialPelicanEgg',
    'importOfficialPelicanEgg',
]);

it('leaves egg, startup, image, variables and eggs untouched in the configure step', function (string $mode) {
    config()->set('modpack-manager.disable_egg_switching', true);
    Http::fake(); // anything sent would be recorded
    $server = $this->createServerModel();
    $server->ensureVariablesExist();
    $before = [
        $server->egg_id, $server->startup, $server->image, Egg::query()->count(),
        ServerVariable::query()->where('server_id', $server->id)->pluck('variable_value', 'variable_id')->all(),
        Egg::query()->pluck('script_install', 'id')->all(),
    ];

    $repo = Mockery::mock(RetryingDaemonFileRepository::class);
    $repo->shouldReceive('getContent')->andReturn(json_encode(['minecraft' => ['version' => '1.20.1', 'modLoaders' => [['id' => 'neoforge-21.1.1']]]]));
    $repo->shouldNotReceive('putContent', 'deleteFiles', 'renameFiles', 'pull');

    $record = ModpackInstall::query()->create([
        'server_id' => $server->id, 'provider' => 'curseforge', 'modpack_id' => '1', 'modpack_name' => 'Pack', 'status' => 'installing',
    ]);

    callPrivate(installService($repo), 'stepConfigureLoader', [$record, ['mode' => $mode, 'loader' => 'neoforge', 'mc' => '1.21.1', 'version' => '21.1.1']]);

    $server->refresh();
    expect([
        $server->egg_id, $server->startup, $server->image, Egg::query()->count(),
        ServerVariable::query()->where('server_id', $server->id)->pluck('variable_value', 'variable_id')->all(),
        Egg::query()->pluck('script_install', 'id')->all(),
    ])->toBe($before)
        ->and($record->refresh()->steps['configure_loader'])->toBe(ModpackInstall::STEP_DONE);
    Http::assertNothingSent();
})->with(['server_pack', 'curseforge_build', 'modrinth', 'ftb', 'atlauncher']);
