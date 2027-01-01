<?php

namespace App\Apps;

use App\Apps\Commons\CommonsClaims;
use App\Data\ResourceRef;
use App\Enums\ClusterTool;
use App\Services\BackupSchedule;
use App\Services\CertificateMethod;
use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Labels;
use Closure;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\Vocabulary;
use RuntimeException;
use Throwable;

/**
 * Orchestrates declarative data-app installation, zero-drift live updates,
 * safe resource pruning, capability wiring, and removal.
 */
final class AppLifecycleManager
{
    public const int MAX_EXTRA_ADDRESSES = 5;

    public function __construct(
        private readonly AppSchema $schema = new AppSchema,
        private readonly ManifestRenderer $renderer = new ManifestRenderer,
        private readonly AppSpecStore $specStore = new AppSpecStore,
        private readonly AppSecretGenerator $secretGenerator = new AppSecretGenerator,
        private readonly OidcDiscovery $oidcDiscovery = new OidcDiscovery,
        private readonly CommonsAllocator $commonsAllocator = new CommonsAllocator,
        private readonly HostClaims $hostClaims = new HostClaims,
        private readonly ?InstalledDataApps $installedDataApps = null,
        private readonly PlexCommonsPackage $plexCommons = new PlexCommonsPackage,
        private readonly OwnBrowser $ownBrowser = new OwnBrowser,
    ) {}

    /**
     * @param  array<string, string>  $customEnv
     * @param  array<string, string>  $customEnvSecrets
     * @param  array<string, mixed>  $oidcCredentials
     * @return array{namespace: string, instance: string, host: string, version: string, specConfigMap: string, appliedResources: list<array{kind: string, name: string, namespace: string}>, prunedResources: list<string>, ports: list<array{ports: string, protocol: string}>}
     */
    public function install(
        Kubectl $kubectl,
        AppSpec $spec,
        RenderContext $context,
        array $customEnv = [],
        array $customEnvSecrets = [],
        array $oidcCredentials = [],
        bool $requireDigests = true,
        bool $community = false,
        ?Closure $progress = null,
        bool $verifyPlatformHealth = true,
        bool $register = true,
        ?array $aliasHosts = null,
    ): array {
        $progress ??= static function (string $step): void {};
        $validation = $this->schema->validate($spec, community: $community, requireDigests: $requireDigests);
        if (! $validation->isValid()) {
            throw new InvalidArgumentException("Invalid app '{$spec->slug}': ".implode('; ', $validation->errors));
        }

        $namespace = AppNamespace::for($spec, $context->guestToken);
        $instance = $context->instance;
        $labels = $this->labels($spec, $instance);
        $specCmName = $this->specStore->configMapName($spec, $instance);
        $previous = $this->specStore->load($kubectl, $namespace, $specCmName);
        /** @var list<array{kind: string, name: string, namespace: string}> $previousRefs */
        $previousRefs = is_array($previous['meta']['appliedResources'] ?? null)
            ? $previous['meta']['appliedResources']
            : [];

        // An update keeps the extra addresses the install already answers on, unless told which to have.
        $aliasHosts ??= $context->aliasHosts !== []
            ? $context->aliasHosts
            : RenderContext::savedAliasHosts([], is_array($previous['meta'] ?? null) ? $previous['meta'] : []);
        $context = $context->withAliasHosts($this->extraAddresses($aliasHosts, $context->host));

        // An update keeps the limits the owner gave its parts.
        $partLimits = PartLimits::saved(is_array($previous['meta'] ?? null) ? $previous['meta'] : []);

        // Before anything is created: a host another app or project serves stops the install.
        $this->hostClaims->assertFree($kubectl, $spec, $instance, [
            $context->host,
            ...array_values($context->hosts),
            ...$spec->reservedExtraHosts($context->host, $context->hosts),
            ...$context->aliasHosts,
        ]);

        // Before creating a Namespace: check capability dependencies (ADR 0054).
        $this->checkAppDependencies($kubectl, $spec, $oidcCredentials, $progress);

        // Before anything is created: an app already running keeps running on the storage it has.
        if ($previous === null && $context->environment !== 'local') {
            $this->commonsAllocator->assertFilesReachable($kubectl, $spec, $context->bindings, array_merge($spec->defaultInputs(), $context->inputs));
        }

        // Before anything is created: an address this server can't get a certificate for stops the install.
        $certResolver = $context->isLocal() ? $context->certResolver : app(CertificateMethod::class)->for($kubectl, $context->allHosts(), installed: $previous !== null);

        // Critical platform packages verify existing workloads are healthy before mutating on an update (ADR 0048 Decision 3).
        if ($verifyPlatformHealth && $previous !== null && $spec->isPlatformPackage()) {
            $progress('Verifying platform component health before updating...');
            $this->assertPlatformWorkloadsHealthy($kubectl, $spec, $previousRefs);
        }

        $kubectl->apply(json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Namespace',
            'metadata' => ['name' => $namespace],
        ]) ?: '');

        $plexState = null;
        if ($this->plexCommons->isPlexPackage($spec, $namespace)) {
            $plexState = $this->plexCommons->prepare($kubectl, $spec, $context, $progress);
            $context = $plexState['context'];
        }

        // Ensure Layer 2 custom env overlay ConfigMap + Secret always exist (empty-safe) without clobbering existing keys.
        $this->syncCustomEnvOverlay($kubectl, $namespace, $spec, $instance, $customEnv, $customEnvSecrets, $labels);

        $effectiveInputs = array_merge($spec->defaultInputs(), $context->inputs);

        $progress('Preparing its settings and generated credentials...');
        // Ensure Layer 3 generated credentials exist idempotently.
        if ($spec->secrets !== []) {
            $this->secretGenerator->sync(
                $kubectl,
                $namespace,
                $spec,
                $instance,
                $labels,
                $effectiveInputs,
                $context->cluster,
            );
        }

        // In a rented space an app that needs a browser runs its own: renters never share the Commons one.
        $requested = $context->bindings;
        $rented = $context->guestToken !== null && $context->guestToken !== '';
        if ($rented && (OwnBrowser::isBound($requested) || $this->commonsAllocator->wantsBrowser($spec, $requested, $effectiveInputs))) {
            $progress('Setting up a browser of its own...');
            $requested[OwnBrowser::KEY] = $this->ownBrowser->bind($kubectl, $spec, $instance, $namespace, $labels);
        }

        $needs = $this->commonsAllocator->needs($spec, $requested, $effectiveInputs);
        if ($needs !== []) {
            $progress('Creating its logins on Plex Commons ('.implode(', ', $needs).')...');
        }
        // Create the Commons database login and Redis index the app requires, after its credentials Secret exists.
        $bindings = $this->commonsAllocator->allocate($kubectl, $spec, $namespace, $instance, $requested, $context->environment === 'local', $effectiveInputs);

        // Write external backing service password Secrets without storing plaintext passwords in the ConfigMap.
        $cleanBindings = $this->syncExternalServiceSecrets($kubectl, $namespace, $spec, $instance, $bindings, $labels);

        // Pre-boot OIDC provisioning (e.g. Outline).
        if ($spec->requiresPreBootOidc()) {
            $oidcSecretName = $spec->tokenName('oidc', $instance);
            $existingOidc = $kubectl->get(new ResourceRef('Secret', $oidcSecretName, $namespace));
            if ($existingOidc === null || empty($existingOidc['data'])) {
                $provider = (string) ($oidcCredentials['provider'] ?? 'external');
                if ($oidcCredentials === [] || (($oidcCredentials['client_id'] ?? '') === '' && $provider === 'external')) {
                    throw new RuntimeException("{$spec->name} requires an OIDC provider before boot. Supply OIDC credentials via --inputs-file or install Zitadel first.");
                }
                $this->wireOidc($kubectl, $spec, $instance, $namespace, $context->host, $provider, $oidcCredentials, restart: false);
            }
        }

        $effectiveContext = new RenderContext(
            host: $context->host,
            instance: $context->instance,
            environment: $context->environment,
            inputs: $context->inputs,
            cluster: $context->cluster,
            bindings: $cleanBindings,
            volumeSizes: $context->volumeSizes,
            hosts: $context->hosts,
            aliasHosts: $context->aliasHosts,
            vpnOnly: $context->vpnOnly,
            proxied: $context->proxied,
            guestToken: $context->guestToken,
            plexNamespace: $context->plexNamespace,
            vpnMiddleware: $context->vpnMiddleware,
            forwardAuthMiddleware: $context->forwardAuthMiddleware,
            includeDigests: $context->includeDigests,
            clusterType: $context->clusterType,
            cloudProvider: $context->cloudProvider,
            secretChecksums: $this->loginSecretChecksums($kubectl, $namespace, $cleanBindings),
            partLimits: $partLimits,
            certResolver: $certResolver,
        );

        $setupSteps = $spec->setupSteps();
        $setupJobName = $spec->tokenName('setup', $instance);
        if ($setupSteps !== []) {
            // Kubernetes Jobs have an immutable pod template, so recreate cleanly on update/reinstall.
            $kubectl->delete(new ResourceRef('Job', $setupJobName, $namespace));
        }

        $rendered = $this->renderer->render($spec, $effectiveContext);
        $this->assertTraefikMiddlewaresSupported($kubectl, $spec, $rendered);
        // In a rented space, a version larger than the space's plan is refused before any of it is applied.
        $tooBig = app(GuestSpace::class)->whyTooBig($kubectl, $namespace, $rendered->documents, $spec->slug, $instance);
        if ($tooBig !== null) {
            throw new RuntimeException($tooBig);
        }
        $progress('Applying its manifests...');
        $serverSide = $spec->isPlatformPackage() || strlen($rendered->yaml) > 200_000;
        $applyResult = $kubectl->apply($rendered->yaml, $namespace, serverSide: $serverSide);
        if (! $applyResult->ok) {
            throw new RuntimeException("Failed applying manifests for '{$spec->slug}': {$applyResult->error}");
        }

        if ($setupSteps !== []) {
            $progress('Running post-install setup steps...');
            $waitResult = $kubectl->waitForJob($namespace, $setupJobName);
            if (! $waitResult->ok) {
                throw new RuntimeException("Setup steps failed for '{$spec->slug}': {$waitResult->error}");
            }

            if ($spec->restartsAfterSetup()) {
                $progress('Restarting it so what the setup steps set takes effect...');
                foreach ($rendered->documents as $document) {
                    if (($document['kind'] ?? null) !== 'Deployment') {
                        continue;
                    }
                    $deployment = (string) ($document['metadata']['name'] ?? '');
                    $restart = $kubectl->rolloutRestart($namespace, $deployment);
                    $ready = $restart->ok ? $kubectl->rolloutStatus($namespace, $deployment, 300) : $restart;
                    if (! $ready->ok) {
                        throw new RuntimeException("'{$spec->slug}' did not come back after its setup steps: {$ready->error}");
                    }
                }
            }
        }

        $appliedRefs = $rendered->appliedResourceRefs($namespace);
        if ($verifyPlatformHealth && $spec->isPlatformPackage()) {
            $progress('Verifying platform component rollout health...');
            $this->verifyPlatformRollouts($kubectl, $spec, $appliedRefs);
        }
        $prunedRefs = $previousRefs !== []
            ? $this->specStore->diffPrunableResources($previousRefs, $appliedRefs)
            : [];

        if ($prunedRefs !== []) {
            $kubectl->delete(...$prunedRefs);
        }

        $this->specStore->save($kubectl, $namespace, $spec, $instance, [
            'version' => $spec->version,
            'inputs' => $context->inputs,
            'bindings' => $cleanBindings,
            'clusterType' => $context->clusterType,
            'cloudProvider' => $context->cloudProvider,
            'aliasHosts' => $context->aliasHosts,
            'appliedResources' => $appliedRefs,
        ] + array_filter([
            // Set by app:takeover: the install's own CI updates it from its package (ADR 0060).
            AppSpecStore::DEPLOYS_FROM => is_string($previous['meta'][AppSpecStore::DEPLOYS_FROM] ?? null)
                ? $previous['meta'][AppSpecStore::DEPLOYS_FROM]
                : null,
            PartLimits::META => $partLimits,
            PartLimits::PACKAGE_META => $partLimits === [] ? [] : PartLimits::packageLimits(
                array_values($this->renderer->render($spec, $effectiveContext->withPartLimits([]))->documents), $instance, $partLimits,
            ),
        ]), $labels);

        $registryMeta = [
            'host' => $context->host,
            'namespace' => $namespace,
            'source' => 'data',
            'version' => $spec->version,
            'spec_configmap' => $specCmName,
            'aliases' => $context->aliasHosts,
        ];
        if ($spec->appVersion !== null) {
            $registryMeta['app_version'] = $spec->appVersion;
        }
        if ($context->guestToken !== null && $context->guestToken !== '') {
            $registryMeta['guest'] = $context->guestToken;
        }

        // Off for a deploy-only credential: it can't write the shared registry, and the
        // install's own record (the spec ConfigMap above) already holds the new version.
        if ($register) {
            ToolRegistry::on($kubectl)->registerSlug($spec->slug, $registryMeta, $instance);
        }

        if (array_key_exists('oidc_provider', $spec->provides)) {
            $this->captureZitadelMachinePat($kubectl, $namespace, $spec, $instance, $context->host);
        }

        if (array_key_exists('secrets_backend', $spec->provides)) {
            $this->bootstrapOpenBao($kubectl, $namespace, $spec, $instance);
        }

        if ($plexState !== null) {
            $this->plexCommons->finalize($kubectl, $plexState['spec'], $plexState['enabled'], $progress);
        }

        if ($register) {
            $this->refreshBackupSchedule($kubectl, $namespace);
        }

        return [
            'namespace' => $namespace,
            'instance' => $instance,
            'host' => $context->host,
            'version' => $spec->version,
            'specConfigMap' => $specCmName,
            'appliedResources' => $appliedRefs,
            'prunedResources' => array_map(static fn (ResourceRef $ref): string => $ref->ref(), $prunedRefs),
            'ports' => $spec->firewallPortSpecs(),
        ];
    }

    /**
     * Sets the extra addresses an install answers on, beside its main one. Only its Ingresses are
     * applied again, so no part of the app restarts.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $row
     * @param  list<string>  $aliasHosts
     * @return list<string> the extra addresses the install now has
     */
    public function setExtraAddresses(Kubectl $kubectl, AppSpec $spec, array $meta, array $row, string $environment, array $aliasHosts): array
    {
        $host = (string) ($row['host'] ?? '');
        $instance = (string) ($row['instance'] ?? '');
        $context = RenderContext::forInstall($spec, $row, $meta, $environment);
        $namespace = is_string($row['namespace'] ?? null) && $row['namespace'] !== ''
            ? (string) $row['namespace']
            : AppNamespace::for($spec, $context->guestToken);
        $aliasHosts = $this->extraAddresses($aliasHosts, $host);

        $this->hostClaims->assertFree($kubectl, $spec, $instance, $aliasHosts);
        $context = $context->withAliasHosts($aliasHosts);
        if (! $context->isLocal()) {
            $context = $context->withCertResolver(app(CertificateMethod::class)->for($kubectl, $context->allHosts()));
        }

        $ingresses = array_values(array_filter(
            $this->renderer->render($spec, $context)->documents,
            static fn (array $document): bool => ($document['kind'] ?? '') === 'Ingress',
        ));
        $served = [];
        foreach ($ingresses as $ingress) {
            foreach ((array) ($ingress['spec']['rules'] ?? []) as $rule) {
                $served[] = strtolower((string) ($rule['host'] ?? ''));
            }
        }
        if (array_diff($aliasHosts, $served) !== []) {
            throw new RuntimeException("{$spec->name} sets up its own address, so it can't answer on another one.");
        }

        foreach ($ingresses as $ingress) {
            $applied = $kubectl->apply(json_encode($ingress) ?: '', $namespace);
            if (! $applied->ok) {
                throw new RuntimeException("The addresses of {$spec->name} could not be changed: {$applied->error}");
            }
        }

        $this->specStore->save($kubectl, $namespace, $spec, $instance, ['aliasHosts' => $aliasHosts] + $meta, $this->labels($spec, $instance));
        if (ToolRegistry::on($kubectl)->hasSlug($spec->slug, $instance)) {
            ToolRegistry::on($kubectl)->registerSlug($spec->slug, ['aliases' => $aliasHosts], $instance);
        }

        return $aliasHosts;
    }

    /**
     * Moves an install to a new main address. Its parts, data and logins keep their names; the app
     * is applied again so what it reads about its own address is right.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $row
     * @return array{host: string, aliasHosts: list<string>}
     */
    public function moveToAddress(Kubectl $kubectl, AppSpec $spec, array $meta, array $row, string $environment, string $newHost, bool $keepOld = false, ?Closure $progress = null): array
    {
        $oldHost = (string) ($row['host'] ?? '');
        $aliasHosts = array_filter(RenderContext::savedAliasHosts($row, $meta), static fn (string $host): bool => $host !== $newHost);
        if ($keepOld && $oldHost !== '') {
            $aliasHosts[] = $oldHost;
        }
        $aliasHosts = $this->extraAddresses(array_values($aliasHosts), $newHost);

        $this->install(
            kubectl: $kubectl,
            spec: $spec,
            context: RenderContext::forInstall($spec, $row, $meta, $environment, $newHost),
            requireDigests: false,
            progress: $progress,
            aliasHosts: $aliasHosts,
        );

        return ['host' => $newHost, 'aliasHosts' => $aliasHosts];
    }

    /**
     * Removes a data app safely: drops stateless resources unconditionally, preserves
     * PVCs and Secrets when $keepData is true, and never drops external DBs/Redis/S3.
     *
     * @return array{deleted: list<string>, keptData: bool, commonsTenants: list<string>, skippedExternalServices: list<string>, ports: list<array{ports: string, protocol: string}>}
     */
    public function remove(
        Kubectl $kubectl,
        string $slug,
        string $instance,
        string $namespace,
        ?string $specConfigMap,
        bool $keepData = false,
    ): array {
        $loaded = $specConfigMap !== null && $specConfigMap !== ''
            ? $this->specStore->load($kubectl, $namespace, $specConfigMap)
            : null;

        /** @var list<array{kind: string, name: string, namespace: string}> $appliedRefs */
        $appliedRefs = is_array($loaded['meta']['appliedResources'] ?? null)
            ? $loaded['meta']['appliedResources']
            : [];
        /** @var array<string, array<string, mixed>> $bindings */
        $bindings = is_array($loaded['meta']['bindings'] ?? null)
            ? $loaded['meta']['bindings']
            : [];

        $hasSibling = null;
        $toDelete = [];
        foreach ($appliedRefs as $ref) {
            $kind = $ref['kind'];
            $isData = in_array($kind, AppSpecStore::PROTECTED_KINDS, true);
            if ($keepData && $isData) {
                continue;
            }
            if ($kind === 'ClusterRole' && ($instance === '' || ! str_ends_with($ref['name'], "-{$instance}"))) {
                $hasSibling ??= collect(ToolRegistry::on($kubectl)->entriesBySlug($slug))
                    ->contains(fn (array $entry): bool => (string) ($entry['instance'] ?? '') !== $instance);
                if ($hasSibling) {
                    continue;
                }
            }
            $toDelete[] = new ResourceRef($kind, $ref['name'], $ref['namespace']);

            if (! $keepData && $kind === 'StatefulSet') {
                array_push($toDelete, ...$this->statefulSetClaims($kubectl, $ref['namespace'], $ref['name']));
            }
        }

        if ($specConfigMap !== null && $specConfigMap !== '') {
            $toDelete[] = new ResourceRef('ConfigMap', $specConfigMap, $namespace);
        }

        if (! $keepData && $loaded !== null) {
            $spec = $loaded['spec'];
            $toDelete[] = new ResourceRef('ConfigMap', $spec->tokenName('custom', $instance), $namespace);
            $toDelete[] = new ResourceRef('Secret', $spec->tokenName('custom', $instance), $namespace);
            $toDelete[] = new ResourceRef('Secret', $spec->credentialsSecretName($instance), $namespace);
            $toDelete[] = new ResourceRef('Secret', $spec->tokenName('oidc', $instance), $namespace);
            $toDelete[] = new ResourceRef('Secret', $spec->tokenName('smtp', $instance), $namespace);
        }

        if ($toDelete !== []) {
            $this->letGoOfVolumes($kubectl, $toDelete);
            $kubectl->delete(...$toDelete);
        }

        $skippedExternalServices = [];

        foreach ($bindings as $service => $binding) {
            if (($binding['source'] ?? 'commons') === 'external') {
                $skippedExternalServices[] = $service;
            }
        }

        ToolRegistry::on($kubectl)->unregisterSlug($slug, $instance);
        $this->refreshBackupSchedule($kubectl, $namespace);

        return [
            'deleted' => array_map(static fn (ResourceRef $ref): string => $ref->ref(), $toDelete),
            'keptData' => $keepData,
            'commonsTenants' => CommonsClaims::fromBindings($bindings),
            'skippedExternalServices' => $skippedExternalServices,
            'ports' => $loaded !== null ? $loaded['spec']->firewallPortSpecs() : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{secret: string, redirectUri: ?string, data: array<string, string>}
     */
    public function wireOidc(
        Kubectl $kubectl,
        AppSpec $spec,
        string $instance,
        string $namespace,
        string $host,
        string $provider,
        array $credentials,
        bool $restart = true,
        bool $ssoOnly = false,
    ): array {
        $oidcConfig = (array) ($spec->wiring['oidc'] ?? []);
        $secretName = $spec->tokenName('oidc', $instance);
        $vars = (array) ($oidcConfig['vars'] ?? [
            'client_id' => 'OIDC_CLIENT_ID',
            'client_secret' => 'OIDC_CLIENT_SECRET',
            'issuer' => 'OIDC_ISSUER',
            'auth_url' => 'OIDC_AUTH_URI',
            'token_url' => 'OIDC_TOKEN_URI',
            'userinfo_url' => 'OIDC_USERINFO_URI',
        ]);

        if ($provider === 'zitadel') {
            $ssoHost = rtrim((string) ($credentials['sso_host'] ?? ''), '/');
            $endpoints = [
                'issuer' => "https://{$ssoHost}",
                'auth_url' => "https://{$ssoHost}/oauth/v2/authorize",
                'token_url' => "https://{$ssoHost}/oauth/v2/token",
                'userinfo_url' => "https://{$ssoHost}/oidc/v1/userinfo",
                'end_session_url' => "https://{$ssoHost}/oidc/v1/end_session",
            ];
        } else {
            $overrides = array_filter([
                'auth_url' => (string) ($credentials['auth_url'] ?? ''),
                'token_url' => (string) ($credentials['token_url'] ?? ''),
                'userinfo_url' => (string) ($credentials['userinfo_url'] ?? ''),
                'end_session_url' => (string) ($credentials['end_session_url'] ?? ''),
            ], static fn (string $v): bool => $v !== '');

            $endpoints = $this->oidcDiscovery->discover((string) ($credentials['issuer_url'] ?? ''), $overrides);
        }

        $values = [
            'client_id' => (string) ($credentials['client_id'] ?? ''),
            'client_secret' => (string) ($credentials['client_secret'] ?? ''),
            ...$endpoints,
            // For apps that take the discovery document's URL (Documenso) or their own full
            // callback URL rather than building them.
            'well_known' => ($endpoints['issuer'] ?? '') !== '' ? rtrim((string) $endpoints['issuer'], '/').'/.well-known/openid-configuration' : '',
            'callback_url' => (string) $this->oidcDiscovery->redirectUri($host, $spec),
        ];

        $data = [];
        foreach ((array) ($oidcConfig['static'] ?? []) as $staticKey => $staticVal) {
            $data[(string) $staticKey] = (string) $staticVal;
        }
        if ($ssoOnly) {
            foreach ((array) ($oidcConfig['sso_only_vars'] ?? []) as $ssoKey => $ssoVal) {
                $data[(string) $ssoKey] = (string) $ssoVal;
            }
        }
        foreach ($vars as $logicalKey => $envName) {
            if (isset($values[$logicalKey]) && $values[$logicalKey] !== '') {
                $data[(string) $envName] = $values[$logicalKey];
            }
        }

        $kubectl->putSecret($namespace, $secretName, $data, $this->labels($spec, $instance));

        if ($restart) {
            $this->restartComponents($kubectl, $spec, $instance, $namespace);
        }

        return [
            'secret' => $secretName,
            'redirectUri' => $this->oidcDiscovery->redirectUri($host, $spec),
            'data' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $smtp
     * @return array{secret: string, data: array<string, string>}
     */
    public function wireSmtp(
        Kubectl $kubectl,
        AppSpec $spec,
        string $instance,
        string $namespace,
        array $smtp,
        bool $restart = true,
    ): array {
        $smtpConfig = (array) ($spec->wiring['smtp'] ?? []);
        $mode = (string) ($smtpConfig['mode'] ?? 'env');
        $secretName = $spec->tokenName('smtp', $instance);
        $data = [];

        // `static` sits beside `vars` or, in a signed release, inside it, so both places are read.
        $static = (array) ($smtpConfig['static'] ?? []) + (array) ($smtpConfig['vars']['static'] ?? []);
        foreach ($static as $k => $v) {
            $data[(string) $k] = (string) $v;
        }

        $host = (string) ($smtp['host'] ?? '');
        $port = (string) ($smtp['port'] ?? '465');
        $user = (string) ($smtp['user'] ?? '');
        $password = (string) ($smtp['password'] ?? '');
        $from = (string) ($smtp['from'] ?? $user);

        if ($mode === 'email_url') {
            $key = (string) ($smtpConfig['url_key'] ?? 'EMAIL_URL');
            $encodedUser = rawurlencode($user);
            $encodedPass = rawurlencode($password);
            $data[$key] = "smtp+ssl://{$encodedUser}:{$encodedPass}@{$host}:{$port}";
            // The URL holds the login; the sender address still has its own variable.
            $fromKey = (string) ($smtpConfig['vars']['from'] ?? '');
            if ($fromKey !== '' && $from !== '') {
                $data[$fromKey] = $from;
            }
        } else {
            $vars = (array) ($smtpConfig['vars'] ?? [
                'host' => 'SMTP_HOST',
                'port' => 'SMTP_PORT',
                'user' => 'SMTP_USER',
                'password' => 'SMTP_PASS',
                'from' => 'SMTP_FROM',
            ]);
            $hostPort = $host !== '' ? "{$host}:{$port}" : '';
            $map = compact('host', 'port', 'user', 'password', 'from') + ['host_port' => $hostPort];
            foreach ($vars as $logicalKey => $envName) {
                if (isset($map[$logicalKey]) && $map[$logicalKey] !== '') {
                    $data[(string) $envName] = $map[$logicalKey];
                }
            }
        }

        $kubectl->putSecret($namespace, $secretName, $data, $this->labels($spec, $instance));

        if ($restart) {
            $this->restartComponents($kubectl, $spec, $instance, $namespace);
        }

        return [
            'secret' => $secretName,
            'data' => $data,
        ];
    }

    /**
     * Resolves bootstrap credentials declared in `app.yaml` `access:` without exposing secret values to logs.
     *
     * @param  array<string, mixed>  $inputs
     * @return array<string, string>|null
     */
    public function resolveAccessCredentials(
        Kubectl $kubectl,
        string $namespace,
        AppSpec $spec,
        string $instance,
        array $inputs = [],
    ): ?array {
        $access = $spec->access;
        if ($access === []) {
            return null;
        }

        $credentials = [];
        $effectiveInputs = array_merge($spec->defaultInputs(), $inputs);
        $secretCache = [];

        $readSecretKey = function (string $secretName, string $key) use ($kubectl, $namespace, $spec, $instance, &$secretCache): ?string {
            $resolvedSecret = strtr($secretName, [
                '${credentials_secret}' => $spec->credentialsSecretName($instance),
                '${name}' => $spec->resourceStem($instance),
            ]);
            if (preg_match('/^\$\{secret:([A-Za-z0-9_.-]+)\.name\}$/', $resolvedSecret) === 1) {
                $resolvedSecret = $spec->credentialsSecretName($instance);
            }

            if (! array_key_exists($resolvedSecret, $secretCache)) {
                $secret = $kubectl->get(new ResourceRef('Secret', $resolvedSecret, $namespace));
                $decoded = [];
                foreach ((array) ($secret['data'] ?? []) as $k => $v) {
                    $val = base64_decode((string) $v, true);
                    if ($val !== false) {
                        $decoded[(string) $k] = $val;
                    }
                }
                $secretCache[$resolvedSecret] = $decoded;
            }

            $value = $secretCache[$resolvedSecret][$key] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        };

        if (is_string($access['username'] ?? null) && trim($access['username']) !== '') {
            $username = preg_replace_callback(
                '/\$\{input:([A-Za-z0-9_.-]+)\}/',
                static fn (array $m): string => (string) ($effectiveInputs[$m[1]] ?? ''),
                trim($access['username']),
            ) ?? '';
            if ($username !== '') {
                $credentials['username'] = $username;
            }
        }

        if (is_array($access['username_secret'] ?? null)) {
            $secName = (string) ($access['username_secret']['name'] ?? '${credentials_secret}');
            $secKey = (string) ($access['username_secret']['key'] ?? '');
            if ($secKey !== '') {
                $value = $readSecretKey($secName, $secKey);
                if ($value !== null) {
                    $credentials['username'] = $value;
                }
            }
        }

        if (is_array($access['password_secret'] ?? null)) {
            $secName = (string) ($access['password_secret']['name'] ?? '${credentials_secret}');
            $secKey = (string) ($access['password_secret']['key'] ?? '');
            if ($secKey !== '') {
                $value = $readSecretKey($secName, $secKey);
                if ($value !== null) {
                    $credentials['password'] = $value;
                }
            }
        }

        return $credentials !== [] ? $credentials : null;
    }

    /** Undo wireSmtp() or wireOidc(): delete the app's `smtp` or `oidc` Secret and restart every component. */
    public function unwire(Kubectl $kubectl, AppSpec $spec, string $instance, string $namespace, string $capability): void
    {
        $kubectl->delete(new ResourceRef('Secret', $spec->tokenName($capability, $instance), $namespace));
        $this->restartComponents($kubectl, $spec, $instance, $namespace);
    }

    /**
     * Deletes the finished pods that still mount a volume about to go, such as the last nightly
     * backup's. Kubernetes keeps a volume for as long as any pod names it, even one that ended, so
     * the removal would wait for it until it times out. Their Jobs stay, so what ran is still known.
     *
     * @param  list<ResourceRef>  $toDelete
     */
    private function letGoOfVolumes(Kubectl $kubectl, array $toDelete): void
    {
        $claims = [];
        foreach ($toDelete as $ref) {
            if ($ref->kind === 'PersistentVolumeClaim') {
                $claims[$ref->namespace][] = $ref->name;
            }
        }

        foreach ($claims as $namespace => $names) {
            $finished = [];
            foreach ((array) (($kubectl->raw(['get', 'pods', '-n', $namespace, '-o', 'json'])->json() ?? [])['items'] ?? []) as $pod) {
                $mounted = array_column(array_column((array) ($pod['spec']['volumes'] ?? []), 'persistentVolumeClaim'), 'claimName');
                if (in_array($pod['status']['phase'] ?? '', ['Succeeded', 'Failed'], true) && array_intersect($mounted, $names) !== []) {
                    $finished[] = new ResourceRef('Pod', (string) $pod['metadata']['name'], $namespace);
                }
            }
            if ($finished !== []) {
                $kubectl->delete(...$finished);
            }
        }
    }

    /**
     * @param  list<string>  $aliasHosts
     * @return list<string> tidied, without the main address
     */
    private function extraAddresses(array $aliasHosts, string $host): array
    {
        $aliasHosts = array_values(array_unique(array_filter(
            array_map(static fn (string $alias): string => strtolower(trim($alias)), $aliasHosts),
            static fn (string $alias): bool => $alias !== '' && $alias !== strtolower($host),
        )));

        if (count($aliasHosts) > self::MAX_EXTRA_ADDRESSES) {
            throw new RuntimeException('An app can have '.self::MAX_EXTRA_ADDRESSES.' extra addresses at most. Remove one first.');
        }

        return $aliasHosts;
    }

    /**
     * Keep the nightly backup's list of what to back up in step with what is installed. Never
     * fails the install or removal: a stale list is reported by the next backup run.
     */
    private function refreshBackupSchedule(Kubectl $kubectl, string $namespace): void
    {
        try {
            app(BackupSchedule::class)->refreshIfScheduled($kubectl->prefix());

            // A renter's own backup, in their space, covers what is installed there too.
            if (str_starts_with($namespace, GuestSpace::PREFIX)) {
                app(GuestBackup::class)->refreshIfScheduled($kubectl->prefix(), substr($namespace, strlen(GuestSpace::PREFIX)));
            }
        } catch (Throwable) {
            // The install itself succeeded; the backup names anything it can't reach.
        }
    }

    /**
     * Best-effort capture of Zitadel's first-instance machine PAT from its pat-reader sidecar
     * into `{credentials_secret}[machine-pat]` so operational `sso:*` commands can manage Zitadel.
     */
    private function captureZitadelMachinePat(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, string $host): void
    {
        $secretName = $spec->credentialsSecretName($instance);
        $secret = $kubectl->get(new ResourceRef('Secret', $secretName, $namespace));
        $encoded = $secret['data']['machine-pat'] ?? null;
        if (is_string($encoded) && $encoded !== '' && base64_decode($encoded, true) !== '') {
            return;
        }

        $deployment = $spec->tokenName('name', $instance);
        $pods = $kubectl->raw(['get', 'pod', '-n', $namespace, '-l', "app={$deployment}", '-o', 'name', '--no-headers']);
        if (! $pods->ok || trim($pods->output) === '') {
            return;
        }

        $pod = trim((string) strtok(trim($pods->output), "\n"));
        if ($pod === '') {
            return;
        }

        $patResult = $kubectl->exec($namespace, $pod, ['cat', '/machinekey/pat.txt'], container: 'pat-reader');
        $pat = trim($patResult->output);
        if (! $patResult->ok || $pat === '') {
            return;
        }

        $kubectl->patchSecret($namespace, $secretName, array_filter([
            'machine-pat' => $pat,
            'admin-email' => $secret['data']['admin-email'] ?? null ? null : $host,
        ], static fn (?string $v): bool => $v !== null));
    }

    /**
     * Best-effort idempotent bootstrap for an OpenBao data-app install: initializes and unseals
     * OpenBao via `bao` inside its pod and persists `root-token` + `unseal-key` into `{credentials_secret}`.
     */
    private function bootstrapOpenBao(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance): void
    {
        $secretName = $spec->credentialsSecretName($instance);
        $secret = $kubectl->get(new ResourceRef('Secret', $secretName, $namespace));
        $data = is_array($secret['data'] ?? null) ? $secret['data'] : [];

        if (is_string($data['root-token'] ?? null) && $data['root-token'] !== ''
            && is_string($data['unseal-key'] ?? null) && $data['unseal-key'] !== '') {
            return;
        }

        $deployment = $spec->tokenName('name', $instance);
        $pods = $kubectl->raw(['get', 'pod', '-n', $namespace, '-l', "app={$deployment}", '-o', 'name', '--no-headers']);
        $pod = trim((string) strtok(trim($pods->output), "\n"));
        if (! $pods->ok || $pod === '') {
            return;
        }

        $statusRes = $kubectl->exec($namespace, $pod, ['sh', '-c', 'BAO_ADDR=http://127.0.0.1:8200 bao status -format=json']);
        $status = json_decode($statusRes->output, true);
        if (! is_array($status) || ($status['initialized'] ?? false) === true) {
            return;
        }

        $initRes = $kubectl->exec($namespace, $pod, ['sh', '-c', 'BAO_ADDR=http://127.0.0.1:8200 bao operator init -key-shares=1 -key-threshold=1 -format=json']);
        $init = json_decode($initRes->output, true);
        $rootToken = is_array($init) ? ($init['root_token'] ?? null) : null;
        $unsealKey = is_array($init) ? ($init['unseal_keys_b64'][0] ?? $init['keys'][0] ?? null) : null;
        if (! $initRes->ok || ! is_string($rootToken) || $rootToken === '' || ! is_string($unsealKey) || $unsealKey === '') {
            return;
        }

        $kubectl->patchSecret($namespace, $secretName, [
            'root-token' => $rootToken,
            'unseal-key' => $unsealKey,
        ]);

        $kubectl->exec($namespace, $pod, ['sh', '-c', 'BAO_ADDR=http://127.0.0.1:8200 bao operator unseal '.escapeshellarg($unsealKey)]);
    }

    /**
     * The volumes a StatefulSet's volumeClaimTemplates made (`<template>-<statefulset>-<n>`).
     * Kubernetes creates them, so they are never among the applied resources and would outlive
     * the app, leaving old data (and its old passwords) for the next install to trip over.
     *
     * @return list<ResourceRef>
     */
    private function statefulSetClaims(Kubectl $kubectl, string $namespace, string $name): array
    {
        $templates = (array) ($kubectl->get(new ResourceRef('StatefulSet', $name, $namespace))['spec']['volumeClaimTemplates'] ?? []);
        $prefixes = array_filter(array_map(fn ($t): string => (string) (is_array($t) ? ($t['metadata']['name'] ?? '') : ''), $templates));
        if ($prefixes === []) {
            return [];
        }

        $claims = [];
        foreach ($kubectl->list('PersistentVolumeClaim', $namespace) as $pvc) {
            $pvcName = (string) ($pvc['metadata']['name'] ?? '');
            foreach ($prefixes as $template) {
                if (preg_match('/^'.preg_quote("{$template}-{$name}-", '/').'\d+$/', $pvcName) === 1) {
                    $claims[] = new ResourceRef('PersistentVolumeClaim', $pvcName, $namespace);
                }
            }
        }

        return $claims;
    }

    /**
     * Check `requires.app` capability dependencies before creating cluster resources (ADR 0054).
     *
     * @param  array<string, mixed>  $oidcCredentials
     */
    private function checkAppDependencies(
        Kubectl $kubectl,
        AppSpec $spec,
        array $oidcCredentials,
        Closure $progress,
    ): void {
        $deps = $spec->appDependencies();
        if ($deps === []) {
            return;
        }

        $installed = $this->installedDataApps ?? new InstalledDataApps($this->specStore);
        $hasExternalOidc = ($oidcCredentials['provider'] ?? 'external') === 'external'
            && ($oidcCredentials['client_id'] ?? '') !== '';

        foreach ($deps as $dep) {
            $capability = $dep['provides'];
            $satisfied = $installed->hasCapability($kubectl->prefix(), $capability)
                || ($capability === 'oidc_provider' && $hasExternalOidc);

            if ($satisfied) {
                continue;
            }

            $label = Vocabulary::capabilityLabel($capability);
            $providers = implode(' or ', array_map(
                static fn (string $slug): string => ClusterTool::tryFrom($slug)?->brandName() ?? ucfirst($slug),
                Vocabulary::builtinProvidersFor($capability),
            ));
            $installHint = $providers !== '' ? "install {$providers}" : "install a {$label} app";

            if ($dep['hard']) {
                throw new RuntimeException("{$spec->name} needs {$label}; {$installHint} first.");
            }

            $progress("Note: {$spec->name} works with {$label}; {$installHint} to enable it.");
        }
    }

    /**
     * @return array<string, string>
     */
    private function labels(AppSpec $spec, string $instance): array
    {
        return array_filter([
            Labels::MANAGED_BY => 'larakube',
            Labels::TOOL => $spec->slug,
            Labels::COMPONENT => $spec->primaryComponentName(),
            Labels::INSTANCE => $instance,
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * @param  array<string, string>  $customEnv
     * @param  array<string, string>  $customEnvSecrets
     * @param  array<string, string>  $labels
     */
    private function syncCustomEnvOverlay(
        Kubectl $kubectl,
        string $namespace,
        AppSpec $spec,
        string $instance,
        array $customEnv,
        array $customEnvSecrets,
        array $labels,
    ): void {
        $cmName = $spec->tokenName('custom', $instance);
        $secretName = $cmName;

        $existingCm = $kubectl->get(new ResourceRef('ConfigMap', $cmName, $namespace));
        $existingSecret = $kubectl->get(new ResourceRef('Secret', $secretName, $namespace));

        $mergedCm = (array) ($existingCm['data'] ?? []);
        $mergedSecret = [];
        foreach ((array) ($existingSecret['data'] ?? []) as $k => $encoded) {
            $decoded = base64_decode((string) $encoded, true);
            if ($decoded !== false) {
                $mergedSecret[(string) $k] = $decoded;
            }
        }

        foreach ($customEnv as $k => $v) {
            unset($mergedSecret[$k]);
            $mergedCm[$k] = $v;
        }
        foreach ($customEnvSecrets as $k => $v) {
            unset($mergedCm[$k]);
            $mergedSecret[$k] = $v;
        }

        $kubectl->putConfigMap($namespace, $cmName, $mergedCm, $labels);
        $kubectl->putSecret($namespace, $secretName, $mergedSecret, $labels);
    }

    /**
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, string>  $labels
     * @return array<string, array<string, mixed>>
     */
    private function syncExternalServiceSecrets(
        Kubectl $kubectl,
        string $namespace,
        AppSpec $spec,
        string $instance,
        array $bindings,
        array $labels,
    ): array {
        return ExternalServiceSecrets::sync($kubectl, $namespace, $spec, $instance, $bindings, $labels);
    }

    /**
     * Ensure existing workloads for a critical platform package are healthy before updating.
     *
     * @param  list<array{kind: string, name: string, namespace: string}>  $previousRefs
     */
    private function assertPlatformWorkloadsHealthy(Kubectl $kubectl, AppSpec $spec, array $previousRefs): void
    {
        foreach ($previousRefs as $ref) {
            $kind = $ref['kind'];
            if (! in_array($kind, ['Deployment', 'StatefulSet'], true)) {
                continue;
            }

            $obj = $kubectl->get(new ResourceRef($kind, $ref['name'], $ref['namespace']));
            if ($obj === null) {
                continue;
            }

            $desired = (int) ($obj['spec']['replicas'] ?? 1);
            $ready = (int) ($obj['status']['readyReplicas'] ?? 0);
            if ($desired > 0 && $ready < $desired) {
                throw new RuntimeException("Refusing to update critical platform package '{$spec->slug}': {$kind}/{$ref['name']} is unhealthy ({$ready}/{$desired} ready). Fix or heal it before updating.");
            }
        }
    }

    /**
     * Confirm every workload applied for a critical platform package finishes rolling out cleanly.
     *
     * @param  list<array{kind: string, name: string, namespace: string}>  $appliedRefs
     */
    private function verifyPlatformRollouts(Kubectl $kubectl, AppSpec $spec, array $appliedRefs): void
    {
        foreach ($appliedRefs as $ref) {
            $kind = $ref['kind'];
            if (! in_array($kind, ['Deployment', 'StatefulSet'], true)) {
                continue;
            }

            $status = $kubectl->rolloutStatus($ref['namespace'], $ref['name'], kind: strtolower($kind));
            if (! $status->ok) {
                throw new RuntimeException("Critical platform package '{$spec->slug}' failed health check for {$kind}/{$ref['name']}: {$status->error}");
            }
        }
    }

    /**
     * A hash of each Commons login Secret's current contents. Pods read a Secret only when they
     * start, so the renderer stamps these on the pods that read them: a login that changed, such
     * as one remade on a re-install, then rolls those pods instead of leaving them on the old one.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @return array<string, string>
     */
    private function loginSecretChecksums(Kubectl $kubectl, string $namespace, array $bindings): array
    {
        $checksums = [];
        foreach ($bindings as $binding) {
            $name = $binding['credentials_secret'] ?? null;
            if (($binding['source'] ?? 'commons') !== 'commons' || ! is_string($name) || $name === '' || isset($checksums[$name])) {
                continue;
            }

            $data = (array) ($kubectl->get(new ResourceRef('Secret', $name, $namespace))['data'] ?? []);
            ksort($data);
            $checksums[$name] = hash('sha256', (string) json_encode($data));
        }

        return $checksums;
    }

    /** Restart every component of the app, so a worker picks up new wiring as well as the web pod. */
    private function restartComponents(Kubectl $kubectl, AppSpec $spec, string $instance, string $namespace): void
    {
        $names = array_values(array_filter(array_map(
            static fn (array $component): string => (string) ($component['name'] ?? ''),
            $spec->components,
        )));

        foreach ($names === [] ? [null] : $names as $component) {
            $kubectl->rolloutRestart($namespace, $spec->resourceStem($instance, $component));
        }
    }

    /**
     * An app that ships its own Traefik Middleware needs Traefik's CRDs on the cluster. Without
     * them kubectl applies the rest and refuses the Middleware, leaving the app half-installed, so
     * stop before applying anything. The CLI's own VPN-only Middleware is left out: it has always
     * been applied this way.
     */
    private function assertTraefikMiddlewaresSupported(Kubectl $kubectl, AppSpec $spec, RenderedManifests $rendered): void
    {
        $shipsMiddleware = false;
        foreach ($rendered->documents as $doc) {
            if (($doc['kind'] ?? null) === 'Middleware' && ! str_contains((string) ($doc['metadata']['name'] ?? ''), 'vpn-only')) {
                $shipsMiddleware = true;
                break;
            }
        }

        if ($shipsMiddleware && ! $kubectl->hasCrd('middlewares.traefik.io')) {
            throw new RuntimeException("{$spec->name} ships a Traefik Middleware, but this cluster has no Traefik Middleware CRD (middlewares.traefik.io). Install it on a cluster that runs Traefik.");
        }
    }
}
