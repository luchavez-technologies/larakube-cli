<?php

namespace App\Services\Tools;

use App\Enums\ClusterTool;

/**
 * The options each Cluster Tool's init command takes, in one place. This is the
 * only description of them: the init commands build their signatures from it
 * and `tool:list --json` hands it to Desktop as form fields. A tool added from
 * now on is described here and nowhere else.
 */
final class ToolInitSpec
{
    /**
     * @return list<InitOption>
     */
    public static function for(ClusterTool $tool, ?string $engine = null): array
    {
        return match ($tool->canonicalTool($engine)) {
            ClusterTool::OPENBAO => [
                InitOption::context(),
                InitOption::domain('Base domain OR full host for OpenBao (example.com → secrets.example.com; secrets.example.com used as-is)'),
                InitOption::vpnOnly(),
                InitOption::force(),
            ],
            ClusterTool::ZITADEL => [
                InitOption::context(),
                InitOption::domain('Base domain OR full host for Zitadel (example.com → prefix.example.com)'),
                InitOption::value('admin-email', 'Console admin login email (default: your operator email, or admin@<host>)'),
                InitOption::flag('no-plex', 'Bypass Plex Commons and bundle a dedicated Postgres'),
                InitOption::vpnOnly(),
                InitOption::force(),
                InitOption::proxied(),
            ],
            default => [],
        };
    }

    /**
     * The fields a person is asked, without the command's own mechanics.
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(ClusterTool $tool, ?string $engine = null, bool $isLocal = false): array
    {
        return array_values(array_map(
            fn (InitOption $option): array => $option->field($isLocal),
            array_filter(self::for($tool, $engine), fn (InitOption $option): bool => ! $option->isMechanics() && ! $option->hiddenFromForm),
        ));
    }

    /**
     * The command's `{name:init ...}` signature, built from the spec.
     */
    public static function signature(ClusterTool $tool): string
    {
        $options = array_map(fn (InitOption $option): string => $option->signature(), self::for($tool));

        // Global, not per-tool: any family can share a Commons service, so this
        // is infrastructure plumbing (like --context), not a deploy choice —
        // it stays out of self::for()/fields() and never shows up as a Desktop
        // form field.
        $options[] = '{--confirm-commons-restart : Confirm restarting a running Commons service (e.g. Valkey), without an interactive prompt}';
        $options[] = '{--ignore-capacity : Proceed even when cluster capacity is insufficient}';

        return $tool->canonicalTool()->value.':init {environment? : Environment this install targets — "local" (default) or cloud.} '.implode(' ', $options);
    }

    public static function description(ClusterTool $tool): string
    {
        return match ($tool->canonicalTool()) {
            ClusterTool::OPENBAO => 'Deploy OpenBao secrets manager & External Secrets Operator into larakube-secrets',
            ClusterTool::ZITADEL => 'Deploy Zitadel — a self-hosted OIDC/SAML identity provider — into its own larakube-sso namespace',
            default => 'Deploy '.$tool->getLabel().' into the cluster',
        };
    }
}
