<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Data;

use Capell\MigrationAssistant\Models\ImportSession;

final readonly class StatamicImportResultData
{
    /** @param array<string, mixed> $summary */
    public function __construct(
        public ImportSession $session,
        public array $summary,
    ) {}
}
