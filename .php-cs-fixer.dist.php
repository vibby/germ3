<?php

// Code style: Symfony's rules. Check with "vendor/bin/php-cs-fixer check --diff",
// fix with "vendor/bin/php-cs-fixer fix". The CI runs the check.
$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'e2e', 'node_modules', 'public'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRules([
        '@Symfony' => true,
    ])
    ->setFinder($finder)
    ->setParallelConfig(PhpCsFixer\Runner\Parallel\ParallelConfigFactory::detect())
;
