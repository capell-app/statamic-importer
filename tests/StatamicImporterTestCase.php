<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Tests;

use Capell\Core\Facades\CapellCore;
use Capell\MigrationAssistant\Tests\MigrationAssistantTestCase;
use Capell\StatamicImporter\Providers\StatamicImporterServiceProvider;
use Override;

abstract class StatamicImporterTestCase extends MigrationAssistantTestCase
{
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(StatamicImporterServiceProvider::$packageName);
    }

    /** @return array<int, class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            StatamicImporterServiceProvider::class,
        ];
    }
}
