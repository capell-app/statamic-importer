<?php

declare(strict_types=1);

return [
    'importer' => [
        'label' => 'Statamic Importer: Import-Befehl bereit',
        'passed' => 'Der Import-Befehl ist registriert und seine Sicherheitsgrenzen sind gültig.',
        'failed' => 'Der Import-Befehl ist nicht registriert, oder eine seiner Sicherheitsgrenzen ist keine positive ganze Zahl.',
        'remediation' => 'Laden Sie den Service Provider des Statamic Importers und prüfen Sie die Grenzwerte in config/statamic-importer.php sowie die Umgebungsvariablen CAPELL_STATAMIC_IMPORTER_*.',
    ],
];
