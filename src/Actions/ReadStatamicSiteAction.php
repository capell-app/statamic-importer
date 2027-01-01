<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Actions;

use Capell\StatamicImporter\Data\StatamicEntryData;
use Capell\StatamicImporter\Data\StatamicSourceData;
use Capell\StatamicImporter\Exceptions\StatamicSourceRefusedException;
use Capell\StatamicImporter\Support\StatamicContentRenderer;
use Capell\StatamicImporter\Support\StatamicSourceDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Reads a Statamic site checkout without running any of it.
 *
 * @phpstan-type RawEntry array{collection: string, site: string, id: string, origin: ?string, title: ?string, slug: string, html: ?string, description: ?string, metaTitle: ?string, published: bool, protected: bool, date: ?string, blueprint: ?string, taxonomies: array<string, list<string>>, file: string}
 *
 * @method static StatamicSourceData run(string $path)
 */
final class ReadStatamicSiteAction
{
    use AsFake;
    use AsObject;

    public const string SITE_IS_PROTECTED = 'The whole Statamic site is behind a password or a login (config/statamic/protect.php), so no entry counts as published. Publish the pages here that visitors may see.';

    /** Order given to entries outside a collection structure. */
    private const int UNSTRUCTURED_ORDER = 1_000_000;

    /** Front matter keys the importer maps onto a Capell page or translation, or Statamic bookkeeping it deliberately ignores. */
    private const array MAPPED_FIELDS = [
        'id', 'title', 'slug', 'content', 'origin', 'blueprint', 'published', 'date',
        'updated_by', 'updated_at', 'description', 'meta_description', 'seo_description', 'excerpt', 'meta_title', 'seo_title',
    ];

    /** Blueprint field types whose values become page content or metadata. */
    private const array MAPPED_FIELD_TYPES = [
        'text', 'textarea', 'markdown', 'bard', 'slug', 'date', 'toggle', 'terms', 'hidden', 'section',
    ];

    /** Front matter keys whose value describes a Statamic template rather than content. */
    private const array TEMPLATE_FIELDS = ['template', 'layout'];

    private StatamicSourceDirectory $source;

    private StatamicContentRenderer $renderer;

    /** @var array{fields: array<string, true>, templates: array<string, true>, bard: array<string, true>, blueprint_fields: array<string, true>, navigation: array<string, true>} */
    private array $unmapped = ['fields' => [], 'templates' => [], 'bard' => [], 'blueprint_fields' => [], 'navigation' => []];

    /** @var array<string, true> */
    private array $risks = [];

    private bool $siteIsProtected = false;

    /** @var list<string> */
    private array $errors = [];

    public function handle(string $path): StatamicSourceData
    {
        $this->source = StatamicSourceDirectory::fromConfig($path);
        $this->renderer = new StatamicContentRenderer;
        $this->unmapped = ['fields' => [], 'templates' => [], 'bard' => [], 'blueprint_fields' => [], 'navigation' => []];
        $this->risks = [];
        $this->errors = [];

        $this->siteIsProtected = $this->protectsWholeSite();

        if ($this->siteIsProtected) {
            $this->risks[self::SITE_IS_PROTECTED] = true;
        }

        $sites = $this->sites();
        $defaultSite = array_key_first($sites);
        $collections = $this->collections();
        $maxEntries = $this->maxEntries();
        $entries = [];
        $collectionCounts = [];
        $parsed = 0;

        foreach ($collections as $handle => $config) {
            $tree = $this->structureTree($handle, $config, $defaultSite);
            $files = $this->entryFiles($handle, $sites, $defaultSite);
            $raw = [];

            foreach ($files as [$site, $file]) {
                if (++$parsed > $maxEntries) {
                    throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.too_many_entries', ['limit' => $maxEntries]));
                }

                $entry = $this->parseEntry($handle, $site, $file, $config);

                if ($entry !== null) {
                    $raw[] = $entry;
                }
            }

            $collectionCounts[$handle] = $this->countBySite($raw);
            array_push($entries, ...$this->resolveEntries($handle, $config, $raw, $tree));
        }

        $entries = $this->withEntryLinks($entries);
        usort($entries, static fn (StatamicEntryData $a, StatamicEntryData $b): int => [$a->depth, $a->collection, $a->order, $a->site === $defaultSite ? 0 : 1, $a->id]
            <=> [$b->depth, $b->collection, $b->order, $b->site === $defaultSite ? 0 : 1, $b->id]);

        $this->inspectBlueprints(array_keys($collections));
        $inventory = [
            'sites' => count($sites),
            'collections' => $collectionCounts,
            'entries' => count($entries),
            'taxonomies' => $this->taxonomyInventory(),
            'navigation' => $this->navigationInventory(),
            'assets' => $this->assetInventory(),
            'users' => count($this->source->files('users', ['yaml', 'yml'])),
            'fieldsets' => count($this->source->files('resources/fieldsets', ['yaml', 'yml'])),
            'templates' => $this->templateInventory(),
        ];

        if ($this->source->exists('config/statamic/sites.php')) {
            $this->risks['config/statamic/sites.php was not read because it is PHP; pass --site-language to map extra sites.'] = true;
        }

        if ($inventory['users'] > 0) {
            $this->risks['Users were counted but not imported; invite editors in Capell instead.'] = true;
        }

        return new StatamicSourceData(
            checksum: hash('sha256', json_encode(array_map(static fn (StatamicEntryData $entry): array => [$entry->localisationKey(), $entry->fingerprint()], $entries), JSON_THROW_ON_ERROR)),
            sites: $sites,
            defaultSite: $defaultSite,
            entries: $entries,
            inventory: $inventory,
            unmapped: array_map(array_keys(...), $this->unmapped),
            risks: array_keys($this->risks),
            refusals: $this->source->refusals(),
            errors: $this->errors,
        );
    }

    /** @return non-empty-array<string, array{name: string, locale: string}> */
    private function sites(): array
    {
        $configured = $this->source->yaml('resources/sites.yaml');
        $sites = [];

        foreach (is_array($configured) ? $configured : [] as $handle => $site) {
            if (! is_string($handle) || ! $this->isHandle($handle) || ! is_array($site)) {
                continue;
            }

            $sites[$handle] = [
                'name' => is_string($site['name'] ?? null) ? $site['name'] : $handle,
                'locale' => is_string($site['locale'] ?? null) ? $site['locale'] : $handle,
            ];
        }

        return $sites === [] ? ['default' => ['name' => 'Default', 'locale' => 'en']] : $sites;
    }

    /** @return array<string, array<array-key, mixed>> */
    private function collections(): array
    {
        $collections = [];

        foreach ($this->source->files('content/collections', ['yaml', 'yml']) as $file) {
            $handle = pathinfo($file, PATHINFO_FILENAME);

            if (! $this->isHandle($handle)) {
                $this->source->noteRefusal($file, 'collection handle is not a plain name');

                continue;
            }

            $collections[$handle] = $this->source->yaml($file) ?? [];
        }

        return $collections;
    }

    /**
     * @param  array<string, array{name: string, locale: string}>  $sites
     * @return list<array{0: string, 1: string}> [site handle, root-relative file]
     */
    private function entryFiles(string $collection, array $sites, string $defaultSite): array
    {
        $directory = 'content/collections/' . $collection;
        $files = [];

        foreach ($this->source->files($directory, ['md', 'yaml', 'yml']) as $file) {
            $files[] = [$defaultSite, $file];
        }

        foreach ($this->source->directories($directory) as $siteDirectory) {
            $site = basename($siteDirectory);

            if (! array_key_exists($site, $sites)) {
                $this->risks[sprintf('%s/%s is not a configured site, so its entries were not read.', $directory, $site)] = true;

                continue;
            }

            foreach ($this->source->files($siteDirectory, ['md', 'yaml', 'yml']) as $file) {
                $files[] = [$site, $file];
            }
        }

        return $files;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return RawEntry|null
     */
    private function parseEntry(string $collection, string $site, string $file, array $config): ?array
    {
        $contents = $this->source->read($file);

        if ($contents === null) {
            return null;
        }

        $body = null;

        if (str_ends_with($file, '.md')) {
            if (preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n?(.*)\z/s', $contents, $matches) === 1) {
                $data = $this->source->parseYaml($matches[1], $file);
                $body = $matches[2];
            } else {
                $data = [];
                $body = $contents;
            }
        } else {
            $data = $this->source->parseYaml($contents, $file);
        }

        if ($data === null) {
            return null;
        }

        $id = $data['id'] ?? null;
        $title = $data['title'] ?? null;

        if (! is_string($id) || trim($id) === '' || preg_match('/\A[A-Za-z0-9_-]{1,191}\z/', $id) !== 1) {
            $this->errors[] = $file . ': missing or invalid id';

            return null;
        }

        if (! is_string($title) || trim($title) === '') {
            $origin = $data['origin'] ?? null;

            if (! is_string($origin)) {
                $this->errors[] = $file . ': missing title';

                return null;
            }
        }

        [$date, $fileSlug] = $this->dateAndSlugFromFilename($file);
        $taxonomyHandles = array_values(array_filter(is_array($config['taxonomies'] ?? null) ? $config['taxonomies'] : [], is_string(...)));
        $taxonomies = [];

        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if (in_array($key, $taxonomyHandles, true)) {
                $terms = [];

                foreach (is_array($value) ? $value : [$value] as $term) {
                    if (is_string($term)) {
                        $terms[] = $term;
                    }
                }

                $taxonomies[$key] = $terms;

                continue;
            }

            if (in_array($key, self::TEMPLATE_FIELDS, true)) {
                if (is_string($value) && $value !== '') {
                    $this->unmapped['templates'][$collection . ': ' . $value] = true;
                }

                continue;
            }

            if (! in_array($key, self::MAPPED_FIELDS, true)) {
                $this->unmapped['fields'][$collection . '.' . $key] = true;
            }
        }

        $content = $data['content'] ?? $body;
        // A translation without a text of its own shows the text of its original. An emptied one says so with the key.
        $inherits = ! array_key_exists('content', $data) && trim((string) $body) === '';
        $html = $inherits ? null : '';

        if (is_array($content)) {
            $bard = $this->renderer->bard($content);
            $html = $bard['html'];

            foreach ($bard['unmapped'] as $unmapped) {
                $this->unmapped['bard'][$collection . ': ' . $unmapped] = true;
            }
        } elseif (is_string($content) && trim($content) !== '') {
            if (StatamicContentRenderer::containsAntlers($content)) {
                $this->risks[sprintf('%s contains Antlers tags; they are imported as plain text and never run.', $file)] = true;
            }

            $html = $this->renderer->markdown($content);
        }

        $slug = is_string($data['slug'] ?? null) && $data['slug'] !== '' ? $data['slug'] : $fileSlug;
        $description = null;

        foreach (['meta_description', 'seo_description', 'description', 'excerpt'] as $key) {
            if (is_string($data[$key] ?? null) && trim($data[$key]) !== '') {
                $description = Str::limit(trim(strip_tags($data[$key])), 500, '');

                break;
            }
        }

        $metaTitle = null;

        foreach (['meta_title', 'seo_title'] as $key) {
            if (is_string($data[$key] ?? null) && trim(strip_tags($data[$key])) !== '') {
                $metaTitle = Str::limit(trim(strip_tags($data[$key])), 255, '');

                break;
            }
        }

        return [
            'collection' => $collection,
            'site' => $site,
            'id' => $id,
            'origin' => is_string($data['origin'] ?? null) ? $data['origin'] : null,
            'title' => is_string($title) ? trim(strip_tags($title)) : null,
            'slug' => Str::slug($slug) !== '' ? Str::slug($slug) : Str::slug($id),
            'html' => $html,
            'description' => $description,
            'metaTitle' => $metaTitle,
            'published' => ($data['published'] ?? true) !== false,
            'protected' => ($data['protect'] ?? null) !== null && $data['protect'] !== false,
            'date' => $this->normaliseDate($data['date'] ?? null) ?? $date,
            'blueprint' => is_string($data['blueprint'] ?? null) ? $data['blueprint'] : null,
            'taxonomies' => $taxonomies,
            'file' => $file,
        ];
    }

    /**
     * Statamic stores a localised entry as its own file pointing at the original with
     * `origin`; Capell keeps one page with a translation per language.
     *
     * @param  array<array-key, mixed>  $config
     * @param  list<RawEntry>  $raw
     * @param  array<string, array{parent: ?string, depth: int, order: int}>  $tree
     * @return list<StatamicEntryData>
     */
    private function resolveEntries(string $collection, array $config, array $raw, array $tree): array
    {
        $byId = [];

        foreach ($raw as $entry) {
            $byId[$entry['id']] = $entry;
        }

        $resolved = [];
        $rootEntryId = $this->rootEntryId($config, $tree);
        $rootIds = [];
        // Site => original entry id => localised slug, built once so address building stays linear.
        $slugIndex = [];

        foreach ($raw as $index => $entry) {
            $rootIds[$index] = $this->rootId($entry, $byId);

            if ($rootIds[$index] !== null) {
                $slugIndex[$entry['site']][$rootIds[$index]] = $entry['slug'];
            }
        }

        foreach ($raw as $index => $entry) {
            $rootId = $rootIds[$index];

            if ($rootId === null) {
                $this->errors[] = $entry['file'] . ': origin entry was not found';

                continue;
            }

            $root = $byId[$rootId];
            $title = $entry['title'] ?? $root['title'];

            if ($title === null || $title === '') {
                $this->errors[] = $entry['file'] . ': missing title';

                continue;
            }

            // Entries outside the structure share one order and are sorted by id, so adding a file never reorders the rest.
            $position = $tree[$rootId] ?? ['parent' => null, 'depth' => 0, 'order' => self::UNSTRUCTURED_ORDER];
            $slug = $entry['slug'];

            $resolved[] = new StatamicEntryData(
                collection: $collection,
                site: $entry['site'],
                id: $entry['id'],
                pageKey: $collection . ':' . $rootId,
                parentPageKey: $position['parent'] !== null ? $collection . ':' . $position['parent'] : null,
                depth: $position['depth'],
                order: $position['order'],
                title: $title,
                slug: $slug,
                url: $this->url($config, $entry, $rootId === $rootEntryId, $tree, $rootEntryId, $slugIndex, $byId, $rootId, $collection),
                html: $entry['html'] ?? $root['html'] ?? '',
                description: $entry['description'],
                published: $entry['published'] && ! $this->isHiddenFromVisitors($config, $entry, $root),
                date: $entry['date'] ?? $root['date'],
                blueprint: $entry['blueprint'] ?? $root['blueprint'],
                taxonomies: $entry['taxonomies'] !== [] ? $entry['taxonomies'] : $root['taxonomies'],
                sourcePath: $entry['file'],
                metaTitle: $entry['metaTitle'],
            );
        }

        return $resolved;
    }

    /** The setting is PHP, so it is read as text and never run. Anything but an empty one counts as protection. */
    private function protectsWholeSite(): bool
    {
        $code = '';

        foreach (token_get_all($this->source->read('config/statamic/protect.php') ?? '') as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $code .= is_array($token) ? $token[1] : $token;
            }
        }

        return preg_match('/[\'"]default[\'"]\s*=>\s*+(?!(?:null|false)\s*[,\])])/i', $code) === 1;
    }

    /**
     * Whether the old site kept a published entry from visitors: behind a password or a login, or in a collection that
     * makes past dates private. A date still to come hides the page here by itself.
     *
     * @param  array<array-key, mixed>  $config
     * @param  RawEntry  $entry
     * @param  RawEntry  $root
     */
    private function isHiddenFromVisitors(array $config, array $entry, array $root): bool
    {
        $inherited = data_get($config, 'inject.protect');

        if ($this->siteIsProtected || $entry['protected'] || $root['protected'] || ($inherited !== null && $inherited !== false)) {
            return true;
        }

        $date = $entry['date'] ?? $root['date'];

        return $date !== null && data_get($config, 'date_behavior.past') === 'private' && CarbonImmutable::parse($date)->isPast();
    }

    /**
     * A text links to another entry by the id of that entry, so its address is known only once every entry is read.
     *
     * @param  list<StatamicEntryData>  $entries
     * @return list<StatamicEntryData>
     */
    private function withEntryLinks(array $entries): array
    {
        $addresses = [];
        $inOneLanguage = [];

        foreach ($entries as $entry) {
            if ($entry->url !== null) {
                $addresses[$entry->id] = $entry->url;
                $inOneLanguage[$entry->site][Str::after($entry->pageKey, ':')] = $entry->url;
            }
        }

        return array_map(function (StatamicEntryData $entry) use ($addresses, $inOneLanguage): StatamicEntryData {
            $html = StatamicContentRenderer::resolveEntryLinks($entry->html, function (string $id) use ($entry, $addresses, $inOneLanguage): ?string {
                $url = $inOneLanguage[$entry->site][$id] ?? $addresses[$id] ?? null;

                if ($url === null) {
                    $this->risks[sprintf('%s links to an entry that has no address, so the words stay and the link goes.', $entry->sourcePath)] = true;
                }

                return $url;
            });

            return $html === $entry->html ? $entry : $entry->withHtml($html);
        }, $entries);
    }

    /**
     * @param  RawEntry  $entry
     * @param  array<string, RawEntry>  $byId
     */
    private function rootId(array $entry, array $byId): ?string
    {
        $id = $entry['id'];
        $seen = [];

        while (isset($byId[$id]) && $byId[$id]['origin'] !== null) {
            $seen[$id] = true;
            $id = $byId[$id]['origin'];

            if (isset($seen[$id]) || ! isset($byId[$id])) {
                return null;
            }
        }

        return isset($byId[$id]) ? $id : null;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  RawEntry  $entry
     * @param  array<string, array{parent: ?string, depth: int, order: int}>  $tree
     * @param  array<string, array<string, string>>  $slugIndex
     * @param  array<string, RawEntry>  $byId
     */
    private function url(array $config, array $entry, bool $isHome, array $tree, ?string $rootEntryId, array $slugIndex, array $byId, string $rootId, string $collection): ?string
    {
        $route = $config['route'] ?? null;

        if (is_array($route)) {
            $route = $route[$entry['site']] ?? reset($route);
        }

        if (! is_string($route) || trim($route) === '') {
            return null;
        }

        if ($isHome) {
            return '/';
        }

        $date = $entry['date'] !== null ? CarbonImmutable::parse($entry['date']) : null;
        $parentUri = '';
        $parent = $tree[$rootId]['parent'] ?? null;
        $guard = 0;

        while ($parent !== null && isset($byId[$parent]) && $guard++ < 50) {
            if ($parent !== $rootEntryId) {
                $parentSlug = $slugIndex[$entry['site']][$parent] ?? $byId[$parent]['slug'];
                $parentUri = $parentSlug . ($parentUri === '' ? '' : '/' . $parentUri);
            }

            $parent = $tree[$parent]['parent'] ?? null;
        }

        $url = strtr($route, [
            '{slug}' => $entry['slug'],
            '{{ slug }}' => $entry['slug'],
            '{parent_uri}' => $parentUri,
            '{{ parent_uri }}' => $parentUri,
            '{year}' => $date?->format('Y') ?? '',
            '{month}' => $date?->format('m') ?? '',
            '{day}' => $date?->format('d') ?? '',
        ]);

        if (str_contains($url, '{')) {
            $this->risks[sprintf('The %s route uses placeholders Capell cannot fill; those entries use /%s/{slug}.', $collection, $collection)] = true;
            $url = '/' . $collection . '/' . $entry['slug'];
        }

        $segments = array_values(array_filter(array_map(Str::slug(...), explode('/', $url)), static fn (string $segment): bool => $segment !== ''));

        return '/' . implode('/', $segments);
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  array<string, array{parent: ?string, depth: int, order: int}>  $tree
     */
    private function rootEntryId(array $config, array $tree): ?string
    {
        $structure = is_array($config['structure'] ?? null) ? $config['structure'] : [];

        if (($structure['root'] ?? false) !== true) {
            return null;
        }

        foreach ($tree as $id => $position) {
            if ($position['parent'] === null && $position['order'] === 0) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Page order and hierarchy from the collection structure, keyed by original entry id.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<string, array{parent: ?string, depth: int, order: int}>
     */
    private function structureTree(string $handle, array $config, string $defaultSite): array
    {
        $tree = null;

        foreach (["content/trees/collections/{$handle}.yaml", "content/trees/collections/{$defaultSite}/{$handle}.yaml"] as $file) {
            $data = $this->source->yaml($file);

            if (is_array($data) && is_array($data['tree'] ?? null)) {
                $tree = $data['tree'];

                break;
            }
        }

        $structure = is_array($config['structure'] ?? null) ? $config['structure'] : [];
        $tree ??= is_array($structure['tree'] ?? null) ? $structure['tree'] : [];
        $positions = [];
        $order = 0;
        $this->walkTree($tree, null, 0, $positions, $order);

        foreach ($positions as $position) {
            if ($position['parent'] !== null) {
                // Capell's page tree is a nested set, and Migration Assistant's source-key checksums cover the
                // whole page row, so writing parents would flag every ancestor as edited on the next run.
                $this->risks['Page hierarchy is kept in each address and in the page source details; arrange the page tree in Capell after importing.'] = true;

                break;
            }
        }

        return $positions;
    }

    /**
     * @param  array<array-key, mixed>  $branch
     * @param  array<string, array{parent: ?string, depth: int, order: int}>  $positions
     */
    private function walkTree(array $branch, ?string $parent, int $depth, array &$positions, int &$order): void
    {
        if ($depth > 50) {
            return;
        }

        foreach ($branch as $node) {
            if (! is_array($node) || ! is_string($node['entry'] ?? null) || isset($positions[$node['entry']])) {
                continue;
            }

            $id = $node['entry'];
            $positions[$id] = ['parent' => $parent, 'depth' => $depth, 'order' => $order++];

            if (is_array($node['children'] ?? null)) {
                $this->walkTree($node['children'], $id, $depth + 1, $positions, $order);
            }
        }
    }

    /** @param list<string> $collections */
    private function inspectBlueprints(array $collections): void
    {
        foreach ($collections as $collection) {
            foreach ($this->source->files('resources/blueprints/collections/' . $collection, ['yaml', 'yml']) as $file) {
                $blueprint = $this->source->yaml($file);

                if (! is_array($blueprint)) {
                    continue;
                }

                foreach ($this->blueprintFields($blueprint) as $handle => $type) {
                    if (! in_array($type, self::MAPPED_FIELD_TYPES, true) && ! in_array($handle, self::MAPPED_FIELDS, true)) {
                        $this->unmapped['blueprint_fields'][sprintf('%s/%s.%s (%s)', $collection, pathinfo($file, PATHINFO_FILENAME), $handle, $type)] = true;
                    }
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, string> field handle => field type
     */
    private function blueprintFields(array $node, int $depth = 0): array
    {
        if ($depth > 20) {
            return [];
        }

        $fields = [];

        if (is_string($node['handle'] ?? null) && is_array($node['field'] ?? null)) {
            $fields[$node['handle']] = is_string($node['field']['type'] ?? null) ? $node['field']['type'] : 'text';
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $fields = [...$fields, ...$this->blueprintFields($child, $depth + 1)];
            }
        }

        return $fields;
    }

    /** @return array<string, int> taxonomy handle => term count */
    private function taxonomyInventory(): array
    {
        $taxonomies = [];

        foreach ($this->source->files('content/taxonomies', ['yaml', 'yml']) as $file) {
            $handle = pathinfo($file, PATHINFO_FILENAME);
            $terms = count($this->source->files('content/taxonomies/' . $handle, ['yaml', 'yml']));

            foreach ($this->source->directories('content/taxonomies/' . $handle) as $siteDirectory) {
                $terms += count($this->source->files($siteDirectory, ['yaml', 'yml']));
            }

            $taxonomies[$handle] = $terms;
        }

        if ($taxonomies !== []) {
            $this->risks['Taxonomy terms are kept on each page as source metadata, not created as Capell tags yet.'] = true;
        }

        return $taxonomies;
    }

    /** @return array<string, int> navigation handle => item count */
    private function navigationInventory(): array
    {
        $navigation = [];

        foreach ($this->source->files('content/navigation', ['yaml', 'yml']) as $file) {
            $handle = pathinfo($file, PATHINFO_FILENAME);
            $tree = $this->source->yaml('content/trees/navigation/' . $handle . '.yaml');
            $items = is_array($tree) && is_array($tree['tree'] ?? null) ? $this->countTreeItems($tree['tree']) : 0;
            $navigation[$handle] = $items;
            $this->unmapped['navigation'][$handle] = true;
        }

        return $navigation;
    }

    /** @param array<array-key, mixed> $tree */
    private function countTreeItems(array $tree, int $depth = 0): int
    {
        if ($depth > 50) {
            return 0;
        }

        $count = 0;

        foreach ($tree as $node) {
            if (is_array($node)) {
                $count++;
                $count += is_array($node['children'] ?? null) ? $this->countTreeItems($node['children'], $depth + 1) : 0;
            }
        }

        return $count;
    }

    /** @return array{containers: int, files: int, bytes: int} */
    private function assetInventory(): array
    {
        $containers = $this->source->files('content/assets', ['yaml', 'yml']);
        $measured = $this->source->measure('public/assets');

        if ($measured['files'] > 0) {
            $this->risks['Asset files were counted but not copied; upload them to the media library and relink images.'] = true;
        }

        return ['containers' => count($containers), ...$measured];
    }

    /** @return list<string> */
    private function templateInventory(): array
    {
        $templates = $this->source->findBySuffix('resources/views', ['.antlers.html', '.antlers.php', '.blade.php']);

        if ($templates !== []) {
            $this->risks['Templates are listed by name only and never run; rebuild them as Capell layouts and widgets.'] = true;
        }

        foreach ($templates as $template) {
            $this->unmapped['templates'][$template] = true;
        }

        return $templates;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function dateAndSlugFromFilename(string $file): array
    {
        $name = pathinfo($file, PATHINFO_FILENAME);

        if (preg_match('/\A(\d{4}-\d{2}-\d{2})(?:-(\d{4}))?\.(.+)\z/', $name, $matches) === 1) {
            $time = $matches[2] !== '' ? substr($matches[2], 0, 2) . ':' . substr($matches[2], 2, 2) : '00:00';

            return [$this->normaliseDate($matches[1] . ' ' . $time), $matches[3]];
        }

        return [null, $name];
    }

    private function normaliseDate(mixed $value): ?string
    {
        try {
            if (is_int($value)) {
                return CarbonImmutable::createFromTimestampUTC($value)->toIso8601String();
            }

            if (is_string($value) && trim($value) !== '') {
                return CarbonImmutable::parse($value, 'UTC')->toIso8601String();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param  list<RawEntry>  $entries
     * @return array<string, int>
     */
    private function countBySite(array $entries): array
    {
        $counts = [];

        foreach ($entries as $entry) {
            $site = $entry['site'];
            $counts[$site] = ($counts[$site] ?? 0) + 1;
        }

        return $counts;
    }

    private function isHandle(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $value) === 1;
    }

    private function maxEntries(): int
    {
        $value = config('statamic-importer.limits.max_entries', 20000);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : 20000;
    }
}
