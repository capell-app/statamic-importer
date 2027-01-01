<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Console\Commands;

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\StatamicImporter\Actions\BuildStatamicImportReportAction;
use Capell\StatamicImporter\Actions\ExecuteStatamicImportAction;
use Capell\StatamicImporter\Actions\ReadStatamicSiteAction;
use Capell\StatamicImporter\Support\StatamicSourceIdentity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'statamic-importer:import')]
final class ImportStatamicSiteCommand extends Command
{
    /** @var string */
    protected $signature = 'statamic-importer:import
        {path : Root of the Statamic site (a local directory or a git checkout you have cloned)}
        {--source= : Stable name for this Statamic site, reused on every run (required with --execute)}
        {--execute : Import the entries; without it the command is a dry run that writes nothing}
        {--site= : Capell site id to import into}
        {--layout= : Layout id for imported pages}
        {--blueprint= : Page blueprint id for imported pages}
        {--language= : Capell language id for the first Statamic site}
        {--site-language=* : Map another Statamic site to a Capell language, as handle=language-id}
        {--actor-id= : Capell user id the import runs as (required with --execute, and with --site on a dry run)}
        {--publish-from-source-status : Put published entries live at once; without it new pages arrive as drafts}
        {--json : Print the report or result as JSON}';

    public function __construct()
    {
        parent::__construct();

        $this->description = (string) __('capell-statamic-importer::commands.import.description');
    }

    public function handle(): int
    {
        $path = $this->argument('path');

        try {
            if (! is_string($path) || $path === '') {
                throw new RuntimeException((string) __('capell-statamic-importer::commands.import.path_missing'));
            }

            return $this->option('execute') ? $this->runImport($path) : $this->dryRun($path);
        } catch (Throwable $throwable) {
            // Only the message is shown: it never carries file contents, credentials or a stack trace.
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }
    }

    private function dryRun(string $path): int
    {
        $siteId = null;
        $identity = null;

        if ($this->option('site') !== null) {
            // Counting earlier imports reads the target site's import records, so the actor must be able to use that site.
            $siteId = $this->requiredInt('site');
            $identity = $this->identity();

            if (! SiteAccess::forActor($this->actor())->canSiteId($siteId)) {
                throw new AuthorizationException((string) __('migration-assistant::imports.external_target_site_not_authorized'));
            }
        }

        $report = BuildStatamicImportReportAction::run(ReadStatamicSiteAction::run($path), $siteId, $identity);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info((string) __('capell-statamic-importer::commands.import.dry_run_heading'));
        $plan = is_array($report['plan'] ?? null) ? $report['plan'] : [];
        $unmapped = is_array($report['unmapped'] ?? null) ? $report['unmapped'] : [];
        $counts = is_array($report['counts'] ?? null) ? $report['counts'] : [];
        $rows = [
            ['sites', $counts['sites'] ?? 0],
            ['entries', $plan['localisations'] ?? 0],
            ['pages', $plan['pages'] ?? 0],
            ['new', $plan['new'] ?? 0],
            ['previously_imported', $plan['previously_imported'] ?? 0],
            ['with_url', $plan['with_url'] ?? 0],
            ['drafts', $plan['drafts'] ?? 0],
            ['not_importable', $plan['not_importable'] ?? 0],
            ['unmapped_fields', $this->countOf($unmapped['fields'] ?? []) + $this->countOf($unmapped['blueprint_fields'] ?? []) + $this->countOf($unmapped['bard'] ?? [])],
            ['unmapped_templates', $this->countOf($unmapped['templates'] ?? [])],
            ['risks', $this->countOf($report['risks'] ?? [])],
            ['refused_files', $this->countOf($report['refused_files'] ?? [])],
        ];

        $this->table(
            [(string) __('capell-statamic-importer::commands.import.columns.measure'), (string) __('capell-statamic-importer::commands.import.columns.value')],
            array_map(fn (array $row): array => [(string) __('capell-statamic-importer::commands.import.rows.' . $row[0]), $this->text($row[1])], $rows),
        );

        foreach (['risks', 'errors', 'refused_files'] as $list) {
            foreach (is_array($report[$list] ?? null) ? $report[$list] : [] as $line) {
                if (is_string($line)) {
                    $this->warn($line);
                }
            }
        }

        $this->line((string) __('capell-statamic-importer::commands.import.review_hint'));

        return self::SUCCESS;
    }

    private function runImport(string $path): int
    {
        $target = new ExternalPageImportTargetData(
            siteId: $this->requiredInt('site'),
            layoutId: $this->requiredInt('layout'),
            blueprintId: $this->requiredInt('blueprint'),
            languageId: $this->requiredInt('language'),
        );

        $result = ExecuteStatamicImportAction::run(
            $path,
            $this->identity(),
            $target,
            $this->siteLanguages(),
            $this->actor(),
            (bool) $this->option('publish-from-source-status'),
        );

        $summary = $result->summary;

        if ($this->option('json')) {
            $this->line(json_encode(['session' => $result->session->uuid, ...$summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $entities = is_array($summary['entities'] ?? null) ? $summary['entities'] : [];
        $this->table(
            array_map(static fn (string $column): string => (string) __('capell-statamic-importer::commands.import.columns.' . $column), ['entity', 'created', 'updated', 'skipped', 'conflict']),
            array_map(
                fn (int|string $entity, mixed $counts): array => is_array($counts)
                    ? [(string) $entity, $this->text($counts['created'] ?? 0), $this->text($counts['updated'] ?? 0), $this->text($counts['skipped'] ?? 0), $this->text($counts['conflict'] ?? 0)]
                    : [(string) $entity, '0', '0', '0', '0'],
                array_keys($entities),
                array_values($entities),
            ),
        );

        foreach (is_array($summary['warnings'] ?? null) ? $summary['warnings'] : [] as $warning) {
            if (is_string($warning)) {
                $this->warn($warning);
            }
        }

        $this->info((string) __('capell-statamic-importer::commands.import.executed', ['session' => $result->session->uuid]));

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function siteLanguages(): array
    {
        $map = [];
        $values = $this->option('site-language');

        foreach (is_array($values) ? $values : [] as $value) {
            if (! is_string($value) || preg_match('/\A([A-Za-z0-9_-]{1,100})=(\d+)\z/', $value, $matches) !== 1) {
                throw new RuntimeException((string) __('capell-statamic-importer::commands.import.site_language_invalid'));
            }

            $map[$matches[1]] = (int) $matches[2];
        }

        return $map;
    }

    private function identity(): StatamicSourceIdentity
    {
        $source = $this->option('source');

        if (! is_string($source) || $source === '') {
            throw new RuntimeException((string) __('capell-statamic-importer::commands.import.source_required'));
        }

        return StatamicSourceIdentity::fromHandle($source);
    }

    private function actor(): Authenticatable
    {
        $actor = auth()->getProvider()->retrieveById($this->requiredInt('actor-id'));

        if (! $actor instanceof Authenticatable) {
            throw new RuntimeException((string) __('capell-statamic-importer::commands.import.actor_not_found'));
        }

        return $actor;
    }

    private function requiredInt(string $option): int
    {
        $value = $this->option($option);

        if (! is_string($value) || preg_match('/\A[1-9]\d*\z/', $value) !== 1) {
            throw new RuntimeException((string) __('capell-statamic-importer::commands.import.option_required', ['option' => '--' . $option]));
        }

        return (int) $value;
    }

    private function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '0';
    }

    private function countOf(mixed $value): int
    {
        return is_array($value) ? count($value) : 0;
    }
}
