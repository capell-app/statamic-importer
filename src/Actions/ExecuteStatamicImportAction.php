<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Actions;

use Capell\Core\Actions\ContentGraph\RebuildContentGraphForModelAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\ClaimImportSessionForExecutionAction;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Actions\Imports\AuthorizeExternalPageImportTargetAction;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportFailed;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportActor;
use Capell\MigrationAssistant\Support\PublicRecords;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\StatamicImporter\Data\StatamicEntryData;
use Capell\StatamicImporter\Data\StatamicImportResultData;
use Capell\StatamicImporter\Data\StatamicSourceData;
use Capell\StatamicImporter\Support\StatamicSourceIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Imports a Statamic site's entries as Capell pages, one translation per Statamic site.
 *
 * Every write goes through Migration Assistant's source-key importer, so a rerun
 * creates new entries, updates changed ones, skips unchanged ones and leaves pages
 * edited in Capell alone. All writes and the rollback report share one transaction.
 *
 * @method static StatamicImportResultData run(string $path, StatamicSourceIdentity $identity, ExternalPageImportTargetData $requestedTarget, array<string, int> $siteLanguages = [], ?Authenticatable $actor = null, bool $publish = false)
 */
final class ExecuteStatamicImportAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, int>  $siteLanguages  Statamic site handle => Capell language id
     */
    public function handle(
        string $path,
        StatamicSourceIdentity $identity,
        ExternalPageImportTargetData $requestedTarget,
        array $siteLanguages = [],
        ?Authenticatable $actor = null,
        bool $publish = false,
    ): StatamicImportResultData {
        $actor ??= auth()->user();
        // Authorisation is checked here, at action time, against the actor's site access.
        $target = AuthorizeExternalPageImportTargetAction::run($requestedTarget, $actor);
        $site = Site::query()->findOrFail($target->siteId);
        $source = ReadStatamicSiteAction::run($path);
        $languageWarnings = [];
        $languages = $this->languagesBySite($source, $site, $target, $siteLanguages, $languageWarnings);
        $report = BuildStatamicImportReportAction::run($source, $target->siteId, $identity);

        $session = ImportSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'source_environment' => StatamicSourceIdentity::SOURCE_ENVIRONMENT,
            'source_filename' => basename($path),
            'user_id' => $actor?->getAuthIdentifier(),
            'target_type' => 'site',
            'target_id' => $target->siteId,
            'target_label' => $site->name,
            'kind' => ImportSessionKind::SiteImport,
            'status' => ImportSessionStatus::Validated,
            'manifest' => [
                'package_type' => 'statamic-files',
                'source_handle' => $identity->handle,
                'source_identity' => $identity->identity(),
                'source_checksum' => $source->checksum,
                'target' => $target->pageAttributes(),
                'site_languages' => $languages,
            ],
            'resolution_map' => ['resolved' => [], 'unresolved' => []],
            'page_decisions' => [],
            'relation_decisions' => [],
            'validation_results' => ['blocking_errors' => []],
            'reviewed_at' => now(),
            'validated_at' => now(),
        ]);

        $claimed = ClaimImportSessionForExecutionAction::run($session, ImportSessionStatus::Running, [ImportSessionStatus::Validated]);

        if (! $claimed instanceof ImportSession) {
            throw new ImportRefusedException((string) __('capell-statamic-importer::commands.import.session_unavailable'));
        }

        $session = $claimed;
        // Content graphs are rebuilt after the import transaction commits.
        /** @var list<Translation> $translationsToIndex */
        $translationsToIndex = [];

        try {
            $import = function () use ($session, $identity, $source, $site, $target, $languages, $languageWarnings, $report, &$translationsToIndex, $publish): array {
                return $this->import($session, $identity, $source, $site, $target, $languages, $languageWarnings, $report, $translationsToIndex, $publish);
            };
            $summary = ImportActor::run($actor, static fn (): array => DB::transaction($import), $target->siteId);
        } catch (Throwable $throwable) {
            $failed = ClaimImportSessionForExecutionAction::run($session, ImportSessionStatus::Failed, [ImportSessionStatus::Running], $throwable->getMessage());

            if ($failed instanceof ImportSession) {
                event(new ImportFailed($failed, $throwable->getMessage()));
            }

            throw $throwable;
        }

        foreach ($translationsToIndex as $translation) {
            $this->rebuildContentGraph($translation);
        }

        CapellCoreHelper::flushCache([
            CacheEnum::SiteLanguages->value,
            CacheEnum::FirstPageByTypeForSite->value,
            CacheEnum::RelationExists->value,
        ]);

        return new StatamicImportResultData($session->refresh(), $summary);
    }

    /**
     * @param  array<string, int>  $languages
     * @param  list<string>  $languageWarnings
     * @param  array<string, mixed>  $report
     * @param  list<Translation>  $translationsToIndex
     * @return array<string, mixed>
     */
    private function import(ImportSession $session, StatamicSourceIdentity $identity, StatamicSourceData $source, Site $site, ExternalPageImportTargetData $target, array $languages, array $languageWarnings, array $report, array &$translationsToIndex, bool $publish): array
    {
        $importer = resolve(SourceKeyImporter::class);
        /** @var array<string, array<string, int>> $counts */
        $counts = ['pages' => $this->emptyCounts(), 'translations' => $this->emptyCounts(), 'urls' => $this->emptyCounts()];
        $changes = [];
        $warnings = $languageWarnings;

        if (DescribeImportDestinationAction::keepsImportsApart()) {
            $warnings[] = (string) __('capell-statamic-importer::commands.import.waits_for_approval');
        } elseif ($publish && PublicRecords::importerMayNotPublish(new Page()->forceFill(['site_id' => $target->siteId, 'blueprint_id' => $target->blueprintId]))) {
            $warnings[] = (string) __('capell-statamic-importer::commands.import.waits_for_publisher');
        }

        if ($publish && in_array(ReadStatamicSiteAction::SITE_IS_PROTECTED, $source->risks, true)) {
            $warnings[] = ReadStatamicSiteAction::SITE_IS_PROTECTED;
        }

        $actorId = is_int($session->user_id) ? $session->user_id : null;

        foreach ($this->groupByPage($source) as $pageKey => $localisations) {
            $primary = $this->primary($localisations, $source->defaultSite);
            $pageRow = [
                'name' => $primary->title,
                'order' => $primary->order,
                'published' => $primary->published,
                'date' => $primary->date,
                'meta' => $this->pageMeta($identity, $primary),
                ...$target->pageAttributes(),
            ];

            $result = $importer->import($session, 'page', $identity->key($pageKey), $pageRow, Page::class, static function (Page $page) use ($pageRow, $primary, $publish): Page {
                $page->forceFill(['site_id' => $pageRow['site_id'], 'blueprint_id' => $pageRow['blueprint_id']]);
                // A new page waits for somebody to publish it, unless the command says otherwise. One that is here keeps its state.
                $visibleFrom = match (true) {
                    ! $publish => $page->exists ? $page->visible_from : PublishSentinel::draftValue(),
                    ! $primary->published => PublishSentinel::draftValue(),
                    PublicRecords::importerMayNotPublish($page) => PublishSentinel::draftValue(),
                    default => ($page->exists && ! PublishSentinel::isDraftValue($page->visible_from) ? $page->visible_from : ($primary->date !== null ? CarbonImmutable::parse($primary->date) : now())),
                };

                $page->forceFill([
                    'uuid' => $page->exists ? $page->uuid : (string) Str::uuid(),
                    'name' => $pageRow['name'],
                    'site_id' => $pageRow['site_id'],
                    'layout_id' => $pageRow['layout_id'],
                    'blueprint_id' => $pageRow['blueprint_id'],
                    'meta' => $pageRow['meta'],
                    'visible_from' => $visibleFrom,
                ])->save();

                return $page;
            });

            $this->record($counts['pages'], $result->outcome);

            if ($result->outcome === 'conflict') {
                $warnings[] = (string) __('capell-statamic-importer::commands.import.page_conflict', ['entry' => $primary->sourcePath]);

                continue;
            }

            $page = Page::query()->withoutGlobalScopes()->findOrFail($result->targetId);

            if (in_array($result->outcome, ['created', 'updated'], true)) {
                $changes[] = new DatabaseRollbackChange($page, $result->beforeImage, $result);
            }

            foreach ($localisations as $entry) {
                $languageId = $languages[$entry->site] ?? null;

                if ($languageId === null) {
                    $counts['translations']['skipped']++;

                    continue;
                }

                // A page is a draft or not in all its languages at once, so visitors would read this one here.
                if ($primary->published && ! $entry->published) {
                    $counts['translations']['skipped']++;
                    $warnings[] = (string) __('capell-statamic-importer::commands.import.language_unpublished', ['entry' => $entry->sourcePath]);

                    continue;
                }

                array_push($changes, ...$this->importTranslation($importer, $session, $identity, $entry, $page, $languageId, $actorId, $counts, $warnings));
                array_push($changes, ...$this->importUrl($importer, $session, $identity, $entry, $page, $site, $languageId, $counts, $warnings));
            }
        }

        if ($changes !== []) {
            CreateDatabaseRollbackReportAction::run($session, $changes);
        }

        foreach ($changes as $change) {
            if ($change->model instanceof Translation) {
                $translationsToIndex[] = $change->model;
            }
        }

        $summary = [
            'entities' => $counts,
            'changed_records' => count($changes),
            'report' => $report,
            'warnings' => array_values(array_unique($warnings)),
        ];

        $session->forceFill([
            'status' => ImportSessionStatus::Completed,
            'executed_at' => now(),
            'result_summary' => $summary,
        ])->save();

        return $summary;
    }

    /**
     * @param  array<string, array<string, int>>  $counts
     * @param  list<string>  $warnings
     * @return list<DatabaseRollbackChange>
     */
    private function importTranslation(SourceKeyImporter $importer, ImportSession $session, StatamicSourceIdentity $identity, StatamicEntryData $entry, Page $page, int $languageId, ?int $actorId, array &$counts, array &$warnings): array
    {
        $row = [
            'title' => $entry->title,
            'content' => $entry->html,
            'language_id' => $languageId,
            'translatable_type' => $page->getMorphClass(),
            'translatable_id' => $page->getKey(),
            'meta' => array_filter(['description' => $entry->description, 'slug' => $entry->slug, 'title' => $entry->metaTitle], static fn (?string $value): bool => $value !== null),
        ];

        $result = $importer->import($session, 'page-translation', $identity->key($entry->localisationKey()), $row, Translation::class, static function (Translation $translation) use ($row, $actorId): Translation {
            $attributes = $row;

            if ($actorId !== null) {
                $attributes['updated_by'] = $actorId;

                if (! $translation->exists) {
                    $attributes['created_by'] = $actorId;
                }
            }

            // Saved quietly, as the Voyager importer does. Core's saved listener would create page URLs outside the
            // source-key journal, so a rollback could not remove them. Its other two effects are repeated here: caches
            // are flushed and content graphs rebuilt once the transaction commits. Model observers for search or
            // activity do not see these saves, which the migration guide tells operators to follow with a reindex.
            $translation->forceFill($attributes)->saveQuietly();

            return $translation;
        });

        $this->record($counts['translations'], $result->outcome);

        if ($result->outcome === 'conflict') {
            $warnings[] = (string) __('capell-statamic-importer::commands.import.translation_conflict', ['entry' => $entry->sourcePath]);

            return [];
        }

        if (! in_array($result->outcome, ['created', 'updated'], true)) {
            return [];
        }

        return [new DatabaseRollbackChange(Translation::query()->withoutGlobalScopes()->findOrFail($result->targetId), $result->beforeImage, $result)];
    }

    /**
     * @param  array<string, array<string, int>>  $counts
     * @param  list<string>  $warnings
     * @return list<DatabaseRollbackChange>
     */
    private function importUrl(SourceKeyImporter $importer, ImportSession $session, StatamicSourceIdentity $identity, StatamicEntryData $entry, Page $page, Site $site, int $languageId, array &$counts, array &$warnings): array
    {
        if ($entry->url === null) {
            return [];
        }

        $siteId = $this->intKey($site);
        $key = $identity->key($entry->localisationKey());

        if ($this->urlTakenByOthers($session, $key, $siteId, $languageId, $entry->url)) {
            $counts['urls']['skipped']++;
            $warnings[] = (string) __('capell-statamic-importer::commands.import.url_taken', ['url' => $entry->url, 'entry' => $entry->sourcePath]);

            return [];
        }

        $row = [
            'url' => $entry->url,
            'site_id' => $siteId,
            'language_id' => $languageId,
            'pageable_type' => $page->getMorphClass(),
            'pageable_id' => $page->getKey(),
            'status' => true,
        ];

        $result = $importer->import($session, 'page-url', $key, $row, PageUrl::class, static function (PageUrl $url) use ($row): PageUrl {
            $url->forceFill([...$row, 'is_manual' => false])->save();

            return $url;
        });

        $this->record($counts['urls'], $result->outcome);

        if ($result->outcome === 'conflict') {
            $warnings[] = (string) __('capell-statamic-importer::commands.import.url_conflict', ['url' => $entry->url]);

            return [];
        }

        if (! in_array($result->outcome, ['created', 'updated'], true)) {
            return [];
        }

        return [new DatabaseRollbackChange(PageUrl::query()->withoutGlobalScopes()->findOrFail($result->targetId), $result->beforeImage, $result)];
    }

    /** A URL is free when nothing outside the bin holds it, or only this entry's own earlier import does. */
    private function urlTakenByOthers(ImportSession $session, string $key, int $siteId, int $languageId, string $url): bool
    {
        $own = DB::table(TableName::resolve('import_source_keys'))->where([
            'site_scope' => 'site:' . $siteId,
            'source_environment' => $session->source_environment,
            'entity_type' => 'page-url',
            'source_key_hash' => hash('sha256', $key),
        ])->where('target_class', PageUrl::class)->value('target_id');

        return PageUrl::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('site_id', $siteId)
            ->where('language_id', $languageId)
            ->whereRaw('LOWER(url) = ?', [mb_strtolower($url)])
            ->when($own !== null, static fn ($query) => $query->whereKeyNot($own))
            ->exists();
    }

    /**
     * Statamic site handle => Capell language id. The first Statamic site imports into the
     * requested language; others use an explicit mapping or a language code that matches
     * their locale. A page holds one translation per language, so two Statamic sites can
     * never share a language: an explicit duplicate is refused, and a matched duplicate
     * (en_GB and en_US both matching en) is skipped with a warning, as is a site with no
     * language enabled on the Capell site.
     *
     * @param  array<string, int>  $explicit
     * @param  list<string>  $warnings
     * @return array<string, int>
     */
    private function languagesBySite(StatamicSourceData $source, Site $site, ExternalPageImportTargetData $target, array $explicit, array &$warnings): array
    {
        $supported = $site->languages()->get();
        $siteLanguage = Language::query()->find($site->language_id);

        if ($siteLanguage instanceof Language) {
            $supported->push($siteLanguage);
        }

        $languages = [];

        foreach ($source->sites as $handle => $config) {
            $isExplicit = array_key_exists($handle, $explicit);
            $languageId = $explicit[$handle] ?? null;

            if ($languageId === null && $handle === $source->defaultSite) {
                $languageId = $target->languageId;
                $isExplicit = true;
            }

            if ($languageId === null) {
                $code = mb_strtolower(explode('_', str_replace('-', '_', $config['locale']))[0]);
                $match = $supported->first(static fn (Language $language): bool => is_string($language->code) && mb_strtolower($language->code) === $code);
                $languageId = $match instanceof Language ? $this->intKey($match) : null;
            }

            if ($languageId === null) {
                $warnings[] = (string) __('capell-statamic-importer::commands.import.site_without_language', ['site' => $handle]);

                continue;
            }

            if ($supported->doesntContain(fn (Language $language): bool => $this->intKey($language) === $languageId)) {
                throw new ImportRefusedException((string) __('capell-statamic-importer::commands.import.language_not_on_site', ['site' => $handle]));
            }

            $holder = array_search($languageId, $languages, true);

            if ($holder !== false) {
                if ($isExplicit) {
                    throw new ImportRefusedException((string) __('capell-statamic-importer::commands.import.language_mapped_twice', ['site' => $handle, 'other' => $holder]));
                }

                $warnings[] = (string) __('capell-statamic-importer::commands.import.language_shared', ['site' => $handle, 'other' => $holder]);

                continue;
            }

            $languages[$handle] = $languageId;
        }

        return $languages;
    }

    /** @return array<string, list<StatamicEntryData>> */
    private function groupByPage(StatamicSourceData $source): array
    {
        $pages = [];

        foreach ($source->entries as $entry) {
            $pages[$entry->pageKey][] = $entry;
        }

        return $pages;
    }

    /** @param list<StatamicEntryData> $localisations */
    private function primary(array $localisations, string $defaultSite): StatamicEntryData
    {
        foreach ($localisations as $entry) {
            if ($entry->site === $defaultSite) {
                return $entry;
            }
        }

        return $localisations[0];
    }

    /** @return array<string, mixed> */
    private function pageMeta(StatamicSourceIdentity $identity, StatamicEntryData $entry): array
    {
        return [
            'imported' => [
                'source' => 'statamic',
                'source_identity' => 'statamic:' . $identity->handle . ':' . $entry->pageKey,
            ],
            'statamic' => array_filter([
                'collection' => $entry->collection,
                'entry_id' => Str::after($entry->pageKey, ':'),
                'blueprint' => $entry->blueprint,
                'date' => $entry->date,
                'parent_entry_id' => $entry->parentPageKey === null ? null : Str::after($entry->parentPageKey, ':'),
                'order' => $entry->order,
                'taxonomies' => $entry->taxonomies === [] ? null : $entry->taxonomies,
            ], static fn (mixed $value): bool => $value !== null),
        ];
    }

    private function rebuildContentGraph(Translation $translation): void
    {
        $translatable = $translation->translatable()->withoutGlobalScopes()->first();

        if ($translatable !== null) {
            RebuildContentGraphForModelAction::run($translatable);
        }
    }

    private function intKey(Model $model): int
    {
        $key = $model->getKey();

        if (! is_int($key) && (! is_string($key) || ! ctype_digit($key))) {
            throw new ImportRefusedException((string) __('capell-statamic-importer::commands.import.integer_key_required'));
        }

        return (int) $key;
    }

    /** @param array<string, int> $counts */
    private function record(array &$counts, string $outcome): void
    {
        if (array_key_exists($outcome, $counts)) {
            $counts[$outcome]++;
        }
    }

    /** @return array{created: int, updated: int, skipped: int, conflict: int} */
    private function emptyCounts(): array
    {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'conflict' => 0];
    }
}
