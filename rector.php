<?php

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/migrations',
        __DIR__.'/tests',
        __DIR__.'/public/index.php',
    ])
    ->withPhpSets(php85: true)
    ->withComposerBased(symfony: true);
