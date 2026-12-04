<?php

use App\Traits\ReadsEnvSources;

function readsEnvSourcesParser(): object
{
    return new class
    {
        use ReadsEnvSources;

        /** @return array<string, string> */
        public function parse(string $content): array
        {
            return $this->parseDotenvVars($content);
        }
    };
}

test('a .env is read the way Laravel reads it: ${VAR} references expand, single quotes stay literal', function (): void {
    $vars = readsEnvSourcesParser()->parse(<<<'ENV'
        # comment
        APP_NAME="LaraKube Cloud"
        MAIL_FROM_NAME="${APP_NAME}"
        VITE_APP_NAME="${APP_NAME}"
        GREETING="Hello from ${APP_NAME}"
        LITERAL='${APP_NAME}'
        UNQUOTED=${APP_NAME}
        EMPTY=
        ENV);

    expect($vars['MAIL_FROM_NAME'])->toBe('LaraKube Cloud')
        ->and($vars['VITE_APP_NAME'])->toBe('LaraKube Cloud')
        ->and($vars['GREETING'])->toBe('Hello from LaraKube Cloud')
        ->and($vars['LITERAL'])->toBe('${APP_NAME}')
        ->and($vars['UNQUOTED'])->toBe('LaraKube Cloud')
        ->and($vars['EMPTY'])->toBe('');
});

test('references resolve only from the file, never from this machine\'s environment', function (): void {
    putenv('READS_ENV_SOURCES_HOST_ONLY=leaked');

    $vars = readsEnvSourcesParser()->parse("A=\"x-\${READS_ENV_SOURCES_HOST_ONLY}\"\n");

    putenv('READS_ENV_SOURCES_HOST_ONLY');
    // Left as written, as Laravel's reader does with an unknown reference: never the host's value.
    expect($vars['A'])->toBe('x-${READS_ENV_SOURCES_HOST_ONLY}')->not->toContain('leaked');
});

test('a file Laravel would reject is still read line by line, with the same expansion', function (): void {
    $vars = readsEnvSourcesParser()->parse("APP_NAME=\"My App\"\nBROKEN=two words here\nFROM=\"\${APP_NAME}\"\nRAW='\${APP_NAME}'\n");

    expect($vars['BROKEN'])->toBe('two words here')
        ->and($vars['FROM'])->toBe('My App')
        ->and($vars['RAW'])->toBe('${APP_NAME}');
});
