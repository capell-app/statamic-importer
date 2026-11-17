<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Support;

use Capell\StatamicImporter\Exceptions\StatamicSourceRefusedException;

/**
 * Names the Statamic checkout an import came from.
 *
 * Statamic entry ids are only unique within one site (the starter kit's home page is
 * `id: home`), so every source key is prefixed with the operator's source handle and
 * the session carries a 64-character identity that Migration Assistant checks on every
 * update. Two different sources can then never update each other's pages.
 */
final readonly class StatamicSourceIdentity
{
    public const string SOURCE_ENVIRONMENT = 'statamic-files';

    private function __construct(public string $handle) {}

    public static function fromHandle(string $handle): self
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $handle) !== 1) {
            throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.source_invalid'));
        }

        return new self(mb_strtolower($handle));
    }

    /** 64-character identity stored with the session and every source-key mapping. */
    public function identity(): string
    {
        return hash('sha256', self::SOURCE_ENVIRONMENT . ':' . $this->handle);
    }

    /** Source key for one record of this source. */
    public function key(string $localKey): string
    {
        return $this->handle . ':' . $localKey;
    }
}
