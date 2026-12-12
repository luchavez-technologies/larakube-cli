<?php

namespace LaraKube\AppSchema;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Enforces `app.yaml` schema integrity, placeholder allow-lists, and
 * manifest safety refusals (ADR 0048).
 */
final class AppSchema
{
    /** Capabilities an app may declare under `provides:`. */
    public const array PROVIDED_CAPABILITIES = ['container_registry', 'git_forge', 'kubernetes_login'];

    /** API dialects a `git_forge` may speak. */
    public const array GIT_FORGE_APIS = ['forgejo'];

    /** @var list<string> */
    public const array ALLOWED_KINDS = [
        'Deployment',
        'StatefulSet',
        'Service',
        'Ingress',
        'ConfigMap',
        'Secret',
        'PersistentVolumeClaim',
        'Job',
        'CronJob',
        'ServiceAccount',
        'Role',
        'RoleBinding',
        'NetworkPolicy',
        'PodDisruptionBudget',
        'HorizontalPodAutoscaler',
    ];

    /** @var list<string> */
    private const array FIXED_PLACEHOLDERS = [
        'app.slug',
        'app.version',
        'namespace',
        'name',
        'instance',
        'host',
        'plex.namespace',
        'defaults_configmap',
        'custom_env_configmap',
        'custom_env_secret',
        'credentials_secret',
        'smtp_secret',
        'oidc_secret',
        'labels_yaml',
        'wiring.vpn.middleware',
        'wiring.forward_auth.middleware',
        'white_label.app_name',
        'white_label.logo_url',
        'ingress.annotations_yaml',
    ];

    public function __construct(
        private readonly ExpressionEvaluator $evaluator = new ExpressionEvaluator,
    ) {}

    public function validate(AppSpec $spec, bool $community = false, bool $requireDigests = true): ValidationResult
    {
        $errors = [];
        $warnings = [];

        $this->validateMetadata($spec, $community, $requireDigests, $errors);
        $this->validateOidcWiring($spec, $errors);
        $this->validateSecretDeclarations($spec, $errors);
        $this->validateFileSets($spec, $errors);
        $this->validateProvides($spec, $errors);
        $this->validateHosts($spec, $errors);
        foreach ($spec->requires as $key => $requirement) {
            if (array_key_exists('roles', $requirement)) {
                $this->validateRoles($spec, (string) $key, $requirement, $errors);
            }
        }
        $this->validateManifests($spec, $community, $errors);

        return new ValidationResult($errors, $warnings);
    }

    /**
     * The first host is the one the app is installed on. A later host can be:
     *
     * - `subdomain: true`: `<prefix>.<first host>`, reserved for this instance.
     * - `service: <component>`: served by that component's Service instead of the first one's.
     * - `when: <expression>`: given an Ingress only while the expression holds.
     *
     * @param  list<string>  $errors
     */
    private function validateHosts(AppSpec $spec, array &$errors): void
    {
        $components = array_values(array_filter(array_map(
            static fn (array $component): string => (string) ($component['name'] ?? ''),
            $spec->components,
        )));
        $prefixes = [];

        foreach ($spec->hosts as $index => $host) {
            $prefix = (string) ($host['prefix'] ?? '');
            $label = $prefix !== '' ? "hosts.{$prefix}" : "hosts[{$index}]";

            if ($prefix !== '' && in_array($prefix, $prefixes, true)) {
                $errors[] = "{$label} is declared twice.";
            }
            $prefixes[] = $prefix;

            if (array_key_exists('subdomain', $host) && ! is_bool($host['subdomain'])) {
                $errors[] = "{$label}.subdomain must be true or false.";
            }
            if ($index === 0 && (($host['subdomain'] ?? false) === true || array_key_exists('when', $host))) {
                $errors[] = "{$label} is the host the app is installed on, so it can't be a subdomain or have a when: condition.";
            }
            if (($host['subdomain'] ?? false) === true && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $prefix) !== 1) {
                $errors[] = "{$label} needs a prefix that is a valid DNS label to be a subdomain.";
            }

            if (array_key_exists('service', $host)) {
                $service = $host['service'];
                if (! is_string($service) || ! in_array($service, $components, true)) {
                    $errors[] = "{$label}.service must name one of the app's components (".implode(', ', $components).').';
                }
            }

            if (array_key_exists('when', $host)) {
                if (! is_string($host['when']) || $host['when'] === '') {
                    $errors[] = "{$label}.when must be a condition.";

                    continue;
                }
                try {
                    $this->evaluator->validate($host['when']);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "{$label}.when: {$e->getMessage()}";
                }
            }
        }
    }

    /**
     * `provides:` tells other LaraKube CLI features what an installed app offers:
     *
     * - `container_registry`: a registry at the app's host. `username` is fixed; the password is
     *   `password_secret.key` in the app's credentials Secret.
     * - `git_forge`: a forge at the app's host; `api` names its API dialect.
     *
     * @param  list<string>  $errors
     */
    private function validateProvides(AppSpec $spec, array &$errors): void
    {
        foreach ($spec->provides as $capability => $def) {
            if (! in_array($capability, self::PROVIDED_CAPABILITIES, true)) {
                $errors[] = "provides.{$capability} is not a known capability (".implode(', ', self::PROVIDED_CAPABILITIES).').';

                continue;
            }
            if (! is_array($def)) {
                $errors[] = "provides.{$capability} must be a map.";

                continue;
            }

            if ($capability === 'container_registry') {
                if (! is_string($def['username'] ?? null) || trim($def['username']) === '') {
                    $errors[] = 'provides.container_registry.username must be a non-empty string.';
                }
                $secret = $def['password_secret'] ?? null;
                if (! is_array($secret) || ! is_string($secret['key'] ?? null) || $secret['key'] === '') {
                    $errors[] = 'provides.container_registry.password_secret.key must name a key in the app\'s credentials Secret.';
                } elseif (! in_array($secret['key'], array_map(static fn (array $s): string => (string) ($s['name'] ?? ''), $spec->secrets), true)) {
                    $errors[] = "provides.container_registry.password_secret.key '{$secret['key']}' is not one of the app's secrets.";
                }
            }

            if ($capability === 'git_forge' && ! in_array($def['api'] ?? null, self::GIT_FORGE_APIS, true)) {
                $errors[] = 'provides.git_forge.api must be one of: '.implode(', ', self::GIT_FORGE_APIS).'.';
            }
        }
    }

    /**
     * Each `files:` set names a declared component (and restart component), an absolute path, a
     * positive size limit and valid protected folder names.
     *
     * @param  list<string>  $errors
     */
    private function validateFileSets(AppSpec $spec, array &$errors): void
    {
        $components = array_map(fn ($c): string => (string) (is_array($c) ? ($c['name'] ?? '') : $c), $spec->components);

        foreach ($spec->files as $name => $def) {
            $label = "Folder set '{$name}'";
            if (! is_string($name) || preg_match(Vocabulary::FILE_SET_FOLDER_PATTERN, $name) !== 1) {
                $errors[] = 'Folder set names use letters, numbers, - and _.';

                continue;
            }
            if (! is_array($def)) {
                $errors[] = "{$label} must be a map.";

                continue;
            }

            foreach (['component', 'restart'] as $key) {
                $value = $def[$key] ?? null;
                if ($value !== null && ! in_array((string) $value, $components, true)) {
                    $errors[] = "{$label} {$key} '{$value}' is not one of the app's components.";
                }
            }

            $path = (string) ($def['path'] ?? '');
            if (! str_starts_with($path, '/') || str_contains($path, '..') || rtrim($path, '/') === '') {
                $errors[] = "{$label} needs an absolute path inside the container, not '/'.";
            }

            if (isset($def['max_size_mb']) && (! is_int($def['max_size_mb']) || $def['max_size_mb'] < 1)) {
                $errors[] = "{$label} max_size_mb must be a whole number of at least 1.";
            }

            foreach ((array) ($def['protected'] ?? []) as $folder) {
                if (! is_string($folder) || preg_match(Vocabulary::FILE_SET_FOLDER_PATTERN, $folder) !== 1) {
                    $errors[] = "{$label} protected folders use letters, numbers, - and _.";
                }
            }

            if (isset($def['url']) && (! is_string($def['url']) || ! str_starts_with($def['url'], 'https://') || ! str_contains($def['url'], '${folder}'))) {
                $errors[] = "{$label} url must be an https address containing \${folder}.";
            }
        }
    }

    /**
     * Every `secrets:` entry names a known kind, and a derived kind (argon2id, jwks, jwt) names
     * secrets declared before it, of the kind it needs.
     *
     * @param  list<string>  $errors
     */
    private function validateSecretDeclarations(AppSpec $spec, array &$errors): void
    {
        $declared = [];
        foreach ($spec->secrets as $i => $def) {
            $name = (string) ($def['name'] ?? $def['key'] ?? '');
            $kind = (string) ($def['kind'] ?? 'password');
            $label = $name !== '' ? "Secret '{$name}'" : 'Secret #'.($i + 1);

            if ($name === '') {
                $errors[] = "{$label} has no name.";

                continue;
            }
            if (isset($declared[$name])) {
                $errors[] = "{$label} is declared twice.";
            }
            if (! in_array($kind, Vocabulary::SECRET_KINDS, true)) {
                $errors[] = "{$label} has unsupported kind '{$kind}'. Use one of: ".implode(', ', Vocabulary::SECRET_KINDS).'.';

                continue;
            }

            foreach (Vocabulary::secretSources($def) as $source) {
                if (! isset($declared[$source])) {
                    $errors[] = "{$label} ({$kind}) uses '{$source}', which must be declared before it.";
                }
            }

            if ($kind === 'prefixed_token' && (! is_string($def['prefix'] ?? null) || $def['prefix'] === '')) {
                $errors[] = "{$label} (prefixed_token) needs a prefix.";
            }

            if ($kind === 'argon2id' && Vocabulary::secretSources($def) === []) {
                $errors[] = "{$label} (argon2id) needs hash_of.";
            }

            if ($kind === 'jwt') {
                $alg = strtoupper((string) ($def['alg'] ?? 'HS256'));
                $signer = (string) ($def['signed_with'] ?? '');
                if (! in_array($alg, ['HS256', 'ES256'], true)) {
                    $errors[] = "{$label} (jwt) has alg '{$alg}'. Use HS256 or ES256.";
                }
                if ($signer === '') {
                    $errors[] = "{$label} (jwt) needs signed_with.";
                } elseif (isset($declared[$signer]) && ($declared[$signer] === 'ec_keypair') !== ($alg === 'ES256')) {
                    $errors[] = "{$label} (jwt): ES256 is signed with an ec_keypair secret, HS256 with any other.";
                }
                if (isset($def['claims']) && ! is_array($def['claims'])) {
                    $errors[] = "{$label} (jwt) claims must be a map.";
                }
            }

            if ($kind === 'jwks') {
                $keys = array_map('strval', (array) ($def['keys'] ?? []));
                if ($keys === []) {
                    $errors[] = "{$label} (jwks) needs at least one key in keys.";
                }
                foreach ($keys as $key) {
                    if (isset($declared[$key]) && $declared[$key] !== 'ec_keypair') {
                        $errors[] = "{$label} (jwks) lists '{$key}' in keys, which is not an ec_keypair.";
                    }
                }
                if (! in_array($def['shape'] ?? 'set', ['set', 'list'], true)) {
                    $errors[] = "{$label} (jwks) shape must be set or list.";
                }
            }

            $declared[$name] = $kind;
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateMetadata(AppSpec $spec, bool $community, bool $requireDigests, array &$errors): void
    {
        if ($spec->schema !== 1) {
            $errors[] = "Unsupported schema '{$spec->schema}'; expected schema: 1.";
        }

        if ($spec->name === '') {
            $errors[] = 'Top-level "name" is required.';
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $spec->slug) !== 1) {
            $errors[] = "Top-level slug '{$spec->slug}' must match ^[a-z0-9][a-z0-9-]*$.";
        }

        if (preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $spec->version) !== 1) {
            $errors[] = "Version '{$spec->version}' must follow SemVer (e.g. 1.0.0).";
        }

        if ($spec->category === '') {
            $errors[] = 'Top-level "category" is required.';
        }

        if ($spec->description === '') {
            $errors[] = 'Top-level "description" is required.';
        }

        if ($spec->images === []) {
            $errors[] = 'At least one entry in "images" is required.';
        }

        foreach ($spec->images as $key => $image) {
            $repo = (string) ($image['repository'] ?? '');
            $tag = (string) ($image['tag'] ?? '');
            $digest = (string) ($image['digest'] ?? '');

            if ($repo === '' || $tag === '') {
                $errors[] = "Image '{$key}' must define both repository and tag.";
            }

            if ($requireDigests && preg_match('/^sha256:[a-f0-9]{64}$/', $digest) !== 1) {
                $errors[] = "Image '{$key}' must specify an immutable sha256 digest (sha256:...).";
            }
        }

        if ($spec->components === []) {
            $errors[] = 'At least one entry in "components" is required.';
        }

        if ($spec->manifests === []) {
            $errors[] = 'At least one entry in "manifests" is required.';
        }

        if ($community && $spec->exceptions !== []) {
            $errors[] = 'Community app releases may never declare "exceptions:".';
        }

        foreach ($spec->exceptions as $index => $exception) {
            if ((string) ($exception['kind'] ?? '') === '' || (string) ($exception['reason'] ?? '') === '') {
                $errors[] = "exceptions[{$index}] must declare both kind and reason.";
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateOidcWiring(AppSpec $spec, array &$errors): void
    {
        if (! $spec->hasOidc()) {
            return;
        }

        $mode = (string) ($spec->wiring['oidc']['mode'] ?? 'oidc');
        if ($mode === 'forwardauth') {
            return;
        }

        $redirectPath = $spec->oidcRedirectPath();
        if ($redirectPath === null || ! str_starts_with($redirectPath, '/')) {
            $errors[] = 'OIDC apps must declare wiring.oidc.redirect_path starting with "/" (for pre-credential Redirect URI display).';
        }
        foreach (['extra_redirect_paths', 'post_logout_redirect_paths'] as $key) {
            $paths = $spec->wiring['oidc'][$key] ?? [];
            if (! is_array($paths) || ! array_is_list($paths)) {
                $errors[] = "wiring.oidc.{$key} must be a list of paths.";

                continue;
            }
            foreach ($paths as $path) {
                if (! is_string($path) || ! str_starts_with($path, '/')) {
                    $errors[] = "wiring.oidc.{$key} entries must be paths starting with \"/\".";
                }
            }
        }
        if (array_key_exists('public_client', $spec->wiring['oidc']) && ! is_bool($spec->wiring['oidc']['public_client'])) {
            $errors[] = 'wiring.oidc.public_client must be true or false.';
        }

        $roles = $spec->wiring['oidc']['rbac_roles'] ?? null;
        if ($roles === null) {
            return;
        }
        if (! is_array($roles) || $roles === [] || array_is_list($roles)) {
            $errors[] = 'wiring.oidc.rbac_roles must map each role key to a label.';

            return;
        }
        foreach ($roles as $key => $label) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9-]{0,62}$/', $key) !== 1 || ! str_starts_with($key, "{$spec->slug}-")) {
                $errors[] = "wiring.oidc.rbac_roles key '{$key}' must be lowercase letters, digits and dashes, starting with '{$spec->slug}-'.";
            }
            if (! is_string($label) || trim($label) === '') {
                $errors[] = "wiring.oidc.rbac_roles '{$key}' needs a label.";
            }
        }
    }

    /**
     * `requires.database.roles`: shared Postgres roles granted to the app's login. Postgres only,
     * and every name starts with `<slug>_`, so a package can't ask for `pg_*` roles or another
     * app's.
     *
     * @param  array<string, mixed>  $requirement
     * @param  list<string>  $errors
     */
    private function validateRoles(AppSpec $spec, string $key, array $requirement, array &$errors): void
    {
        $roles = $requirement['roles'];
        $postgresOnly = $key === 'postgres' || ($key === 'database' && ($requirement['engines'] ?? null) === ['postgres']);

        if (! $postgresOnly) {
            $errors[] = "requires.{$key}.roles needs Postgres only: use requires.database with engines: [postgres].";

            return;
        }
        if (! is_array($roles) || $roles === [] || ! array_is_list($roles)) {
            $errors[] = "requires.{$key}.roles must be a non-empty list of role names.";

            return;
        }

        $prefix = str_replace('-', '_', $spec->slug).'_';
        foreach ($roles as $role) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $role) !== 1 || ! str_starts_with($role, $prefix)) {
                $errors[] = "requires.{$key}.roles names are lower-case letters, digits and _, starting with '{$prefix}': ".json_encode($role).'.';
            }
        }
    }

    /**
     * `requires.s3.buckets`: a list of bucket names, or `{name, public}` entries. Names are short,
     * since they sit between the app's slug and its instance in a 63-character bucket name.
     *
     * @param  list<string>  $errors
     */
    private function validateBuckets(string $key, mixed $buckets, array &$errors): void
    {
        if ($key !== 's3') {
            $errors[] = "requires.{$key}.buckets is only for requires.s3.";

            return;
        }

        if (! is_array($buckets) || ! array_is_list($buckets) || $buckets === []) {
            $errors[] = 'requires.s3.buckets must be a list of one or more buckets.';

            return;
        }

        $seen = [];
        foreach ($buckets as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : $entry;

            if (! is_string($name) || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,18}[a-z0-9])?$/', $name) !== 1) {
                $errors[] = 'requires.s3.buckets names must be 1 to 20 lower-case letters, digits or dashes: '.json_encode($name).'.';

                continue;
            }

            if (is_array($entry) && array_diff(array_keys($entry), ['name', 'public']) !== []) {
                $errors[] = "requires.s3.buckets entry '{$name}' may only set name and public.";
            }

            if (is_array($entry) && array_key_exists('public', $entry) && ! is_bool($entry['public'])) {
                $errors[] = "requires.s3.buckets entry '{$name}': public must be true or false.";
            }

            if (isset($seen[$name])) {
                $errors[] = "requires.s3.buckets lists '{$name}' twice.";
            }

            $seen[$name] = true;
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateManifests(AppSpec $spec, bool $community, array &$errors): void
    {
        if ($spec->directory === null) {
            $errors[] = 'Manifest directory path is required to validate manifests/*.yaml.';

            return;
        }

        $baseReal = realpath($spec->directory);
        if ($baseReal === false) {
            $errors[] = "App directory '{$spec->directory}' does not exist.";

            return;
        }

        foreach ($spec->requires as $key => $requirement) {
            if (! array_key_exists('engines', $requirement)) {
                continue;
            }

            $engines = $requirement['engines'];
            if ($key !== 'database') {
                $errors[] = "requires.{$key}.engines is only for requires.database.";
            } elseif (! is_array($engines) || $engines === [] || array_diff($engines, Vocabulary::DATABASE_ENGINES) !== []) {
                $errors[] = 'requires.database.engines must list one or more of: '.implode(', ', Vocabulary::DATABASE_ENGINES).'.';
            }
        }

        foreach ($spec->requires as $key => $requirement) {
            if (array_key_exists('buckets', $requirement)) {
                $this->validateBuckets((string) $key, $requirement['buckets'], $errors);
            }
        }

        $defaultEnvKeys = $spec->declaredDefaultEnvKeys();

        foreach ($spec->manifestFiles() as $entry) {
            $relative = $entry['file'];
            $isPatch = $entry['patch'];
            $when = $entry['when'];

            if ($relative === '') {
                $errors[] = 'Manifest entry is missing "file".';

                continue;
            }

            if ($when !== null) {
                try {
                    $this->evaluator->validate($when);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "Manifest '{$relative}' has invalid when condition: {$e->getMessage()}";
                }
            }

            if (str_starts_with($relative, '/') || str_starts_with($relative, '\\') || str_contains($relative, '..')) {
                $errors[] = "Manifest path '{$relative}' must be a relative path inside the app directory.";

                continue;
            }

            $fullPath = $baseReal.'/'.$relative;
            $resolved = realpath($fullPath);
            if ($resolved === false || ! str_starts_with($resolved, $baseReal.'/')) {
                $errors[] = "Manifest file '{$relative}' does not exist inside app directory.";

                continue;
            }

            $raw = file_get_contents($resolved);
            if ($raw === false) {
                $errors[] = "Unable to read manifest '{$relative}'.";

                continue;
            }

            $this->validatePlaceholders($raw, $relative, $errors);

            if ($spec->requires !== [] && str_contains($raw, '.svc.cluster.local')) {
                $errors[] = "Manifest '{$relative}' hardcodes '.svc.cluster.local' while requires.<service> is declared; use \${requires.<service>.*} placeholders instead.";
            }

            $this->validateParsedManifestDocuments($raw, $relative, $isPatch, $community, $spec, $defaultEnvKeys, $errors);
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validatePlaceholders(string $raw, string $file, array &$errors): void
    {
        // `$${...}` is a literal `${...}` in the output, not a placeholder.
        $raw = str_replace('$${', '', $raw);
        if (preg_match_all('/\$\{([^}]*)\}/', $raw, $matches) === false) {
            return;
        }

        foreach (array_unique($matches[1]) as $token) {
            if (! $this->isAllowedPlaceholder($token)) {
                $errors[] = "Manifest '{$file}' uses unknown placeholder '\${{$token}}'.";
            }
        }
    }

    private function isAllowedPlaceholder(string $token): bool
    {
        if (in_array($token, self::FIXED_PLACEHOLDERS, true)) {
            return true;
        }

        return preg_match('/^hosts\.[a-z0-9-]+$/', $token) === 1
            || preg_match('/^image:[A-Za-z0-9_.-]+$/', $token) === 1
            || preg_match('/^input:[A-Za-z0-9_.-]+$/', $token) === 1
            || preg_match('/^secret:[A-Za-z0-9_.-]+\.name$/', $token) === 1
            || preg_match('/^volume:[A-Za-z0-9_.-]+\.(?:name|size)$/', $token) === 1
            || preg_match('/^requires\.[a-z0-9_]+\.(?:host|port|database|user|password_secret_name|password_secret_key|ssl_mode|ssl_enabled|url|internal_url|public_url|bucket|db_index|region|credentials_secret|access_key_key|secret_key_key|engine|index_prefix)$/', $token) === 1
            || preg_match('/^requires\.s3\.buckets\.[a-z0-9-]+$/', $token) === 1
            || preg_match('/^wiring\.(?:vpn|forward_auth)\.middleware$/', $token) === 1
            || preg_match('/^components\.[A-Za-z0-9_.-]+\.(?:memory|cpu)$/', $token) === 1;
    }

    /**
     * @param  list<string>  $defaultEnvKeys
     * @param  list<string>  $errors
     */
    private function validateParsedManifestDocuments(
        string $raw,
        string $file,
        bool $isPatch,
        bool $community,
        AppSpec $spec,
        array $defaultEnvKeys,
        array &$errors,
    ): void {
        $sanitized = preg_replace('/^(\s*)\$\{(labels_yaml|ingress\.annotations_yaml)\}\s*$/m', '$1__$2__: true', $raw) ?? $raw;
        $sanitized = preg_replace('/:\s*(\$\{[^}]+\})(\s*(?:#.*)?)$/m', ': "$1"$2', $sanitized) ?? $sanitized;

        foreach (preg_split('/^---\s*$/m', $sanitized) ?: [] as $index => $docYaml) {
            if (trim($docYaml) === '') {
                continue;
            }

            try {
                $doc = Yaml::parse($docYaml);
            } catch (ParseException $e) {
                $errors[] = "Manifest '{$file}' document #{$index} is invalid YAML: {$e->getMessage()}";

                continue;
            }

            if (! is_array($doc)) {
                continue;
            }

            $kind = (string) ($doc['kind'] ?? '');
            if ($kind === '') {
                $errors[] = "Manifest '{$file}' document #{$index} is missing Kubernetes kind.";

                continue;
            }

            $this->validateKindAndExceptions($kind, $file, $community, $spec, $errors);
            $this->validateNamespace($doc, $file, $errors);

            if ($kind === 'Secret') {
                $this->validateSecret($doc, $file, $errors);
            }

            if (in_array($kind, ['Deployment', 'StatefulSet', 'Job', 'CronJob'], true)) {
                $this->validateWorkloadSecurity($doc, $kind, $file, $errors);
                if (in_array($kind, ['Deployment', 'StatefulSet'], true)) {
                    $this->validateEnvLayering($doc, $file, $isPatch, $defaultEnvKeys, $errors);
                }
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateKindAndExceptions(string $kind, string $file, bool $community, AppSpec $spec, array &$errors): void
    {
        if (in_array($kind, ['ClusterRole', 'ClusterRoleBinding'], true)) {
            $exempt = ! $community && $this->hasExceptionForKind($spec, $kind);
            if (! $exempt) {
                $errors[] = "Manifest '{$file}' uses forbidden kind '{$kind}' without an official exceptions entry.";
            }

            return;
        }

        if (! in_array($kind, self::ALLOWED_KINDS, true)) {
            $errors[] = "Manifest '{$file}' uses disallowed Kubernetes kind '{$kind}'.";
        }
    }

    private function hasExceptionForKind(AppSpec $spec, string $kind): bool
    {
        foreach ($spec->exceptions as $exception) {
            if (($exception['kind'] ?? null) === $kind && trim((string) ($exception['reason'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateNamespace(array $doc, string $file, array &$errors): void
    {
        $ns = $doc['metadata']['namespace'] ?? null;
        if ($ns === null) {
            return;
        }

        if ((string) $ns !== '${namespace}') {
            $errors[] = "Manifest '{$file}' specifies metadata.namespace '{$ns}'; must be '\${namespace}'.";
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateSecret(array $doc, string $file, array &$errors): void
    {
        foreach (['data', 'stringData'] as $field) {
            $entries = $doc[$field] ?? null;
            if (! is_array($entries) || $entries === []) {
                continue;
            }

            foreach ($entries as $key => $value) {
                $str = (string) $value;
                if (preg_match('/^\$\{secret:[^}]+\}$/', $str) !== 1) {
                    $errors[] = "Manifest '{$file}' Secret contains literal {$field}.{$key}; Secrets may never carry literal values.";
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $errors
     */
    private function validateWorkloadSecurity(array $doc, string $kind, string $file, array &$errors): void
    {
        $podSpec = $kind === 'CronJob'
            ? ($doc['spec']['jobTemplate']['spec']['template']['spec'] ?? [])
            : ($doc['spec']['template']['spec'] ?? []);

        if (! is_array($podSpec)) {
            return;
        }

        if (($podSpec['hostNetwork'] ?? false) === true) {
            $errors[] = "Manifest '{$file}' sets hostNetwork: true, which is forbidden.";
        }

        if (($podSpec['hostPID'] ?? false) === true) {
            $errors[] = "Manifest '{$file}' sets hostPID: true, which is forbidden.";
        }

        foreach ((array) ($podSpec['volumes'] ?? []) as $volume) {
            if (is_array($volume) && array_key_exists('hostPath', $volume)) {
                $errors[] = "Manifest '{$file}' uses hostPath volume, which is forbidden.";
            }
        }

        foreach (['containers', 'initContainers'] as $group) {
            foreach ((array) ($podSpec[$group] ?? []) as $container) {
                if (is_array($container) && (($container['securityContext']['privileged'] ?? false) === true)) {
                    $errors[] = "Manifest '{$file}' sets securityContext.privileged: true, which is forbidden.";
                }
            }
        }
    }

    /**
     * Enforces Refusal 7 (envFrom custom overlay order) and Refusal 8 (no Layer 1 overlap inline).
     *
     * @param  array<string, mixed>  $doc
     * @param  list<string>  $defaultEnvKeys
     * @param  list<string>  $errors
     */
    private function validateEnvLayering(array $doc, string $file, bool $isPatch, array $defaultEnvKeys, array &$errors): void
    {
        $containers = $doc['spec']['template']['spec']['containers'] ?? [];
        if (! is_array($containers) || $containers === []) {
            return;
        }

        $isPrimaryWorkload = ! $isPatch && (string) ($doc['metadata']['name'] ?? '') === '${name}';

        if ($isPrimaryWorkload && is_array($containers[0] ?? null)) {
            $envFrom = (array) ($containers[0]['envFrom'] ?? []);
            $defaultsIdx = null;
            $customCmIdx = null;
            $customSecretIdx = null;

            foreach ($envFrom as $idx => $ref) {
                if (! is_array($ref)) {
                    continue;
                }
                if (($ref['configMapRef']['name'] ?? null) === '${defaults_configmap}') {
                    $defaultsIdx = $idx;
                }
                if (($ref['configMapRef']['name'] ?? null) === '${custom_env_configmap}') {
                    $customCmIdx = $idx;
                }
                if (($ref['secretRef']['name'] ?? null) === '${custom_env_secret}') {
                    $customSecretIdx = $idx;
                }
            }

            if ($customCmIdx === null || $customSecretIdx === null) {
                $errors[] = "Manifest '{$file}' primary container must mount \${custom_env_configmap} and \${custom_env_secret} in envFrom.";
            }

            if ($defaultEnvKeys !== [] && ($defaultsIdx === null || ($customCmIdx !== null && $defaultsIdx > $customCmIdx) || ($customSecretIdx !== null && $defaultsIdx > $customSecretIdx))) {
                $errors[] = "Manifest '{$file}' must mount \${defaults_configmap} in envFrom before \${custom_env_configmap} and \${custom_env_secret}.";
            }
        }

        if ($defaultEnvKeys !== []) {
            foreach ($containers as $container) {
                if (! is_array($container)) {
                    continue;
                }
                foreach ((array) ($container['env'] ?? []) as $envVar) {
                    $varName = is_array($envVar) ? (string) ($envVar['name'] ?? '') : '';
                    if ($varName !== '' && in_array($varName, $defaultEnvKeys, true)) {
                        $errors[] = "Manifest '{$file}' defines '{$varName}' inline in env:, which shadows Layer 1 settings/env and blocks custom overrides.";
                    }
                }
            }
        }
    }
}
