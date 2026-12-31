<?php

use App\Apps\PartLimits;

test('sizes are saved in one form however they are written', function (): void {
    expect(PartLimits::memory('1.5Gi'))->toBe('1536Mi')
        ->and(PartLimits::memory('1536'))->toBe('1536Mi')
        ->and(PartLimits::cpu('1.5'))->toBe('1500m')
        ->and(PartLimits::cpu('250m'))->toBe('250m');
});

test('an unreadable or tiny size is refused', function (Closure $read): void {
    expect($read)->toThrow(InvalidArgumentException::class);
})->with([
    fn () => PartLimits::memory('lots'),
    fn () => PartLimits::memory('8Mi'),
    fn () => PartLimits::cpu('fast'),
    fn () => PartLimits::cpu('1m'),
]);

test('a saved limit for a part that is gone changes nothing', function (): void {
    $documents = [['kind' => 'Deployment', 'metadata' => ['name' => 'blog-a-com'], 'spec' => ['template' => ['spec' => ['containers' => [['name' => 'web']]]]]]];

    expect(PartLimits::apply($documents, 'a-com', ['worker/queue' => ['memory' => '512Mi']]))->toBe($documents);
});
