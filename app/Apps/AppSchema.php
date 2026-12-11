<?php

namespace App\Apps;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Enforces `app.yaml` schema integrity, placeholder allow-lists, and
 * manifest safety refusals (ADR 0048).
 */
final class AppSchema
{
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
        $this->validateManifests($spec, $community, $errors);

        return new ValidationResult($errors, $warnings);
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
            } elseif (! is_array($engines) || $engines === [] || array_diff($engines, CommonsAllocator::DATABASE_ENGINES) !== []) {
                $errors[] = 'requires.database.engines must list one or more of: '.implode(', ', CommonsAllocator::DATABASE_ENGINES).'.';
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
