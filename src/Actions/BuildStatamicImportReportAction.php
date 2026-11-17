<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Actions;

use Capell\Core\Support\TableName;
use Capell\StatamicImporter\Data\StatamicSourceData;
use Capell\StatamicImporter\Support\StatamicSourceIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The dry-run report: counts, what would be created or revisited, and everything
 * that will not come across. It holds no entry content, file system paths outside
 * the source, or user data, so an operator can share it when asking for a migration review.
 *
 * @method static array<string, mixed> run(StatamicSourceData $source, ?int $siteId = null, ?StatamicSourceIdentity $identity = null)
 */
final class BuildStatamicImportReportAction
{
    use AsFake;
    use AsObject;

    /** @return array<string, mixed> */
    public function handle(StatamicSourceData $source, ?int $siteId = null, ?StatamicSourceIdentity $identity = null): array
    {
        $previouslyImported = $this->previouslyImported($source, $siteId, $identity);
        $entryCount = count($source->entries);

        return [
            'format' => 'capell-statamic-import-report-v1',
            'source' => [
                'checksum' => $source->checksum,
                'sites' => $source->sites,
            ],
            'counts' => $source->inventory,
            'plan' => [
                'localisations' => $entryCount,
                'pages' => count(array_unique(array_map(static fn ($entry): string => $entry->pageKey, $source->entries))),
                'new' => $entryCount - $previouslyImported,
                'previously_imported' => $previouslyImported,
                'with_url' => count(array_filter($source->entries, static fn ($entry): bool => $entry->url !== null)),
                'drafts' => count(array_filter($source->entries, static fn ($entry): bool => ! $entry->published)),
                'not_importable' => count($source->errors),
            ],
            'unmapped' => $source->unmapped,
            'risks' => $source->risks,
            'refused_files' => $source->refusals,
            'errors' => $source->errors,
        ];
    }

    /**
     * Counts only this source's own earlier imports: the lookup is bound to the source
     * identity, so another Statamic site imported into the same Capell site is not counted.
     */
    private function previouslyImported(StatamicSourceData $source, ?int $siteId, ?StatamicSourceIdentity $identity): int
    {
        $table = TableName::resolve('import_source_keys');

        if ($siteId === null || $identity === null || $source->entries === [] || ! Schema::hasTable($table)) {
            return 0;
        }

        $hashes = array_map(static fn ($entry): string => hash('sha256', $identity->key($entry->localisationKey())), $source->entries);
        $found = 0;

        foreach (array_chunk($hashes, 500) as $chunk) {
            $found += DB::table($table)
                ->where('site_scope', 'site:' . $siteId)
                ->where('source_environment', StatamicSourceIdentity::SOURCE_ENVIRONMENT)
                ->where('source_identity', $identity->identity())
                ->where('entity_type', 'page-translation')
                ->whereIn('source_key_hash', $chunk)
                ->count();
        }

        return $found;
    }
}
