<?php

declare(strict_types=1);

namespace Sunrice\Tests\StarterKit;

use Orchestra\Testbench\TestCase;
use Spatie\Honeypot\HoneypotServiceProvider;
use Spatie\ResponseCache\ResponseCacheServiceProvider;
use Sunrice\Admin\AdminServiceProvider;
use Sunrice\Cms\CmsServiceProvider;
use Sunrice\Notifications\NotificationsServiceProvider;
use Sunrice\StarterKit\StarterKitServiceProvider;
use Sunrice\Tests\WorkerDatabase;
use Sunrice\Tests\WorkerSkeleton;
use Workbench\App\Models\User;

use function Orchestra\Testbench\default_migration_path;
use function Orchestra\Testbench\load_migration_paths;

/** A Laravel app with the admin panel, the CMS and the starter kit. */
abstract class StarterKitTestCase extends TestCase
{
    use WorkerDatabase;
    use WorkerSkeleton;

    protected function getPackageProviders($app): array
    {
        return [AdminServiceProvider::class, NotificationsServiceProvider::class, CmsServiceProvider::class, HoneypotServiceProvider::class, ResponseCacheServiceProvider::class, StarterKitServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->useWorkerDatabase($app);
        $app['config']->set('auth.providers.users.model', User::class);
        // No calls to Have I Been Pwned from the tests: tests/Admin/StrongPasswordsTest fakes them.
        $app['config']->set('sunrice-admin.auth.password_uncompromised', false);
        load_migration_paths($app, default_migration_path());
    }
}
