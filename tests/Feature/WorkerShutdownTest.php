<?php

test('a worker may finish the job it is running before a deploy stops it', function (string $template): void {
    $source = (string) file_get_contents(resource_path("views/k8s/{$template}.blade.php"));

    expect($source)->toMatch('/^      terminationGracePeriodSeconds: 3600$/m');
})->with(['horizon/deployment', 'queues/deployment']);
