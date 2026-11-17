<?php

declare(strict_types=1);

use Capell\StatamicImporter\Actions\ReadStatamicSiteAction;
use Capell\StatamicImporter\Exceptions\StatamicSourceRefusedException;
use Capell\StatamicImporter\Support\StatamicSourceDirectory;
use Capell\StatamicImporter\Tests\Support\StatamicFixture;

it('refuses a directory that is not a Statamic site', function (): void {
    $empty = sys_get_temp_dir() . '/capell-statamic-empty-' . bin2hex(random_bytes(4));
    mkdir($empty);

    expect(fn () => ReadStatamicSiteAction::run($empty))->toThrow(StatamicSourceRefusedException::class)
        ->and(fn () => ReadStatamicSiteAction::run($empty . '/missing'))->toThrow(StatamicSourceRefusedException::class);
});

it('never follows a symbolic link out of the source', function (): void {
    $site = StatamicFixture::copy();
    $outside = sys_get_temp_dir() . '/capell-statamic-outside-' . bin2hex(random_bytes(4));
    mkdir($outside);
    file_put_contents($outside . '/secret.md', "---\nid: leaked-secret\ntitle: Leaked\n---\nSECRET-OUTSIDE-ROOT\n");
    symlink($outside . '/secret.md', $site . '/content/collections/pages/default/linked.md');
    symlink($outside, $site . '/content/collections/blog/linked-dir');

    $source = ReadStatamicSiteAction::run($site);

    expect(array_map(static fn ($entry): string => $entry->id, $source->entries))->not->toContain('leaked-secret')
        ->and(json_encode($source->entries, JSON_THROW_ON_ERROR))->not->toContain('SECRET-OUTSIDE-ROOT')
        ->and($source->refusals)->toContain(
            'content/collections/pages/default/linked.md: symbolic link not followed',
            'content/collections/blog/linked-dir: symbolic link not followed',
        );
});

it('does not resolve paths that climb out of the source root', function (): void {
    $directory = StatamicSourceDirectory::fromConfig(StatamicFixture::path());

    expect($directory->read('../../../composer.json'))->toBeNull()
        ->and($directory->read('content/../../capell.json'))->toBeNull()
        ->and($directory->refusals())->toContain('../../../composer.json: path is not inside the source');
});

it('refuses entry files over the size cap and sources with too many files', function (): void {
    $site = StatamicFixture::copy();
    file_put_contents($site . '/content/collections/blog/2024-06-01.huge.md', "---\nid: huge-entry\ntitle: Huge\n---\n" . str_repeat('a', 4096));
    config()->set('statamic-importer.limits.max_file_bytes', 2048);

    $source = ReadStatamicSiteAction::run($site);

    expect(array_map(static fn ($entry): string => $entry->id, $source->entries))->not->toContain('huge-entry')
        ->and($source->refusals)->toContain('content/collections/blog/2024-06-01.huge.md: larger than the per-file size limit');

    config()->set('statamic-importer.limits.max_files', 5);

    expect(fn () => ReadStatamicSiteAction::run($site))->toThrow(StatamicSourceRefusedException::class);
});

it('refuses YAML that tries to build PHP objects', function (): void {
    $site = StatamicFixture::copy();
    file_put_contents($site . '/content/collections/blog/2024-07-01.object.md', "---\nid: object-entry\ntitle: Object\nauthor: !php/object 'O:8:\"stdClass\":0:{}'\n---\nBody\n");

    $source = ReadStatamicSiteAction::run($site);

    expect(array_map(static fn ($entry): string => $entry->id, $source->entries))->not->toContain('object-entry')
        ->and($source->refusals)->toContain('content/collections/blog/2024-07-01.object.md: not valid YAML');
});

it('refuses YAML aliases so an alias expansion cannot exhaust memory', function (): void {
    $site = StatamicFixture::copy();
    file_put_contents($site . '/content/collections/blog/2024-07-02.aliases.md', "---\nid: alias-entry\ntitle: Aliases\na: &a [x, x, x, x, x, x, x, x, x]\nb: &b [*a, *a, *a, *a, *a, *a, *a, *a, *a]\nc: [*b, *b, *b, *b, *b, *b, *b, *b, *b]\n---\nBody\n");

    $source = ReadStatamicSiteAction::run($site);

    expect(array_map(static fn ($entry): string => $entry->id, $source->entries))->not->toContain('alias-entry')
        ->and($source->refusals)->toContain('content/collections/blog/2024-07-02.aliases.md: not valid YAML');
});

it('refuses a source larger than the total size cap', function (): void {
    config()->set('statamic-importer.limits.max_total_bytes', 1024);

    expect(fn () => ReadStatamicSiteAction::run(StatamicFixture::path()))->toThrow(StatamicSourceRefusedException::class);
});

it('reports entries without an id or title instead of importing them', function (): void {
    $site = StatamicFixture::copy();
    file_put_contents($site . '/content/collections/blog/2024-08-01.no-id.md', "---\ntitle: No id\n---\nBody\n");
    file_put_contents($site . '/content/collections/blog/2024-08-02.no-title.md', "---\nid: no-title\n---\nBody\n");

    $source = ReadStatamicSiteAction::run($site);

    expect($source->errors)->toBe([
        'content/collections/blog/2024-08-01.no-id.md: missing or invalid id',
        'content/collections/blog/2024-08-02.no-title.md: missing title',
    ]);
});
