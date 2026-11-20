<?php

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in([__DIR__.'/src', __DIR__.'/migrations', __DIR__.'/tests'])
    ->append([__DIR__.'/public/index.php', __DIR__.'/rector.php', __FILE__]);

return new Config()
    ->setRules([
        '@Symfony' => true,
        '@PHP8x5Migration' => true,
    ])
    ->setCacheFile(__DIR__.'/var/php-cs-fixer.cache')
    ->setFinder($finder);
