<?php

// LaraKube Cloud validates releases with this package, so it must stay free of
// LaraKube CLI and Laravel code (ADR 0054).
arch('the app-schema package uses no LaraKube CLI code')
    ->expect('LaraKube\AppSchema')
    ->not->toUse('App');

arch('the app-schema package uses no Laravel code')
    ->expect('LaraKube\AppSchema')
    ->not->toUse('Illuminate');

it('requires only PHP and symfony/yaml', function (): void {
    $manifest = json_decode((string) file_get_contents(base_path('packages/app-schema/composer.json')), true);

    expect(array_keys($manifest['require']))->toBe(['php', 'symfony/yaml']);
});
