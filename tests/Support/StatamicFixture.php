<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class StatamicFixture
{
    public static function path(): string
    {
        return dirname(__DIR__) . '/Fixtures/statamic-site';
    }

    /** A disposable copy of the fixture site that a test may change. */
    public static function copy(): string
    {
        $target = sys_get_temp_dir() . '/capell-statamic-' . bin2hex(random_bytes(6));
        $source = self::path();
        mkdir($target, 0o777, true);

        /** @var SplFileInfo $item */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
            $destination = $target . substr($item->getPathname(), strlen($source));

            if ($item->isDir()) {
                if (! is_dir($destination)) {
                    mkdir($destination, 0o777, true);
                }

                continue;
            }

            copy($item->getPathname(), $destination);
        }

        return $target;
    }
}
