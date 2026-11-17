<?php

declare(strict_types=1);

return [
    'importer' => [
        'label' => 'Statamic Importer: import command ready',
        'passed' => 'The import command is registered and its safety limits are valid.',
        'failed' => 'The import command is not registered, or one of its safety limits is not a positive whole number.',
        'remediation' => 'Load the Statamic Importer service provider and check the limits in config/statamic-importer.php and the CAPELL_STATAMIC_IMPORTER_* environment variables.',
    ],
];
