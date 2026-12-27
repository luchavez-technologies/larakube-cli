<?php

namespace App\Services\Onboarding;

use InvalidArgumentException;

/** What the publisher picked in LaraKube Cloud: the image's name, and where new versions come from. */
final readonly class PublishSettings
{
    private function __construct(
        /** owner/name, without the registry, in lowercase. */
        public string $image,
        /** The branch whose pushes make versions, or null for version tags. */
        public ?string $branch,
        /** @var array{slug: string, host: string, secret: string, cliVersion: string, cliSha256: string}|null the install the repo's own workflow deploys, or null when LaraKube Cloud deploys */
        public ?array $deploy = null,
        /** @var array<string, mixed>|null how the app is described when the repo packages it for a deploy */
        public ?array $listing = null,
        /** Leave the repo's publish workflow as it is: only deploying is being turned on or off. */
        public bool $keepWorkflow = false,
    ) {}

    /** @param  array<mixed>  $data */
    public static function fromArray(string $repository, array $data): self
    {
        $owner = strtolower(explode('/', $repository)[0]);
        $image = is_string($data['image'] ?? null) ? $data['image'] : '';
        if (preg_match('#^[a-z0-9]+(?:[._-][a-z0-9]+)*/[a-z0-9]+(?:[._-][a-z0-9]+)*$#', $image) !== 1 || explode('/', $image)[0] !== $owner) {
            throw new InvalidArgumentException("The image needs a name like {$owner}/app, in lowercase and under {$owner}, the repo's owner.");
        }

        $branch = $data['branch'] ?? null;
        if ($branch !== null && (! is_string($branch) || preg_match('#^(?!-|/)(?!.*(?:\.\.|//|@\{|\.lock$|/$))[A-Za-z0-9._/-]{1,200}$#', $branch) !== 1)) {
            throw new InvalidArgumentException('That branch name is not one GitHub allows.');
        }

        $deploy = self::deploy($data['deploy'] ?? null, $branch);

        return new self($image, $branch, $deploy, $deploy !== null && is_array($data['listing'] ?? null) ? $data['listing'] : null, ($data['keep_workflow'] ?? false) === true);
    }

    /** @return array{slug: string, host: string, secret: string, cliVersion: string, cliSha256: string}|null */
    private static function deploy(mixed $deploy, ?string $branch): ?array
    {
        if ($deploy === null) {
            return null;
        }
        if ($branch === null) {
            throw new InvalidArgumentException('Deploying from the repo needs a branch whose pushes make versions.');
        }

        $rules = [
            'slug' => ['/^[a-z][a-z0-9-]{0,62}$/', 'the app\'s slug'],
            'host' => ['/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', 'the install\'s address'],
            'secret' => ['/^[A-Z][A-Z0-9_]{0,99}$/', 'a secret name like PRODUCTION_KUBECONFIG'],
            'cliVersion' => ['/^v\d+\.\d+\.\d+$/', 'a LaraKube CLI version like v1.2.0'],
            'cliSha256' => ['/^[a-f0-9]{64}$/', 'the sha256 of that LaraKube CLI release'],
        ];

        $checked = [];
        foreach ($rules as $key => [$pattern, $about]) {
            $value = is_array($deploy) ? ($deploy[$key] ?? null) : null;
            if (! is_string($value) || preg_match($pattern, $value) !== 1) {
                throw new InvalidArgumentException("Deploying from the repo needs {$about}.");
            }
            $checked[$key] = $value;
        }

        return $checked;
    }
}
