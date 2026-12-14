<?php

namespace Cosmii02\ModpackManager\Tests;

use App\Tests\Integration\IntegrationTestCase;
use Composer\Autoload\ClassLoader;
use Cosmii02\ModpackManager\ModpackManagerPlugin;
use Cosmii02\ModpackManager\Providers\ModpackManagerServiceProvider;
use Cosmii02\ModpackManager\Support\OutboundGuard;
use Filament\Facades\Filament;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;

/**
 * The panel skips plugin loading while running tests, so wire the plugin up the way PluginService would:
 * autoloading, config, views, migrations, the provider and the server panel plugin.
 * Run from the panel root with the plugin at plugins/modpack-manager.
 */
abstract class ModpackManagerTestCase extends IntegrationTestCase
{
    public function createApplication()
    {
        $root = dirname(__DIR__);

        /** @var ClassLoader $loader */
        $loader = require Application::inferBasePath() . '/vendor/autoload.php';
        $loader->addPsr4('Cosmii02\\ModpackManager\\', $root . '/src/');
        $loader->addPsr4('Cosmii02\\ModpackManager\\Tests\\', $root . '/tests/');

        $app = require Application::inferBasePath() . '/bootstrap/app.php';

        $app->booting(function (Application $app) use ($root) {
            $app['config']->set('modpack-manager', require $root . '/config/modpack-manager.php');
            $app['view']->addNamespace('modpack-manager', $root . '/resources/views');
            $app->make('migrator')->path($root . '/database/migrations');

            $app->register(ModpackManagerServiceProvider::class);

            Filament::getPanel('server')->plugin(new ModpackManagerPlugin());
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        // Tests never touch real DNS: every allowlisted host resolves to a public documentation-free address.
        if (class_exists(OutboundGuard::class)) {
            OutboundGuard::resolveUsing(fn (string $host) => ['93.184.215.14']);
        }
    }

    protected function tearDown(): void
    {
        if (class_exists(OutboundGuard::class)) {
            OutboundGuard::resolveUsing(null);
        }

        parent::tearDown();
    }
}
