<?php

declare(strict_types=1);

use Capell\StatamicImporter\Tests\StatamicImporterTestCase;

pest()->extend(StatamicImporterTestCase::class)->group('statamic-importer')->in('.');
