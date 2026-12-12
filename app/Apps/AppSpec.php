<?php

namespace App\Apps;

use App\Data\ToolInstance;
use App\Services\GuestSpace;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parsed immutable representation of an `app.yaml` release definition.
 */
final readonly class AppSpec
{
    /**
     * @param  array<string, array<string, mixed>>  $images
     * @param  list<array<string, mixed>>  $inputs
     * @param  list<array<string, mixed>>  $settings
     * @param  array<string, string>  $env
     * @param  list<array<string, mixed>>  $secrets
     * @param  array<string, array<string, mixed>>  $requires
     * @param  list<array<string, mixed>>  $components
     * @param  list<array<string, mixed>>  $hosts
     * @param  array<string, mixed>  $wiring
     * @param  array<string, mixed>  $whiteLabel
     * @param  array<string, mixed>  $admin
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $backup
     * @param  array<string, mixed>  $access
     * @param  list<array<string, mixed>>  $manifests
     * @param  list<array<string, mixed>>  $exceptions
     * @param  array<string, array<string, mixed>>  $files  Folder sets people may manage on a volume, by name.
     * @param  array<string, array<string, mixed>>  $provides  What the app offers other LaraKube CLI features, by capability.
     */
    public function __construct(
        public int $schema,
        public string $name,
        public string $slug,
        public string $version,
        public string $category,
        public ?string $icon,
        public string $description,
        public ?string $multiInstanceGroup,
        public bool $breaking,
        public ?string $upgradeNotes,
        public ?string $namespaceOverride,
        public array $images,
        public array $inputs,
        public array $settings,
        public array $env,
        public array $secrets,
        public array $requires,
        public array $components,
        public array $hosts,
        public array $wiring,
        public array $whiteLabel,
        public array $admin,
        public array $health,
        public array $backup,
        public array $access,
        public array $manifests,
        public array $exceptions,
        public string $rawYaml,
        public ?string $directory = null,
        public array $files = [],
        public array $provides = [],
    ) {}

    public static function fromDirectory(string $directory): self
    {
        $trimmed = rtrim($directory, '/');
        $manifestPath = "{$trimmed}/app.yaml";

        if (! is_file($manifestPath)) {
            throw new InvalidArgumentException("Missing app.yaml in '{$trimmed}'.");
        }

        $yaml = file_get_contents($manifestPath);
        if ($yaml === false) {
            throw new InvalidArgumentException("Unable to read '{$manifestPath}'.");
        }

        return self::fromYaml($yaml, $trimmed);
    }

    public static function fromYaml(string $yaml, ?string $directory = null): self
    {
        $parsed = Yaml::parse($yaml);
        if (! is_array($parsed)) {
            throw new InvalidArgumentException('app.yaml must parse to a YAML mapping.');
        }

        $env = [];
        foreach ((array) ($parsed['env'] ?? []) as $key => $value) {
            $env[(string) $key] = is_bool($value)
                ? ($value ? 'true' : 'false')
                : (string) $value;
        }

        $images = [];
        foreach ((array) ($parsed['images'] ?? []) as $key => $config) {
            if (is_array($config)) {
                $images[(string) $key] = $config;
            }
        }

        $requires = [];
        foreach ((array) ($parsed['requires'] ?? []) as $service => $config) {
            if (is_array($config)) {
                $requires[(string) $service] = $config;
            }
        }

        return new self(
            schema: (int) ($parsed['schema'] ?? 0),
            name: (string) ($parsed['name'] ?? ''),
            slug: (string) ($parsed['slug'] ?? ''),
            version: (string) ($parsed['version'] ?? ''),
            category: (string) ($parsed['category'] ?? ''),
            icon: isset($parsed['icon']) ? (string) $parsed['icon'] : null,
            description: (string) ($parsed['description'] ?? ''),
            multiInstanceGroup: isset($parsed['multi_instance_group']) && $parsed['multi_instance_group'] !== ''
                ? (string) $parsed['multi_instance_group']
                : null,
            breaking: (bool) ($parsed['breaking'] ?? false),
            upgradeNotes: isset($parsed['upgrade_notes']) && $parsed['upgrade_notes'] !== ''
                ? (string) $parsed['upgrade_notes']
                : null,
            namespaceOverride: isset($parsed['namespace']) && $parsed['namespace'] !== ''
                ? (string) $parsed['namespace']
                : null,
            images: $images,
            inputs: self::listOfMaps($parsed['inputs'] ?? []),
            settings: self::listOfMaps($parsed['settings'] ?? []),
            env: $env,
            secrets: self::listOfMaps($parsed['secrets'] ?? []),
            requires: $requires,
            components: self::listOfMaps($parsed['components'] ?? []),
            hosts: self::listOfMaps($parsed['hosts'] ?? []),
            wiring: (array) ($parsed['wiring'] ?? []),
            whiteLabel: (array) ($parsed['white_label'] ?? []),
            admin: (array) ($parsed['admin'] ?? []),
            health: (array) ($parsed['health'] ?? []),
            backup: (array) ($parsed['backup'] ?? []),
            access: (array) ($parsed['access'] ?? []),
            manifests: self::listOfMaps($parsed['manifests'] ?? []),
            exceptions: self::listOfMaps($parsed['exceptions'] ?? []),
            rawYaml: $yaml,
            files: (array) ($parsed['files'] ?? []),
            provides: (array) ($parsed['provides'] ?? []),
            directory: $directory !== null ? rtrim($directory, '/') : null,
        );
    }

    /**
     * The app's declaration for a capability under `provides:` (container_registry, git_forge), or
     * null when it doesn't offer it.
     *
     * @return array<string, mixed>|null
     */
    public function provides(string $capability): ?array
    {
        $declaration = $this->provides[$capability] ?? null;

        return is_array($declaration) ? $declaration : null;
    }

    public function defaultNamespace(): string
    {
        return $this->namespaceOverride ?: "larakube-{$this->slug}";
    }

    /**
     * Resolves guest namespace isolation automatically per ADR 0047.
     */
    public function resolveNamespace(?string $guestToken = null): string
    {
        $token = $guestToken !== null && trim($guestToken) !== ''
            ? GuestSpace::validateToken($guestToken)
            : GuestSpace::activeToken();

        return $token !== null ? GuestSpace::namespace($token) : $this->defaultNamespace();
    }

    public function primaryComponentName(): string
    {
        $first = $this->components[0]['name'] ?? '';

        return is_string($first) && $first !== '' ? $first : $this->slug;
    }

    /**
     * Each host's name, keyed by its prefix. The first host is the one installed on; a later host
     * with `subdomain: true` is `<prefix>.<first host>`, and any other is the first host. Names the
     * caller gives (`$given`) win.
     *
     * @param  array<string, string>  $given
     * @return array<string, string>
     */
    public function hostNames(string $mainHost, array $given = []): array
    {
        $names = [];
        foreach ($this->hosts as $index => $host) {
            $prefix = (string) ($host['prefix'] ?? $this->slug);
            if ($prefix === '' || isset($names[$prefix])) {
                continue;
            }
            $names[$prefix] = $given[$prefix]
                ?? ($index > 0 && ($host['subdomain'] ?? false) === true ? "{$prefix}.{$mainHost}" : $mainHost);
        }

        return $names;
    }

    /**
     * Hosts besides the first that only this instance may serve: its subdomain hosts, whether or not
     * their `when:` holds today, so switching one on later can't collide.
     *
     * @param  array<string, string>  $given
     * @return list<string>
     */
    public function reservedExtraHosts(string $mainHost, array $given = []): array
    {
        return array_values(array_filter(
            $this->hostNames($mainHost, $given),
            static fn (string $name): bool => $name !== $mainHost,
        ));
    }

    /**
     * ADR 0021 deployment/service/resource stem (`{component}` or `{component}-{instance}`).
     */
    public function resourceStem(string $instance, ?string $component = null): string
    {
        $stem = $component !== null && $component !== '' ? $component : $this->primaryComponentName();

        return $instance === '' ? $stem : "{$stem}-{$instance}";
    }

    /** The app's VPN-only Middleware: `wiring.vpn.middleware_name`, or `<slug>-vpn-only-<instance>`. */
    public function vpnMiddlewareName(string $instance): string
    {
        $configured = $this->wiring['vpn']['middleware_name'] ?? null;

        return is_string($configured) && $configured !== ''
            ? strtr($configured, ['${instance}' => $instance, '${name}' => $this->resourceStem($instance)])
            : $this->tokenName('vpn-only', $instance);
    }

    /**
     * The buckets `requires.s3.buckets` declares, by name, in order, each with whether anyone may
     * read its objects without a signature. An app that lists none gets one private bucket named
     * `storage`.
     *
     * @return array<string, array{public: bool}>
     */
    public function s3Buckets(): array
    {
        $declared = $this->requires['s3']['buckets'] ?? null;
        $buckets = [];

        foreach (is_array($declared) ? $declared : [] as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : $entry;
            if (is_string($name) && $name !== '') {
                $buckets[$name] = ['public' => is_array($entry) && ($entry['public'] ?? false) === true];
            }
        }

        return $buckets === [] ? ['storage' => ['public' => false]] : $buckets;
    }

    /**
     * One of the app's buckets on the Commons object storage: `<slug>-<bucket>-<instance>`,
     * lower-case and within S3's 63-character limit. Without a name, the first declared bucket
     * (`<slug>-storage-<instance>` for an app that declares none).
     */
    public function commonsBucket(string $instance, ?string $bucket = null): string
    {
        $bucket ??= (string) array_key_first($this->s3Buckets());
        $name = $instance === '' ? "{$this->slug}-{$bucket}" : "{$this->slug}-{$bucket}-{$instance}";
        $name = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($name)), '-');

        return substr($name, 0, 63);
    }

    /**
     * The Commons database, login and Redis tenant this app's instance owns: `<slug>_<instance>`,
     * dashes as underscores (Postgres identifiers can't hold an unquoted dash). The same name the
     * built-in commands give a canonically named tool, so a data install adopts a live one.
     */
    public function commonsTenant(string $instance): string
    {
        $slug = str_replace('-', '_', $this->slug);

        return $instance === '' ? $slug : $slug.'_'.str_replace('-', '_', $instance);
    }

    /**
     * ADR 0021 sub-resource name (`{component}-{token}-{instance}`).
     */
    public function tokenName(string $token, string $instance, ?string $component = null): string
    {
        $stem = $component !== null && $component !== '' ? $component : $this->primaryComponentName();

        return $instance === '' ? "{$stem}-{$token}" : "{$stem}-{$token}-{$instance}";
    }

    /**
     * Derive ADR 0012 instance slug from a domain hostname.
     */
    public static function instanceSlugFromHost(string $host): string
    {
        $normalized = ToolInstance::normalizeHost($host);
        $slug = strtolower(str_replace('.', '-', $normalized));
        $slug = trim((string) preg_replace('/[^a-z0-9-]/', '-', $slug), '-');

        return strlen($slug) > 40 ? substr($slug, 0, 32).'-'.substr(md5($slug), 0, 6) : $slug;
    }

    public function imageRef(string $key, bool $includeDigest = true): string
    {
        $image = $this->images[$key] ?? null;
        if ($image === null) {
            throw new InvalidArgumentException("Unknown image key '{$key}' in app '{$this->slug}'.");
        }

        $repository = (string) ($image['repository'] ?? '');
        $tag = (string) ($image['tag'] ?? '');
        $digest = (string) ($image['digest'] ?? '');

        $ref = $tag !== '' ? "{$repository}:{$tag}" : $repository;

        return $includeDigest && $digest !== '' ? "{$ref}@{$digest}" : $ref;
    }

    /**
     * Layer 1 env keys declared across `settings` and `env`.
     *
     * @return list<string>
     */
    public function declaredDefaultEnvKeys(): array
    {
        $keys = array_keys($this->env);
        foreach ($this->settings as $setting) {
            $key = (string) ($setting['key'] ?? '');
            if ($key !== '') {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Effective Layer 1 defaults key/value map merged from `settings` defaults and `env`.
     *
     * @return array<string, string>
     */
    public function defaultEnvMap(): array
    {
        $map = [];
        foreach ($this->settings as $setting) {
            $key = (string) ($setting['key'] ?? '');
            if ($key !== '' && array_key_exists('default', $setting)) {
                $val = $setting['default'];
                $map[$key] = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
            }
        }

        foreach ($this->env as $key => $value) {
            $map[$key] = $value;
        }

        return $map;
    }

    public function hasOidc(): bool
    {
        return isset($this->wiring['oidc']) && is_array($this->wiring['oidc']);
    }

    public function requiresPreBootOidc(): bool
    {
        return (bool) ($this->wiring['oidc']['required'] ?? false);
    }

    public function oidcRedirectPath(): ?string
    {
        $path = $this->wiring['oidc']['redirect_path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Every redirect path the provider must accept: `redirect_path` first, then
     * `extra_redirect_paths` (e.g. a single-page app's silent token renewal page).
     *
     * @return list<string>
     */
    public function oidcRedirectPaths(): array
    {
        $main = $this->oidcRedirectPath();
        $extra = $this->wiring['oidc']['extra_redirect_paths'] ?? [];

        return array_values(array_unique(array_merge(
            $main === null ? [] : [$main],
            is_array($extra) ? array_values(array_filter($extra, is_string(...))) : [],
        )));
    }

    /**
     * `wiring.oidc.post_logout_redirect_paths`: where the provider may send people after signing
     * out. Apps that sign out through the provider need these, or it refuses the sign-out.
     *
     * @return list<string>
     */
    public function oidcPostLogoutPaths(): array
    {
        $paths = $this->wiring['oidc']['post_logout_redirect_paths'] ?? [];

        return is_array($paths) ? array_values(array_filter($paths, is_string(...))) : [];
    }

    /** A browser app that signs in without a client secret (PKCE), registered as a public client. */
    public function oidcPublicClient(): bool
    {
        return (bool) ($this->wiring['oidc']['public_client'] ?? false);
    }

    /**
     * `wiring.oidc.rbac_roles`: role key => label. When an app declares any, only people holding
     * one of them on the app's own Zitadel project can sign in.
     *
     * @return array<string, string>
     */
    public function oidcRbacRoles(): array
    {
        $roles = $this->wiring['oidc']['rbac_roles'] ?? [];
        if (! is_array($roles)) {
            return [];
        }

        $map = [];
        foreach ($roles as $key => $label) {
            if (is_string($key) && $key !== '') {
                $map[$key] = is_scalar($label) ? (string) $label : $key;
            }
        }

        return $map;
    }

    /** The Zitadel project that holds a role-gated app's roles: one per installed instance. */
    public function rbacProjectName(string $instance): string
    {
        return $this->resourceStem($instance);
    }

    /**
     * @return list<array{file: string, when: ?string, patch: bool}>
     */
    public function manifestFiles(): array
    {
        $files = [];
        foreach ($this->manifests as $entry) {
            $files[] = [
                'file' => (string) ($entry['file'] ?? ''),
                'when' => isset($entry['when']) && $entry['when'] !== '' ? (string) $entry['when'] : null,
                'patch' => (bool) ($entry['patch'] ?? false),
            ];
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultInputs(): array
    {
        $defaults = [];
        foreach ($this->inputs as $input) {
            $key = (string) ($input['key'] ?? '');
            if ($key !== '' && array_key_exists('default', $input)) {
                $defaults[$key] = $input['default'];
            }
        }

        return $defaults;
    }

    /**
     * @return list<string>
     */
    public function secretInputKeys(): array
    {
        $keys = [];
        foreach ($this->inputs as $input) {
            if (($input['type'] ?? null) === 'secret' && isset($input['key'])) {
                $keys[] = (string) $input['key'];
            }
        }

        return $keys;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listOfMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
