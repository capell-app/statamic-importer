# Statamic Importer reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/statamic-importer`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Statamic Importer is an **Available** Capell package in the **Capell Operations** product group. It ships as `capell-app/statamic-importer` and extends these surfaces: console.

- Status: Available
- Tier: free
- Bundle: operations
- Composer package: `capell-app/statamic-importer`
- Namespace: `Capell\StatamicImporter`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\StatamicImporter\Providers\StatamicImporterServiceProvider`

### Config files

- `packages/statamic-importer/config/statamic-importer.php`

### Actions

- `BuildStatamicImportReportAction`
- `ExecuteStatamicImportAction`
- `ReadStatamicSiteAction`

### Data objects

- `StatamicEntryData`
- `StatamicImportResultData`
- `StatamicSourceData`

### Command signatures

- `statamic-importer:import`

### Console command classes

- `ImportStatamicSiteCommand`

### Manifest contributions

- `console-command: Capell\StatamicImporter\Manifest\StatamicImporterConsoleCommandContribution`

### Health checks

- `Capell\StatamicImporter\Health\StatamicImporterHealthCheck`


## Data Model

This package has no schema impact. It extends Capell through `console-command` contributions instead of declaring package-owned tables.

<!-- prettier-ignore-end -->
