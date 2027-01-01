<?php

test('a new Google Cloud server gets a disk fast enough for a database', function (string $size, string $disk): void {
    $files = view('tofu.gcp.vps', [
        'dropletName' => 'cloud-server', 'region' => 'asia-east1', 'zone' => 'asia-east1-a', 'size' => $size,
        'sshPubKey' => '', 'sshSources' => '"0.0.0.0/0"',
    ])->render();

    expect($files)->toContain("type  = \"{$disk}\"")
        // A server made with another disk must never be rebuilt to get this one.
        ->toContain('ignore_changes = [boot_disk[0].initialize_params[0].size, boot_disk[0].initialize_params[0].type]');
})->with([
    ['e2-medium', 'pd-balanced'],
    ['n2-standard-2', 'pd-balanced'],
    ['c3-standard-4', 'pd-balanced'],
    ['n4-standard-2', 'hyperdisk-balanced'],
    ['c4-standard-2', 'hyperdisk-balanced'],
]);
