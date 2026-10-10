<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude('var')
    // Rewritten by Flex, AssetMapper and Symfony: any change there would be lost
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
        'importmap.php',
        'assets/vendor/installed.php',
    ])
    // Launchers without a .php extension, changed only by a reviewed recipes:update
    ->append([
        __DIR__.'/bin/console',
        __DIR__.'/bin/phpunit',
    ])
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'declare_strict_types' => true,
    ])
    ->setFinder($finder)
;
