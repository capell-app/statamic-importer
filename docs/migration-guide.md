# Migrating a Statamic site

See [what the importer maps](what-it-maps.md) for the field-by-field mapping and its limits.

## 1. Get a copy of the site

Clone the Statamic repository, or copy the site root, onto the machine that runs Capell. The importer reads `content`, `resources` and `users` from that directory. It never runs `git`, Composer or PHP from the source.

## 2. Run a dry run

```bash
php artisan statamic-importer:import /path/to/statamic-site
```

Nothing is written. The table counts sites, entries, pages, drafts and entries with an address, then lists the risks to check, the entries that cannot be imported and any files skipped for safety. Add `--site=<id> --source=<name> --actor-id=<id>` to see how many entries this source already imported into that site. The actor must be able to use the site.

Add `--json` for the full report, including every unmapped field, template and Bard set. The report holds counts, handles and source-relative file names only: no entry content, user data or paths outside the source.

## 3. Ask for a free migration review (optional)

Save the JSON report and request a free migration review on capell.app. The report is what the review works from: the counts, the unmapped fields and templates, and the risk list.

## 4. Prepare the target site

Create the Capell site, a layout and a page blueprint for imported pages. Enable every language you want to import. The first Statamic site imports into `--language`; other sites match a Capell language whose code equals the start of their Statamic locale (`fr_FR` matches `fr`), or are mapped explicitly with `--site-language=fr=2`. A Statamic site with no matching language is skipped.

## 5. Import

```bash
php artisan statamic-importer:import /path/to/statamic-site --execute --source=northwind \
    --site=1 --layout=1 --blueprint=1 --language=1 --actor-id=1
```

New pages arrive as drafts, so you can look at them first and publish them in the page list. Add `--publish-from-source-status` to put the entries that were published in Statamic live at once; the actor needs the right to publish. A page that is here from an earlier run stays live or a draft as it is.

`--source` names this Statamic site; reuse the same name on every run so reruns update the same pages, and give a different site a different name so the two never overwrite each other. The actor must be able to use the target site. The result table shows pages, translations and addresses created, updated, skipped and left alone. An address already used by another page is not taken; the page is imported without one and a warning names it.

## 6. Refresh search

Imported translations are saved without model events, so that every page address is recorded for rollback. If a search package is installed, rebuild its index after the import.

## 7. Rerun after changes

Run the same command again after editing the Statamic source. Unchanged entries are skipped, changed entries are updated and pages edited in Capell since the last run are left alone.

## 8. Roll back

Each run that changes something writes a rollback report to its Migration Assistant session. To undo that run, follow [how to undo an import](../../migration-assistant/docs/admin-guide.md#how-to-undo-an-import). Pages go to the bin. Words that a run added to an older page stay, and the same import uses them again.

## 9. Rebuild what did not come across

Use the report's unmapped lists to rebuild templates as layouts and widgets, upload assets to the media library, recreate navigation menus and create tags from the taxonomy terms kept in each page's source details.
