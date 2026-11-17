<?php

declare(strict_types=1);

return [
    'limits' => [
        // A single entry, blueprint or tree file larger than this is refused and reported.
        'max_file_bytes' => (int) env('CAPELL_STATAMIC_IMPORTER_MAX_FILE_BYTES', 2 * 1024 * 1024),
        // A source with more files than this is refused before anything is parsed.
        'max_files' => (int) env('CAPELL_STATAMIC_IMPORTER_MAX_FILES', 50000),
        // Total size of content, resources and users; a larger source is refused before anything is parsed.
        'max_total_bytes' => (int) env('CAPELL_STATAMIC_IMPORTER_MAX_TOTAL_BYTES', 512 * 1024 * 1024),
        // Entry files parsed in one run, across every collection and site.
        'max_entries' => (int) env('CAPELL_STATAMIC_IMPORTER_MAX_ENTRIES', 20000),
        // Directory depth below the source root that the inventory walks.
        'max_depth' => 12,
    ],
];
