<?php

declare(strict_types=1);

use Capell\StatamicImporter\Health\StatamicImporterHealthCheck;

it('passes when the import command is registered and the limits are valid', function (): void {
    $result = StatamicImporterHealthCheck::runDiagnostics()->sole();

    expect(StatamicImporterHealthCheck::passed())->toBeTrue()
        ->and($result->id)->toBe('statamic-importer.package-health')
        ->and($result->evidence)->toBe(['commandRegistered' => true, 'invalidLimits' => []]);
});

it('fails and names a limit that is not a positive whole number', function (): void {
    config()->set('statamic-importer.limits.max_files', 0);
    config()->set('statamic-importer.limits.max_depth', 'deep');

    $result = StatamicImporterHealthCheck::runDiagnostics()->sole();

    expect(StatamicImporterHealthCheck::passed())->toBeFalse()
        ->and($result->evidence['invalidLimits'])->toBe(['max_files', 'max_depth']);
});
