<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Providers;

use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\StatamicImporter\Console\Commands\ImportStatamicSiteCommand;
use Override;
use Spatie\LaravelPackageTools\Package;

final class StatamicImporterServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-statamic-importer';

    public static string $packageName = 'capell-app/statamic-importer';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('statamic-importer')
            ->hasTranslations()
            ->hasCommand(ImportStatamicSiteCommand::class);
    }
}
