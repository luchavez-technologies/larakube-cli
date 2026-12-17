<?php

namespace App\Commands\Cloud;

use App\Services\Onboarding\RepoQuestions;
use App\Services\Onboarding\RepoSnapshot;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * What `larakube init` would ask about a repo that LaraKube Cloud read through its GitHub App, with the
 * answers its files give.
 */
class CloudRepoQuestionsCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'cloud:repo:questions
        {--repo-file= : JSON file with the repo\'s name, framework and files}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'List the setup questions for a GitHub repo, answered from its files';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'framework' => null, 'questions' => [], 'problems' => [], 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

        try {
            $snapshot = RepoSnapshot::fromFile((string) $this->option('repo-file'));
            $snapshot->writeTo($folder->path());
            $questions = new RepoQuestions($folder->path(), $snapshot->framework);

            $result['framework'] = $snapshot->framework->value;
            $result['questions'] = $questions->all();
            $result['problems'] = $questions->problems();
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            table(headers: ['Question', 'Answer', 'Why'], rows: array_map(fn (array $question): array => [
                $question['label'],
                implode(', ', (array) $question['value']) ?: 'None',
                $question['reason'] ?? '',
            ], $result['questions']));
            foreach ($result['problems'] as $problem) {
                $this->laraKubeWarn($problem);
            }
        } else {
            $this->laraKubeError((string) $result['error']);
        }

        return $result['success'] ? 0 : 1;
    }
}
