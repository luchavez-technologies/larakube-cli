<?php

use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;

function backupArchiveReader(): object
{
    return new class
    {
        use InteractsWithBackup;

        public function top(string $path): ?array
        {
            return $this->archiveTopLevel($path);
        }
    };
}

test('a volume restore clears exactly what the archive holds', function (): void {
    Process::fake(['tar tzf *' => Process::result(output: "./\n.n8n/\n.n8n/config\n.n8n/nodes/a.js\n./database.sqlite\n../escape\n")]);

    expect(backupArchiveReader()->top('/tmp/vol.tar.gz'))->toBe(['.n8n', 'database.sqlite']);
});

test('nothing is cleared when the archive is damaged', function (): void {
    Process::fake(['tar tzf *' => Process::result(exitCode: 2, errorOutput: 'gzip: unexpected end of file')]);

    expect(backupArchiveReader()->top('/tmp/vol.tar.gz'))->toBeNull();
});
