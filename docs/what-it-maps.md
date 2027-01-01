# What the Statamic Importer maps

## What it does for you

Statamic Importer reads a Statamic site's flat files and turns its collection entries into Capell pages through Migration Assistant. Start with a dry run that writes nothing, read the report of what will and will not come across, then run the import into a site you are allowed to edit.

## What it reads

- **Sites** from `resources/sites.yaml`. A site without that file is treated as one site. `config/statamic/sites.php` is never run; map extra sites with `--site-language`.
- **Collections** from `content/collections/*.yaml` and their entries as Markdown with YAML front matter or as YAML files, including per-site folders and dated file names.
- **Structure** from `content/trees/collections`, which gives each page its address path, order and, for a collection with a root page, the home page.
- **Blueprints and fieldsets** from `resources/blueprints` and `resources/fieldsets`, to list field types with no Capell home.
- **Taxonomies, navigation, assets, users and templates**, counted for the report.

## What it maps

| Statamic                                                          | Capell                                                                                           |
| ----------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| Entry (original)                                                  | Page in the target site, with the target layout and blueprint                                    |
| Entry localisation (`origin`)                                     | Translation of that page in the mapped language                                                  |
| `title`, Markdown or Bard `content`                               | Translation title and sanitised HTML content                                                     |
| Link to another entry (`statamic://entry::…`)                     | Link to the imported page, in the same language                                                  |
| `slug` and collection `route`                                     | Page address per language (`{slug}`, `{parent_uri}`, `{year}`, `{month}`, `{day}`)               |
| `meta_description`, `seo_description`, `description` or `excerpt` | Translation description                                                                          |
| `meta_title` or `seo_title`                                       | Translation SEO title                                                                            |
| `published`                                                       | Every new page is a draft. With `--publish-from-source-status` published entries go live at once |
| `published: false`                                                | Draft page. A translation that is unpublished while its page is public is left out               |
| `date` or dated file name                                         | Publish date                                                                                     |
| Structure tree                                                    | Address path (`{parent_uri}`), plus parent and order kept in the page source details             |
| Taxonomy terms on the entry                                       | Kept in the page's source details                                                                |

## What it does not map

- Antlers and Blade templates are never run or converted; the report lists them.
- Bard sets, replicator, grid, asset, user and entry relationship fields are listed as unmapped.
- Asset files, navigation menus and taxonomy terms are counted, not imported.
- Users are counted and never read; editors are invited in Capell.
- The page tree is not rebuilt. Capell's page tree is a nested set, and rerun detection compares the whole page row, so writing parents would mark every ancestor as edited on the next run. Arrange the tree in Capell after importing.

## Reruns and rollback

Every page, translation and address is recorded against its Statamic source key. A second run skips unchanged entries, updates changed ones and leaves alone anything edited in Capell since the last run, reporting it as left alone. Each run that changes something writes a Migration Assistant rollback report in the same transaction.

## Safety

The importer only reads inside the source directory. It never follows symbolic links, refuses files over `statamic-importer.limits.max_file_bytes`, refuses sources with more than `max_files` files or `max_entries` entries, and refuses YAML that tries to create PHP objects. Markdown HTML is escaped, links are limited to `http`, `https` and `mailto`, and every body passes an allow-list sanitiser. The actor's access to the target site is checked when the import runs.

See the [migration guide](migration-guide.md) for the full run.
