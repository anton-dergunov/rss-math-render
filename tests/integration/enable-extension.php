<?php

declare(strict_types=1);

require '/var/www/FreshRSS/cli/_cli.php';

cliInitUser('anton');
$configuration = FreshRSS_Context::userConf();
$enabled = $configuration->extensions_enabled;
$enabled['Math Render'] = true;
$configuration->extensions_enabled = $enabled;
$configuration->save();

fwrite(STDOUT, "Math Render extension enabled for anton.\n");

