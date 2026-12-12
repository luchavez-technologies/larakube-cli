<?php

use LaraKube\AppSchema\ExpressionEvaluator;

test('evaluates conjunctive input and cluster expressions', function (): void {
    $evaluator = new ExpressionEvaluator;

    expect($evaluator->evaluate("inputs.db == 'postgres' && !inputs.no_plex", [
        'db' => 'postgres',
        'no_plex' => false,
    ]))->toBeTrue()
        ->and($evaluator->evaluate("inputs.db == 'postgres' && !inputs.no_plex", [
            'db' => 'postgres',
            'no_plex' => true,
        ]))->toBeFalse()
        ->and($evaluator->evaluate("inputs.db != 'sqlite' && cluster.has_s3", [
            'db' => 'postgres',
        ], [
            'has_s3' => true,
        ]))->toBeTrue()
        ->and($evaluator->evaluate('inputs.workers == 2 && inputs.enabled == true', [
            'workers' => '2',
            'enabled' => true,
        ]))->toBeTrue();
});

test('rejects disallowed syntax, functions, OR operators, and unknown roots', function (string $bad): void {
    $evaluator = new ExpressionEvaluator;

    expect(fn () => $evaluator->validate($bad))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => ['   '],
    'logical or' => ["inputs.a == 'x' || inputs.b == 'y'"],
    'function call' => ["system('id')"],
    'unknown root' => ["env.FOO == 'bar'"],
    'parentheses' => ["(inputs.db == 'postgres')"],
    'unterminated string' => ["inputs.db == 'postgres"],
    'trailing and' => ['inputs.a && '],
]);
