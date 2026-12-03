<?php

use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->projectDir = sys_get_temp_dir().'/larakube-up-env-'.uniqid();
    File::makeDirectory($this->projectDir, 0755, true);
    File::put($this->projectDir.'/.larakube.json', json_encode(['name' => 'demo', 'framework' => 'laravel', 'environments' => ['local' => [], 'staging' => []]]));
    $this->previousCwd = getcwd();
    chdir($this->projectDir);
});

afterEach(function (): void {
    chdir($this->previousCwd);
    File::deleteDirectory($this->projectDir);
});

test('up refuses a non-local environment instead of applying it to the local cluster', function (): void {
    $this->artisan('up', ['environment' => 'staging', '--no-interaction' => true])
        ->expectsOutputToContain('larakube cloud:deploy staging')
        ->assertFailed();
});
