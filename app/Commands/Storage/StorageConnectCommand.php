<?php

namespace App\Commands\Storage;

use App\Data\ConfigData;
use App\Enums\StorageDriver;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\Storage\BucketCopier;
use App\Services\Storage\OutsideBucket;
use App\Services\Storage\StorageLogin;
use App\Services\Storage\StorageLogins;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsEnvSources;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesEnvironmentContext;
use Illuminate\Support\Number;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Keeps a project's files in an S3-compatible bucket outside its server, such as Cloudflare R2. The
 * bucket is tried first and the files are copied before anything changes; the old files are kept.
 */
class StorageConnectCommand extends Command
{
    use InteractsWithPlex, InteractsWithProjectConfig, LaraKubeOutput, ReadsEnvSources, RequiresFlagsWhenNonInteractive, ResolvesEnvironmentContext;

    private const EXAMPLE = 'LARAKUBE_STORAGE_SECRET_KEY=… larakube storage:connect production --endpoint=https://<account-id>.r2.cloudflarestorage.com --bucket=my-app --access-key=…';

    protected $signature = 'storage:connect
        {environment? : The cloud environment whose files move to the bucket}
        {--endpoint= : S3-compatible endpoint (e.g. https://<account-id>.r2.cloudflarestorage.com)}
        {--bucket= : The bucket, which must already exist}
        {--access-key= : Access key ID. Its secret is asked for, or read from LARAKUBE_STORAGE_SECRET_KEY}
        {--region= : Region (worked out from the endpoint when omitted)}
        {--public-url= : Address people\'s browsers load files from (e.g. https://files.example.com). Omit for a private bucket}
        {--no-copy : Leave the files that are already stored where they are}
        {--context= : Target a specific kube-context (defaults to the environment\'s saved target)}';

    protected $description = 'Keep this project\'s files in an outside bucket (Cloudflare R2, Amazon S3, Backblaze B2, DigitalOcean Spaces)';

    public function handle(): int
    {
        $this->renderHeader();

        if (! $this->isLaraKubeProject() || ($config = $this->getProjectConfig(getcwd())) === null) {
            return 1;
        }

        $env = (string) ($this->argument('environment') ?? '');
        if ($env === '') {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException('environment', 'the cloud environment whose files move', self::EXAMPLE);
            }
            $env = (string) $this->pickEnvironment($config);
        }
        if (! in_array($env, $config->getCloudEnvironments(), true)) {
            $this->laraKubeError("'{$env}' is not a cloud environment of this project. Your own computer keeps using its local storage.");

            return 1;
        }

        $driver = $config->getObjectStorage();
        if ($driver === null) {
            $this->laraKubeError('This project does not use object storage yet.');
            $this->line('  Add it first, so the app has what it needs to talk to a bucket: <fg=yellow>larakube feature:add seaweedfs</>');

            return 1;
        }

        $file = ".env.{$env}";
        $path = $config->getPath()."/{$file}";
        if (! is_file($path) || $config->isLocked($file)) {
            $this->laraKubeError(is_file($path) ? "{$file} is locked, so its storage settings can't be changed." : "{$file} is not here. Run `larakube dotenv:pull {$env}` first.");

            return 1;
        }

        $target = $this->askForBucket();
        if ($target === null) {
            return 1;
        }

        $context = $this->contextOverrideOr($config, $env);
        $this->plexContext = $context;
        if (! $this->environmentContextReachable($context)) {
            $this->laraKubeError('The '.($context ? "context '{$context}'" : 'current context').' is unreachable.');

            return 1;
        }

        $namespace = $config->getNamespace($env);
        $kube = Kubectl::forContext($context);
        $copier = new BucketCopier($kube);

        $check = ['ok' => false, 'public' => null, 'reason' => null];
        $this->withSpin("Trying '{$target->bucket}' from the server...", function () use ($copier, $namespace, $target, &$check): bool {
            $check = $copier->check($namespace, $target);

            return $check['ok'];
        });
        if (! $check['ok']) {
            $this->laraKubeError("The bucket '{$target->bucket}' did not work, so nothing was changed.");
            $this->line('  '.OutputFormatter::escape((string) $check['reason']));

            return 1;
        }
        if ($check['public'] === false) {
            $this->laraKubeWarn("Files in the bucket don't open at {$target->publicUrl} yet. Connect that address to the bucket, or links to files won't load.");
        }

        $contents = (string) file_get_contents($path);
        $source = $this->option('no-copy') ? null : $this->currentBucket($config, $env, $driver, $this->parseDotenvVars($contents), $target, $kube, $namespace);
        if ($source !== null && ! $this->copyFiles($copier, $namespace, $source, $target)) {
            return 1;
        }

        file_put_contents($path, $this->applyEnvValues($contents, $target->environment(), $target->unusedKeys()));
        $this->markOutside($config, $env, $driver);

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ '{$env}' is set to keep its files in '{$target->bucket}'. The running app changes over when you send the settings:");
        $this->line("    1. <fg=yellow>larakube dotenv:push {$env}</> sends them to the server, then shows how to restart the app.");
        if ($source !== null) {
            $this->line('    2. Run this command again once. It picks up files saved while the app was changing over.');
            $this->line("  <fg=gray>The old files are still in '{$source->bucket}'. Links already saved with their old address keep working while they are there.</>");
        }
        if (($change = $target->codeChangeFor($config->framework)) !== null) {
            $this->line("  <fg=yellow>Before you send them:</> {$change}");
        }
        if ($target->publicUrl === null) {
            $this->line('  <fg=gray>The bucket is private: files open through signed links (temporaryUrl), not through Storage::url().</>');
        }

        return 0;
    }

    private function askForBucket(): ?OutsideBucket
    {
        $endpoint = rtrim(trim($this->flagOrPrompt('endpoint', fn (): string => text(
            label: 'S3-compatible endpoint',
            placeholder: 'https://<account-id>.r2.cloudflarestorage.com',
            required: true,
            hint: 'Cloudflare R2: the "S3 API" address of the bucket, without the bucket name.',
        ), 'where the bucket is', self::EXAMPLE)), '/');

        if (! str_starts_with($endpoint, 'https://') || OutsideBucket::isInside($endpoint)) {
            $this->laraKubeError('The endpoint must be an https:// address outside this server.');

            return null;
        }
        if (trim((string) parse_url($endpoint, PHP_URL_PATH), '/') !== '') {
            $this->laraKubeError('Leave the bucket name out of the endpoint, and give it with --bucket.');

            return null;
        }

        $bucket = trim($this->flagOrPrompt('bucket', fn (): string => text(label: 'Bucket', required: true), 'the bucket to keep files in', self::EXAMPLE));
        if (preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket) !== 1) {
            $this->laraKubeError("'{$bucket}' is not a bucket name.");

            return null;
        }

        $publicUrl = rtrim(trim((string) $this->option('public-url')), '/');
        if ($publicUrl === '' && ! $this->cannotPrompt()) {
            $publicUrl = rtrim(trim(text(
                label: 'Address people load files from',
                placeholder: 'https://files.example.com',
                hint: 'Leave empty when the bucket is private. On Cloudflare R2, a custom domain of the bucket.',
            )), '/');
        }
        if ($publicUrl !== '' && (! str_starts_with($publicUrl, 'https://') || filter_var($publicUrl, FILTER_VALIDATE_URL) === false)) {
            $this->laraKubeError('The public address must start with https://.');

            return null;
        }

        $accessKey = trim($this->flagOrPrompt('access-key', fn (): string => text(label: 'Access key ID', required: true), 'the key that opens the bucket', self::EXAMPLE));
        $secretKey = trim((string) getenv('LARAKUBE_STORAGE_SECRET_KEY'));
        if ($secretKey === '') {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException('access-key', 'the secret of the access key, in LARAKUBE_STORAGE_SECRET_KEY', self::EXAMPLE);
            }
            $secretKey = trim(password(label: 'Secret access key', required: true));
        }

        return new OutsideBucket(
            $endpoint,
            $bucket,
            $accessKey,
            $secretKey,
            trim((string) $this->option('region')) ?: OutsideBucket::regionFor($endpoint),
            $publicUrl === '' ? null : $publicUrl,
        );
    }

    /**
     * Where the app's files are now. Once the settings name the new bucket, it is the shared storage the
     * project came from, so running the command again picks up what was still saved there.
     *
     * @param  array<string, string>  $env
     */
    private function currentBucket(ConfigData $config, string $environment, StorageDriver $driver, array $env, OutsideBucket $target, Kubectl $kube, string $namespace): ?OutsideBucket
    {
        $shared = $this->plexBucketName($this->plexTenantIdentifier($config->getName(), $environment));
        $sharedKey = fn (string $part): ?string => $kube->secretValue(PlexService::NAMESPACE, StorageLogins::OWNER_SECRET, "{$shared}.{$part}");
        $fromShared = function () use ($driver, $shared, $sharedKey): ?OutsideBucket {
            $access = $sharedKey('access');
            $secret = $sharedKey('secret');

            return $access && $secret
                ? new OutsideBucket('http://'.$driver->commonsServiceName().'.'.PlexService::NAMESPACE.'.svc.cluster.local:'.$driver->port(), $shared, $access, $secret, 'us-east-1')
                : null;
        };

        if ($config->isPlexBacked($driver, $environment)) {
            return $fromShared();
        }

        $now = new OutsideBucket(
            $env['AWS_ENDPOINT'] ?? '',
            $env['AWS_BUCKET'] ?? '',
            $env['AWS_ACCESS_KEY_ID'] ?? $kube->secretValue($namespace, StorageLogin::DELIVERY_SECRET, 'AWS_ACCESS_KEY_ID') ?? '',
            $env['AWS_SECRET_ACCESS_KEY'] ?? $kube->secretValue($namespace, StorageLogin::DELIVERY_SECRET, 'AWS_SECRET_ACCESS_KEY') ?? '',
            ($env['AWS_DEFAULT_REGION'] ?? '') ?: 'us-east-1',
        );
        if ($now->endpoint !== '' && $now->bucket !== '' && $now->accessKey !== '' && $now->secretKey !== '' && ! $now->sameAs($target)) {
            return $now;
        }

        return $fromShared();
    }

    private function copyFiles(BucketCopier $copier, string $namespace, OutsideBucket $source, OutsideBucket $target): bool
    {
        $copy = ['ok' => false, 'files' => null, 'bytes' => null, 'reason' => null];
        $this->withSpin("Copying the files in '{$source->bucket}' to '{$target->bucket}'. This can take a while...", function () use ($copier, $namespace, $source, $target, &$copy): bool {
            $copy = $copier->copy($namespace, $source, $target);

            return $copy['ok'];
        });

        if (! $copy['ok']) {
            $this->laraKubeError('The copy did not finish, so the app was left as it is. Run the command again to continue it.');
            $this->line('  '.OutputFormatter::escape((string) $copy['reason']));
            $this->line('  <fg=gray>To start with an empty bucket instead, add --no-copy.</>');

            return false;
        }

        $this->line("  <fg=gray>In both places now:</> {$copy['files']} file(s), ".Number::fileSize((int) $copy['bytes'], 1));

        return true;
    }

    /** The storage stays declared, and is no longer run in the project or shared from the Commons. */
    private function markOutside(ConfigData $config, string $env, StorageDriver $driver): void
    {
        $hadOwnPod = ! in_array($driver->value, $config->getExternallyHosted($env), true);

        $data = $config->toArray();
        $data['environments'][$env]['managed'] = array_values(array_unique([...($data['environments'][$env]['managed'] ?? []), $driver->value]));
        $data['environments'][$env]['plex'] = array_values(array_diff($data['environments'][$env]['plex'] ?? [], [$driver->value]));
        ConfigData::from($data)->saveToFile($config->getPath());

        if ($hadOwnPod && $this->callSilent('heal', ['--force' => true]) !== 0) {
            $this->laraKubeWarn('Could not update the manifests. Run `larakube heal --force` yourself.');
        }
    }
}
