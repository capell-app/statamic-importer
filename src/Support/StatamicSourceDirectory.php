<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Support;

use Capell\StatamicImporter\Exceptions\StatamicSourceRefusedException;
use FilesystemIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Read-only, confined access to a Statamic site checkout.
 *
 * Every path is resolved against the real source root: symbolic links are never
 * followed, nothing outside the root is opened, files over the size cap are refused
 * and nothing in the source is executed. PHP configuration and Antlers or Blade
 * templates are only ever counted by name.
 */
final class StatamicSourceDirectory
{
    private readonly string $root;

    /** @var list<string> */
    private array $refusals = [];

    public function __construct(
        string $path,
        private readonly int $maxFileBytes,
        private readonly int $maxFiles,
        private readonly int $maxDepth,
        private readonly int $maxTotalBytes = PHP_INT_MAX,
    ) {
        $real = realpath($path);

        if ($real === false || ! is_dir($real)) {
            throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.path_missing'));
        }

        $this->root = rtrim($real, DIRECTORY_SEPARATOR);

        if (! is_dir($this->root . '/content/collections')) {
            throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.not_statamic'));
        }

        $this->assertWithinFileBudget();
    }

    public static function fromConfig(string $path): self
    {
        return new self(
            $path,
            self::positiveConfig('statamic-importer.limits.max_file_bytes', 2 * 1024 * 1024),
            self::positiveConfig('statamic-importer.limits.max_files', 50000),
            self::positiveConfig('statamic-importer.limits.max_depth', 12),
            self::positiveConfig('statamic-importer.limits.max_total_bytes', 512 * 1024 * 1024),
        );
    }

    /**
     * Files and directories that were skipped for safety, as root-relative paths with a reason.
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        return array_values(array_unique($this->refusals));
    }

    public function exists(string $relative): bool
    {
        return $this->resolve($relative) !== null;
    }

    public function isDirectory(string $relative): bool
    {
        $resolved = $this->resolve($relative);

        return $resolved !== null && is_dir($resolved);
    }

    /**
     * Regular files directly inside a directory, sorted, with the given extensions.
     *
     * @param  list<string>  $extensions
     * @return list<string> root-relative paths
     */
    public function files(string $relativeDirectory, array $extensions): array
    {
        return array_values(array_filter(
            $this->children($relativeDirectory),
            fn (string $child): bool => $this->isRegularFile($child) && $this->hasExtension($child, $extensions),
        ));
    }

    /** @return list<string> root-relative directory paths */
    public function directories(string $relativeDirectory): array
    {
        return array_values(array_filter(
            $this->children($relativeDirectory),
            fn (string $child): bool => $this->isDirectory($child),
        ));
    }

    /**
     * Every regular file below a directory whose name ends with one of the suffixes.
     * Names only: the files are never opened.
     *
     * @param  list<string>  $suffixes
     * @return list<string>
     */
    public function findBySuffix(string $relativeDirectory, array $suffixes, int $depth = 0): array
    {
        if ($depth > $this->maxDepth) {
            $this->refusals[] = $relativeDirectory . ': deeper than the directory depth limit';

            return [];
        }

        $found = [];

        foreach ($this->children($relativeDirectory) as $child) {
            if ($this->isDirectory($child)) {
                array_push($found, ...$this->findBySuffix($child, $suffixes, $depth + 1));

                continue;
            }

            if ($this->isRegularFile($child) && $this->hasSuffix($child, $suffixes)) {
                $found[] = $child;
            }
        }

        return $found;
    }

    /**
     * Size of every regular file below a directory, without opening any of them.
     *
     * @return array{files: int, bytes: int}
     */
    public function measure(string $relativeDirectory, int $depth = 0): array
    {
        $files = 0;
        $bytes = 0;

        if ($depth > $this->maxDepth) {
            return ['files' => 0, 'bytes' => 0];
        }

        foreach ($this->children($relativeDirectory) as $child) {
            if ($this->isDirectory($child)) {
                $nested = $this->measure($child, $depth + 1);
                $files += $nested['files'];
                $bytes += $nested['bytes'];

                continue;
            }

            $resolved = $this->resolve($child);

            if ($resolved !== null && is_file($resolved)) {
                $files++;
                $bytes += (int) filesize($resolved);
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** The file's text, or null when it is missing, unsafe or over the size cap (the reason is recorded). */
    public function read(string $relative): ?string
    {
        $resolved = $this->resolve($relative);

        if ($resolved === null || ! is_file($resolved)) {
            return null;
        }

        $size = filesize($resolved);

        if ($size === false || $size > $this->maxFileBytes) {
            $this->refusals[] = $relative . ': larger than the per-file size limit';

            return null;
        }

        // capell-security-scan: local-stream resolved and confined to the source root above
        $contents = file_get_contents($resolved);

        if ($contents === false) {
            $this->refusals[] = $relative . ': could not be read';

            return null;
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $this->refusals[] = $relative . ': not UTF-8 text';

            return null;
        }

        return $contents;
    }

    /**
     * Parse a YAML file. Objects, PHP constants, custom tags and aliases are refused by the parser flags.
     *
     * @return array<array-key, mixed>|null
     */
    public function yaml(string $relative): ?array
    {
        $contents = $this->read($relative);

        if ($contents === null) {
            return null;
        }

        return $this->parseYaml($contents, $relative);
    }

    /** @return array<array-key, mixed>|null */
    public function parseYaml(string $yaml, string $relative): ?array
    {
        if (trim($yaml) === '') {
            return [];
        }

        try {
            $parsed = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException) {
            $this->refusals[] = $relative . ': not valid YAML';

            return null;
        }

        if (! is_array($parsed)) {
            $this->refusals[] = $relative . ': YAML is not a mapping';

            return null;
        }

        return $parsed;
    }

    public function noteRefusal(string $relative, string $reason): void
    {
        $this->refusals[] = $relative . ': ' . $reason;
    }

    private static function positiveConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    /** @return list<string> */
    private function children(string $relativeDirectory): array
    {
        $resolved = $this->resolve($relativeDirectory);

        if ($resolved === null || ! is_dir($resolved)) {
            return [];
        }

        $children = [];

        /** @var SplFileInfo $item */
        foreach (new FilesystemIterator($resolved, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO) as $item) {
            $name = $item->getFilename();

            if (str_starts_with($name, '.')) {
                continue;
            }

            $child = ltrim($relativeDirectory . '/' . $name, '/');

            if ($item->isLink()) {
                $this->refusals[] = $child . ': symbolic link not followed';

                continue;
            }

            $children[] = $child;
        }

        sort($children, SORT_STRING);

        return $children;
    }

    /** Absolute path for a root-relative path, or null when it escapes the root or crosses a link. */
    private function resolve(string $relative): ?string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');

        if ($relative === '') {
            return $this->root;
        }

        $current = $this->root;

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                $this->refusals[] = $relative . ': path is not inside the source';

                return null;
            }

            $current .= '/' . $segment;

            if (is_link($current)) {
                $this->refusals[] = $relative . ': symbolic link not followed';

                return null;
            }

            if (! file_exists($current)) {
                return null;
            }
        }

        $real = realpath($current);

        if ($real === false || ($real !== $this->root && ! str_starts_with($real, $this->root . '/'))) {
            $this->refusals[] = $relative . ': path is not inside the source';

            return null;
        }

        return $real;
    }

    private function isRegularFile(string $relative): bool
    {
        $resolved = $this->resolve($relative);

        return $resolved !== null && is_file($resolved);
    }

    /** @param list<string> $extensions */
    private function hasExtension(string $relative, array $extensions): bool
    {
        return in_array(mb_strtolower(pathinfo($relative, PATHINFO_EXTENSION)), $extensions, true);
    }

    /** @param list<string> $suffixes */
    private function hasSuffix(string $relative, array $suffixes): bool
    {
        foreach ($suffixes as $suffix) {
            if (str_ends_with(mb_strtolower($relative), $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function assertWithinFileBudget(): void
    {
        $count = 0;
        $bytes = 0;

        foreach (['content', 'resources', 'users'] as $directory) {
            $measured = $this->measure($directory);
            $count += $measured['files'];
            $bytes += $measured['bytes'];

            if ($count > $this->maxFiles) {
                throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.too_many_files', [
                    'limit' => $this->maxFiles,
                ]));
            }

            if ($bytes > $this->maxTotalBytes) {
                throw new StatamicSourceRefusedException((string) __('capell-statamic-importer::commands.import.too_many_bytes', [
                    'limit' => $this->maxTotalBytes,
                ]));
            }
        }
    }
}
