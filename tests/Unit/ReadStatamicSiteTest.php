<?php

declare(strict_types=1);

use Capell\StatamicImporter\Actions\BuildStatamicImportReportAction;
use Capell\StatamicImporter\Actions\ReadStatamicSiteAction;
use Capell\StatamicImporter\Data\StatamicEntryData;
use Capell\StatamicImporter\Tests\Support\StatamicFixture;

function statamicEntry(string $id, string $site = 'default'): StatamicEntryData
{
    $source = ReadStatamicSiteAction::run(StatamicFixture::path());

    foreach ($source->entries as $entry) {
        if ($entry->id === $id && $entry->site === $site) {
            return $entry;
        }
    }

    throw new RuntimeException('Fixture entry not found.');
}

it('reads every collection entry and its localisations from the flat files', function (): void {
    $source = ReadStatamicSiteAction::run(StatamicFixture::path());

    expect($source->sites)->toBe([
        'default' => ['name' => 'Northwind Studio', 'locale' => 'en_GB'],
        'fr' => ['name' => 'Northwind Studio (Français)', 'locale' => 'fr_FR'],
    ])
        ->and($source->defaultSite)->toBe('default')
        ->and($source->entries)->toHaveCount(9)
        ->and($source->inventory['collections'])->toBe(['blog' => ['default' => 3], 'pages' => ['default' => 4, 'fr' => 2]])
        ->and($source->errors)->toBe([]);

    $french = statamicEntry('fr-about-0002', 'fr');

    expect($french->pageKey)->toBe('pages:7f1a2b3c-about')
        ->and($french->title)->toBe('À propos')
        ->and($french->url)->toBe('/a-propos');
});

it('keeps the page order, hierarchy and home page from the collection structure', function (): void {
    $source = ReadStatamicSiteAction::run(StatamicFixture::path());
    $pages = array_values(array_filter($source->entries, static fn (StatamicEntryData $entry): bool => $entry->collection === 'pages' && $entry->site === 'default'));

    expect(array_map(static fn (StatamicEntryData $entry): string => $entry->title, $pages))->toBe(['Home', 'About us', 'Contact', 'Meet the team'])
        ->and(statamicEntry('5b8c9d2e-home')->url)->toBe('/')
        ->and(statamicEntry('9d4e5f6a-team')->parentPageKey)->toBe('pages:7f1a2b3c-about')
        ->and(statamicEntry('9d4e5f6a-team')->url)->toBe('/about/team')
        ->and(statamicEntry('3c2d1e0f-contact')->published)->toBeFalse()
        ->and(statamicEntry('a1b2c3d4-hello')->url)->toBe('/journal/2024/hello-world')
        ->and(statamicEntry('a1b2c3d4-hello')->date)->toStartWith('2024-03-01')
        ->and(statamicEntry('a1b2c3d4-hello')->taxonomies)->toBe(['tags' => ['laravel', 'cms']])
        ->and(statamicEntry('a1b2c3d4-hello')->description)->toBe('Why we moved our studio site.');
});

it('renders Markdown and Bard to sanitised HTML without running scripts or Antlers', function (): void {
    $about = statamicEntry('7f1a2b3c-about')->html;
    $contact = statamicEntry('3c2d1e0f-contact')->html;
    $hello = statamicEntry('a1b2c3d4-hello')->html;
    $bard = statamicEntry('e5f6a7b8-bard')->html;

    expect($about)->toContain('<p>We are a four-person studio in Leeds.</p>')
        ->not->toContain('<script')
        ->and($contact)->toContain('href="https://example.com/work"')
        ->not->toContain('javascript:')
        ->and($hello)->not->toContain('<iframe')
        ->toContain('{{ partial:newsletter }}')
        ->and($bard)->toContain('<h2>A heading</h2>')
        ->toContain('<strong>Bold </strong>')
        ->not->toContain('javascript:')
        ->not->toContain('image_gallery');
});

it('reports what will not come across and the risks to check', function (): void {
    $report = BuildStatamicImportReportAction::run(ReadStatamicSiteAction::run(StatamicFixture::path()));

    expect(data_get($report, 'unmapped.fields'))->toContain('pages.hero_image', 'pages.sections')
        ->and(data_get($report, 'unmapped.templates'))->toContain('pages: home', 'resources/views/layout.antlers.html', 'resources/views/partials/newsletter.antlers.html')
        ->and(data_get($report, 'unmapped.bard'))->toContain('blog: set:image_gallery')
        ->and(data_get($report, 'unmapped.blueprint_fields'))->toContain('pages/page.hero_image (assets)', 'pages/page.sections (replicator)', 'blog/article.author (users)')
        ->and(data_get($report, 'unmapped.navigation'))->toBe(['main'])
        ->and(data_get($report, 'counts.taxonomies'))->toBe(['tags' => 2])
        ->and(data_get($report, 'counts.navigation'))->toBe(['main' => 3])
        ->and(data_get($report, 'counts.assets'))->toMatchArray(['containers' => 1, 'files' => 1])
        ->and(data_get($report, 'counts.users'))->toBe(1)
        ->and(data_get($report, 'plan'))->toMatchArray(['localisations' => 9, 'pages' => 7, 'new' => 9, 'previously_imported' => 0, 'drafts' => 2])
        ->and(implode("\n", array_filter((array) data_get($report, 'risks'), is_string(...))))->toContain('Antlers tags')
        ->toContain('Users were counted but not imported');
});

it('keeps user secrets, entry bodies and absolute paths out of the review report', function (): void {
    $json = json_encode(BuildStatamicImportReportAction::run(ReadStatamicSiteAction::run(StatamicFixture::path())), JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('FIXTUREHASH')
        ->not->toContain('editor@example.com')
        ->not->toContain('four-person studio')
        ->not->toContain(addcslashes(StatamicFixture::path(), '/'))
        ->not->toContain(StatamicFixture::path());
});
