<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;

final class StatamicImporterConsoleCommandContribution implements ExtensionContribution
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
