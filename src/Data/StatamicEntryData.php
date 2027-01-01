<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Data;

/**
 * One Statamic entry in one Statamic site, already rendered to sanitised HTML.
 */
final readonly class StatamicEntryData
{
    /**
     * @param  array<string, list<string>>  $taxonomies  taxonomy handle => term slugs
     */
    public function __construct(
        public string $collection,
        public string $site,
        public string $id,
        public string $pageKey,
        public ?string $parentPageKey,
        public int $depth,
        public int $order,
        public string $title,
        public string $slug,
        public ?string $url,
        public string $html,
        public ?string $description,
        public bool $published,
        public ?string $date,
        public ?string $blueprint,
        public array $taxonomies,
        public string $sourcePath,
        public ?string $metaTitle = null,
    ) {}

    public function withHtml(string $html): self
    {
        return new self(
            collection: $this->collection,
            site: $this->site,
            id: $this->id,
            pageKey: $this->pageKey,
            parentPageKey: $this->parentPageKey,
            depth: $this->depth,
            order: $this->order,
            title: $this->title,
            slug: $this->slug,
            url: $this->url,
            html: $html,
            description: $this->description,
            published: $this->published,
            date: $this->date,
            blueprint: $this->blueprint,
            taxonomies: $this->taxonomies,
            sourcePath: $this->sourcePath,
            metaTitle: $this->metaTitle,
        );
    }

    /** Stable source key for one localisation of an entry. */
    public function localisationKey(): string
    {
        return $this->collection . ':' . $this->site . ':' . $this->id;
    }

    /**
     * The fields the source-key checksum covers, so an unchanged entry is skipped on a rerun.
     *
     * @return array<string, mixed>
     */
    public function fingerprint(): array
    {
        return [
            'title' => $this->title,
            'slug' => $this->slug,
            'url' => $this->url,
            'html' => $this->html,
            'description' => $this->description,
            'published' => $this->published,
            'date' => $this->date,
            'parent' => $this->parentPageKey,
            'order' => $this->order,
            'taxonomies' => $this->taxonomies,
            // Only present when set, so sources without SEO titles keep their checksum.
            ...($this->metaTitle !== null ? ['meta_title' => $this->metaTitle] : []),
        ];
    }
}
