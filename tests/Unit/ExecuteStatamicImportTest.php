<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\StatamicImporter\Actions\ExecuteStatamicImportAction;
use Capell\StatamicImporter\Support\StatamicSourceIdentity;
use Capell\StatamicImporter\Tests\Support\StatamicFixture;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Notification::fake();
    Role::findOrCreate('super_admin', 'web');
    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->site = Site::factory()->create();
    $this->layout = Layout::factory()->create();
    $this->blueprint = Blueprint::factory()->page()->create();
    $this->french = Language::factory()->create(['code' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français']);
    Translation::factory()->create([
        'translatable_type' => $this->site->getMorphClass(),
        'translatable_id' => $this->site->getKey(),
        'language_id' => $this->french->getKey(),
        'title' => 'Northwind (FR)',
    ]);
    $this->target = new ExternalPageImportTargetData(
        siteId: (int) $this->site->getKey(),
        layoutId: (int) $this->layout->getKey(),
        blueprintId: (int) $this->blueprint->getKey(),
        languageId: (int) $this->site->language_id,
    );
});

function importedStatamicPage(string $entryId, string $source = 'northwind'): Page
{
    return Page::query()->withoutGlobalScopes()
        ->where('meta->statamic->entry_id', $entryId)
        ->where('meta->imported->source_identity', 'like', 'statamic:' . $source . ':%')
        ->firstOrFail();
}

it('imports entries as pages with translations, addresses, source hierarchy and a rollback report', function (): void {
    $result = ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    expect($result->session->status)->toBe(ImportSessionStatus::Completed)
        ->and(data_get($result->summary, 'entities.pages'))->toBe(['created' => 7, 'updated' => 0, 'skipped' => 0, 'conflict' => 0])
        ->and(data_get($result->summary, 'entities.translations'))->toBe(['created' => 9, 'updated' => 0, 'skipped' => 0, 'conflict' => 0]);

    $about = importedStatamicPage('7f1a2b3c-about');
    $team = importedStatamicPage('9d4e5f6a-team');
    $french = $about->translations()->where('language_id', $this->french->getKey())->firstOrFail();

    expect(data_get($team->meta, 'statamic.parent_entry_id'))->toBe('7f1a2b3c-about')
        ->and($french->title)->toBe('À propos')
        ->and($about->translations()->where('language_id', $this->site->language_id)->firstOrFail()->content)->not->toContain('<script')
        ->and(PageUrl::query()->where('pageable_id', $team->getKey())->value('url'))->toBe('/about/team')
        ->and(PageUrl::query()->where('pageable_id', $about->getKey())->where('language_id', $this->french->getKey())->value('url'))->toBe('/a-propos')
        ->and(importedStatamicPage('3c2d1e0f-contact')->isDraftSentinel())->toBeTrue()
        ->and(data_get(importedStatamicPage('a1b2c3d4-hello')->meta, 'statamic.taxonomies'))->toBe(['tags' => ['laravel', 'cms']])
        ->and(ImportRollbackReport::query()->where('import_session_id', $result->session->getKey())->exists())->toBeTrue();
});

it('imports the same entries at the same addresses again after an undo, though their pages are in the bin', function (): void {
    $import = fn () => ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);
    $addresses = static fn (): array => PageUrl::query()->where('pageable_type', (new Page)->getMorphClass())->pluck('url')->sort()->values()->all();
    $first = $import();
    $before = $addresses();
    $this->admin->givePermissionTo(Permission::findOrCreate('import-session.rollback', 'web'));

    $undone = ExecuteImportRollbackAction::run(ImportRollbackReport::query()->where('import_session_id', $first->session->getKey())->sole(), actor: $this->admin);

    expect($undone->skipped)->toBe([])
        ->and($undone->pagesBinned)->toBe(7)
        ->and(Page::query()->withoutGlobalScopes()->onlyTrashed()->count())->toBe(7)
        ->and($addresses())->toBe([]);

    expect(data_get($import()->summary, 'entities.pages.created'))->toBe(7)
        ->and($before)->not->toBe([])
        ->and($addresses())->toBe($before);
});

it('leaves the words it added to an older page on an undo, and uses them when the same import runs again', function (): void {
    $folder = StatamicFixture::copy();
    $french = $folder . '/content/collections/pages/fr/about.md';
    $words = (string) file_get_contents($french);
    unlink($french);
    $import = fn () => ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);
    $import();
    file_put_contents($french, $words);
    $second = $import();
    $about = importedStatamicPage('7f1a2b3c-about');
    $added = static fn (): array => [$about->translations()->pluck('id')->sort()->values()->all(), PageUrl::query()->where('pageable_id', $about->getKey())->pluck('url')->sort()->values()->all()];
    $before = $added();
    $this->admin->givePermissionTo(Permission::findOrCreate('import-session.rollback', 'web'));

    $undone = ExecuteImportRollbackAction::run(ImportRollbackReport::query()->where('import_session_id', $second->session->getKey())->sole(), actor: $this->admin);

    // The page has room for one text in a language, so its French words cannot wait in the bin. Their address can.
    expect($undone->skipped)->toBe([])
        ->and($undone->stays)->toBe(['translation' => 1])
        ->and($added())->toBe([$before[0], ['/about']]);

    expect(data_get($import()->summary, 'entities.translations'))->toMatchArray(['created' => 0, 'conflict' => 0])
        ->and($added())->toBe($before);
});

it('imports the Statamic SEO title as the translation meta title and leaves entries without one empty', function (): void {
    ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    $languageId = $this->site->language_id;
    $translation = static fn (string $entryId): Translation => importedStatamicPage($entryId)->translations()->where('language_id', $languageId)->firstOrFail();

    expect($translation('7f1a2b3c-about')->meta_title)->toBe('About Northwind Studio, a small web studio in Leeds')
        ->and($translation('a1b2c3d4-hello')->meta_title)->toBe('Hello, world: why Northwind moved its studio site')
        ->and($translation('9d4e5f6a-team')->meta_title)->toBe('')
        ->and($translation('9d4e5f6a-team')->meta)->not->toHaveKey('title');
});

it('skips unchanged entries, updates changed ones and leaves pages edited in Capell alone on a rerun', function (): void {
    $site = StatamicFixture::copy();
    ExecuteStatamicImportAction::run($site, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    $rerun = ExecuteStatamicImportAction::run($site, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    expect(data_get($rerun->summary, 'entities.pages'))->toBe(['created' => 0, 'updated' => 0, 'skipped' => 7, 'conflict' => 0])
        ->and(data_get($rerun->summary, 'entities.translations'))->toBe(['created' => 0, 'updated' => 0, 'skipped' => 9, 'conflict' => 0])
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(7);

    $team = $site . '/content/collections/pages/default/team.md';
    file_put_contents($team, str_replace('title: Meet the team', 'title: Our team', (string) file_get_contents($team)));
    importedStatamicPage('a1b2c3d4-hello')->forceFill(['name' => 'Renamed in Capell'])->save();

    $changed = ExecuteStatamicImportAction::run($site, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    expect(data_get($changed->summary, 'entities.pages'))->toMatchArray(['updated' => 1, 'conflict' => 1])
        ->and(importedStatamicPage('9d4e5f6a-team')->name)->toBe('Our team')
        ->and(importedStatamicPage('a1b2c3d4-hello')->name)->toBe('Renamed in Capell');
});

it('never shows visitors a translation that is a draft on the old site', function (): void {
    // Bug caught: only the original's state counted, so an unpublished translation went live with its page.
    $folder = StatamicFixture::copy();
    $file = $folder . '/content/collections/pages/fr/about.md';
    file_put_contents($file, str_replace("slug: a-propos\n", "slug: a-propos\npublished: false\n", (string) file_get_contents($file)));
    $import = fn () => ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin, publish: true);

    $summary = $import()->summary;
    $about = importedStatamicPage('7f1a2b3c-about');
    $frenchWords = fn (): bool => $about->translations()->where('language_id', $this->french->getKey())->exists();

    expect($about->isDraftSentinel())->toBeFalse()
        ->and($frenchWords())->toBeFalse()
        ->and(PageUrl::query()->where('url', '/a-propos')->exists())->toBeFalse()
        ->and(json_encode(data_get($summary, 'warnings'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->toContain('pages/fr/about.md');

    // Published on the old site since: the next import brings it.
    file_put_contents($file, str_replace("published: false\n", '', (string) file_get_contents($file)));
    $import();

    expect($frenchWords())->toBeTrue();
});

it('brings pages in unpublished for somebody who may write on the site but not publish', function (): void {
    // Bug caught: the import never asked whether this person may publish, so their pages went live.
    foreach (['Create:Page', 'Update:Page', CapellPermission::PublishPage->name()] as $right) {
        Permission::findOrCreate($right, 'web');
    }

    $writer = Role::findOrCreate('writer', 'web');
    $writer->syncPermissions(['Create:Page', 'Update:Page']);

    $author = User::factory()->createOne();
    $author->assignRoleForSite($this->site, $writer);

    $folder = StatamicFixture::copy();
    $import = fn (User $person) => ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $person, publish: true);

    $warnings = json_encode(data_get($import($author)->summary, 'warnings'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect(importedStatamicPage('7f1a2b3c-about')->isDraftSentinel())->toBeTrue()
        ->and($warnings)->toContain((string) __('capell-statamic-importer::commands.import.waits_for_publisher'))
        ->and(auth()->user())->toBeNull();

    $writer->givePermissionTo(CapellPermission::PublishPage->name());
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    file_put_contents($folder . '/content/collections/pages/default/about.md', str_replace('title: ', 'title: New ', (string) file_get_contents($folder . '/content/collections/pages/default/about.md')));
    $import($author->fresh() ?? $author);

    expect(importedStatamicPage('7f1a2b3c-about')->isDraftSentinel())->toBeFalse();
});

it('brings new pages in as drafts, and leaves a page live that was published here', function (): void {
    // Bug caught: every page of the old site was public the moment the import ran, before anybody had looked at one.
    $folder = StatamicFixture::copy();
    $import = fn () => ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);
    $import();
    $about = importedStatamicPage('7f1a2b3c-about');
    expect($about->isDraftSentinel())->toBeTrue();

    $about->forceFill(['visible_from' => now()->subDay()])->save();
    file_put_contents($folder . '/content/collections/pages/default/about.md', str_replace('title: ', 'title: New ', (string) file_get_contents($folder . '/content/collections/pages/default/about.md')));
    $import();

    expect(importedStatamicPage('7f1a2b3c-about')->isDraftSentinel())->toBeFalse();
});

it('refuses an actor who cannot use the target site', function (): void {
    $outsider = User::factory()->create();

    expect(fn () => ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $outsider))
        ->toThrow(AuthorizationException::class)
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(ImportSession::query()->count())->toBe(0);
});

it('imports the page without an address when another page already holds it', function (): void {
    $existing = Page::factory()->create(['site_id' => $this->site->getKey()]);
    PageUrl::query()->create([
        'url' => '/contact',
        'site_id' => $this->site->getKey(),
        'language_id' => $this->site->language_id,
        'pageable_type' => $existing->getMorphClass(),
        'pageable_id' => $existing->getKey(),
        'status' => true,
    ]);

    $result = ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    expect(implode("\n", array_filter((array) data_get($result->summary, 'warnings'), is_string(...))))->toContain('/contact')
        ->and(PageUrl::query()->where('pageable_id', importedStatamicPage('3c2d1e0f-contact')->getKey())->exists())->toBeFalse();
});

it('writes nothing on a dry run and imports through the command with --execute', function (): void {
    expect(Artisan::call('statamic-importer:import', ['path' => StatamicFixture::path()]))->toBe(0)
        ->and(Artisan::output())->toContain('Dry run')
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(ImportSession::query()->count())->toBe(0);

    expect(Artisan::call('statamic-importer:import', [
        'path' => StatamicFixture::path(),
        '--execute' => true,
        '--source' => 'northwind',
        '--site' => (string) $this->site->getKey(),
        '--layout' => (string) $this->layout->getKey(),
        '--blueprint' => (string) $this->blueprint->getKey(),
        '--language' => (string) $this->site->language_id,
        '--actor-id' => (string) $this->admin->getKey(),
        '--json' => true,
    ]))->toBe(0);

    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($output, 'entities.pages.created'))->toBe(7)
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(7);
});

it('requires the target options and an import user with --execute', function (): void {
    expect(Artisan::call('statamic-importer:import', ['path' => StatamicFixture::path(), '--execute' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('--site');
});

it('keeps two Statamic sources that reuse entry ids apart', function (): void {
    ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);
    $other = StatamicFixture::copy();
    $home = $other . '/content/collections/pages/default/home.md';
    file_put_contents($home, str_replace('title: Home', 'title: Other studio home', (string) file_get_contents($home)));

    $second = ExecuteStatamicImportAction::run($other, StatamicSourceIdentity::fromHandle('other-studio'), $this->target, [], $this->admin);

    expect(data_get($second->summary, 'entities.pages'))->toMatchArray(['created' => 7, 'updated' => 0])
        ->and(importedStatamicPage('5b8c9d2e-home')->name)->toBe('Home')
        ->and(importedStatamicPage('5b8c9d2e-home', 'other-studio')->name)->toBe('Other studio home')
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(14);
});

it('skips a Statamic site whose locale matches a language another site already uses', function (): void {
    $site = StatamicFixture::copy();
    file_put_contents($site . '/resources/sites.yaml', "default:\n  name: UK\n  locale: en_GB\nus:\n  name: US\n  locale: en_US\n");
    mkdir($site . '/content/collections/pages/us');
    file_put_contents($site . '/content/collections/pages/us/home.md', "---\nid: us-home\norigin: 5b8c9d2e-home\ntitle: Home (US)\n---\nHello.\n");
    Language::query()->whereKey($this->site->language_id)->update(['code' => 'en']);

    $result = ExecuteStatamicImportAction::run($site, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin);

    expect($result->session->status)->toBe(ImportSessionStatus::Completed)
        ->and(implode("\n", array_filter((array) data_get($result->summary, 'warnings'), is_string(...))))->toContain('"us"')
        ->and(importedStatamicPage('5b8c9d2e-home')->translations()->count())->toBe(1);
});

it('refuses two Statamic sites mapped explicitly to one language', function (): void {
    expect(fn () => ExecuteStatamicImportAction::run(StatamicFixture::path(), StatamicSourceIdentity::fromHandle('northwind'), $this->target, ['fr' => (int) $this->site->language_id], $this->admin))
        ->toThrow(ImportRefusedException::class, 'same Capell language')
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('requires a source name with --execute and an authorised actor for a dry run against a site', function (): void {
    expect(Artisan::call('statamic-importer:import', [
        'path' => StatamicFixture::path(),
        '--execute' => true,
        '--site' => (string) $this->site->getKey(),
        '--layout' => (string) $this->layout->getKey(),
        '--blueprint' => (string) $this->blueprint->getKey(),
        '--language' => (string) $this->site->language_id,
        '--actor-id' => (string) $this->admin->getKey(),
    ]))->toBe(1)
        ->and(Artisan::output())->toContain('--source');

    $outsider = User::factory()->create();

    expect(Artisan::call('statamic-importer:import', [
        'path' => StatamicFixture::path(),
        '--site' => (string) $this->site->getKey(),
        '--source' => 'northwind',
        '--actor-id' => (string) $outsider->getKey(),
    ]))->toBe(1);
});

it('keeps entries hidden that visitors of the old site could not open', function (string $how): void {
    $folder = StatamicFixture::copy();
    if ($how === 'protect') {
        $file = $folder . '/content/collections/pages/default/about.md';
        file_put_contents($file, preg_replace('/\A---\n/', "---\nprotect: password\n", (string) file_get_contents($file)));
        $id = '7f1a2b3c-about';
    } else {
        file_put_contents($folder . '/content/collections/blog.yaml', "\ndate_behavior:\n  past: private\n  future: public\n", FILE_APPEND);
        preg_match('/^id: (.+)$/m', (string) file_get_contents($folder . '/content/collections/blog/2024-03-01.hello-world.md'), $m);
        $id = trim($m[1] ?? '', " '\"");
    }

    ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin, publish: true);
    expect(importedStatamicPage($id)->isDraftSentinel())->toBeTrue();
})->with(['protect', 'past private']);

it('keeps every entry a draft when the whole old site was protected', function (string $default, bool $hidden): void {
    // Outcome: entries behind a site-wide password went live for everybody.
    $folder = StatamicFixture::copy();
    @mkdir($folder . '/config/statamic', 0o777, true);
    file_put_contents($folder . '/config/statamic/protect.php', "<?php\n\nreturn [\n    // 'default' => 'logged_in',\n    'default' => " . $default . ",\n    'schemes' => ['password' => ['driver' => 'password']],\n];\n");

    $result = ExecuteStatamicImportAction::run($folder, StatamicSourceIdentity::fromHandle('northwind'), $this->target, [], $this->admin, publish: true);

    expect(importedStatamicPage('7f1a2b3c-about')->isDraftSentinel())->toBe($hidden)
        ->and(str_contains(json_encode($result->summary['warnings'], JSON_THROW_ON_ERROR), 'behind a password'))->toBe($hidden);
})->with([["'password'", true], ["env('PROTECT')", true], ['null', false]]);
