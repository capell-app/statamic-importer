<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Data;

/**
 * Everything read from a Statamic site: the importable entries and the inventory
 * an operator (or a migration review) needs to judge what will not come across.
 */
final readonly class StatamicSourceData
{
    /**
     * @param  array<string, array{name: string, locale: string}>  $sites
     * @param  list<StatamicEntryData>  $entries  ordered so parents come before children
     * @param  array<string, mixed>  $inventory
     * @param  array{fields: list<string>, templates: list<string>, bard: list<string>, blueprint_fields: list<string>, navigation: list<string>}  $unmapped
     * @param  list<string>  $risks
     * @param  list<string>  $refusals
     * @param  list<string>  $errors  entries that cannot be imported, with the reason
     */
    public function __construct(
        public string $checksum,
        public array $sites,
        public string $defaultSite,
        public array $entries,
        public array $inventory,
        public array $unmapped,
        public array $risks,
        public array $refusals,
        public array $errors,
    ) {}
}
