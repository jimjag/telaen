<?php

$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__.'/include', __DIR__.'/public_html', __DIR__.'/telaen', __DIR__.'/tests'])
    ->exclude('inc/vendor')        // third-party editors
    ->notName('configv2.php');     // the local configuration

return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS3x0' => true,
        'array_syntax' => ['syntax' => 'short'],
        'list_syntax' => ['syntax' => 'short'],
        // where Telaen differs from PER-CS
        'concat_space' => ['spacing' => 'none'],
        'function_declaration' => ['closure_fn_spacing' => 'one'],
        'method_argument_space' => ['on_multiline' => 'ignore'],
        'trailing_comma_in_multiline' => ['elements' => ['arrays']],
        'no_break_comment' => false,          // it would claim every fall-through is meant
    ])
    ->setFinder($finder);
