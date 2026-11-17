<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Override;

final class StatamicImporterHealthCheck implements ChecksExtensionHealth
{
    private const string COMMAND = 'statamic-importer:import';

    /** @var list<string> */
    private const array LIMITS = ['max_file_bytes', 'max_files', 'max_total_bytes', 'max_entries', 'max_depth'];

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /** @return Collection<int, DoctorCheckResultData> */
    public static function runDiagnostics(): Collection
    {
        $commandRegistered = array_key_exists(self::COMMAND, Artisan::all());
        $invalidLimits = [];

        foreach (self::LIMITS as $limit) {
            $value = config('statamic-importer.limits.' . $limit);

            if (! is_int($value) || $value < 1) {
                $invalidLimits[] = $limit;
            }
        }

        $passed = $commandRegistered && $invalidLimits === [];

        return collect([new DoctorCheckResultData(
            label: (string) __('capell-statamic-importer::health.importer.label'),
            passed: $passed,
            message: $passed
                ? (string) __('capell-statamic-importer::health.importer.passed')
                : (string) __('capell-statamic-importer::health.importer.failed'),
            remediation: $passed ? null : (string) __('capell-statamic-importer::health.importer.remediation'),
            id: 'statamic-importer.package-health',
            evidence: [
                'commandRegistered' => $commandRegistered,
                'invalidLimits' => $invalidLimits,
            ],
        )]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }
}
