<?php

namespace App\Services\Tools;

use App\Commands\Bulwark\BulwarkInitCommand;
use App\Commands\Directus\DirectusInitCommand;
use App\Commands\Documenso\DocumensoInitCommand;
use App\Commands\Erpnext\ErpnextInitCommand;
use App\Commands\ExternalDns\ExternalDnsInitCommand;
use App\Commands\Forgejo\ForgejoInitCommand;
use App\Commands\GlitchTip\GlitchTipInitCommand;
use App\Commands\Grafana\GrafanaInitCommand;
use App\Commands\Headlamp\HeadlampInitCommand;
use App\Commands\LiveKit\LiveKitInitCommand;
use App\Commands\Matrix\MatrixInitCommand;
use App\Commands\NetBird\NetBirdInitCommand;
use App\Commands\Ocis\OcisInitCommand;
use App\Commands\OpenBao\OpenBaoInitCommand;
use App\Commands\Outline\OutlineInitCommand;
use App\Commands\Penpot\PenpotInitCommand;
use App\Commands\PocketBase\PocketBaseInitCommand;
use App\Commands\Sendrec\SendrecInitCommand;
use App\Commands\Stalwart\StalwartInitCommand;
use App\Commands\Supabase\SupabaseInitCommand;
use App\Commands\Teable\TeableInitCommand;
use App\Commands\Tool\AbstractToolInitCommand;
use App\Commands\Twenty\TwentyInitCommand;
use App\Commands\Vaultwarden\VaultwardenInitCommand;
use App\Commands\Windmill\WindmillInitCommand;
use App\Commands\Wordpress\WordpressInitCommand;
use App\Commands\Zitadel\ZitadelInitCommand;
use App\Enums\ClusterTool;
use LogicException;

/**
 * Builds the command that deploys a Cluster Tool, from the tool alone. Adding a
 * tool is an enum case and an entry in family().
 */
final class ToolInitCommands
{
    public static function for(ClusterTool $tool): AbstractToolInitCommand
    {
        $base = self::family($tool);

        return match ($base) {
            MatrixInitCommand::class => new class($tool) extends MatrixInitCommand {},
            HeadlampInitCommand::class => new class($tool) extends HeadlampInitCommand {},
            PocketBaseInitCommand::class => new class($tool) extends PocketBaseInitCommand {},
            DirectusInitCommand::class => new class($tool) extends DirectusInitCommand {},
            WordpressInitCommand::class => new class($tool) extends WordpressInitCommand {},
            PenpotInitCommand::class => new class($tool) extends PenpotInitCommand {},
            ExternalDnsInitCommand::class => new class($tool) extends ExternalDnsInitCommand {},
            DocumensoInitCommand::class => new class($tool) extends DocumensoInitCommand {},
            OcisInitCommand::class => new class($tool) extends OcisInitCommand
            {
                protected function resolveEngine(): string
                {
                    return $this->tool()->value;
                }
            },
            GlitchTipInitCommand::class => new class($tool) extends GlitchTipInitCommand {},
            WindmillInitCommand::class => new class($tool) extends WindmillInitCommand {},
            ForgejoInitCommand::class => new class($tool) extends ForgejoInitCommand {},
            StalwartInitCommand::class => new class($tool) extends StalwartInitCommand {},
            SupabaseInitCommand::class => new class($tool) extends SupabaseInitCommand {},
            LiveKitInitCommand::class => new class($tool) extends LiveKitInitCommand {},
            GrafanaInitCommand::class => new class($tool) extends GrafanaInitCommand {},
            OutlineInitCommand::class => new class($tool) extends OutlineInitCommand {},
            VaultwardenInitCommand::class => new class($tool) extends VaultwardenInitCommand {},
            SendrecInitCommand::class => new class($tool) extends SendrecInitCommand {},
            OpenBaoInitCommand::class => new class($tool) extends OpenBaoInitCommand {},
            TeableInitCommand::class => new class($tool) extends TeableInitCommand {},
            ErpnextInitCommand::class => new class($tool) extends ErpnextInitCommand {},
            ZitadelInitCommand::class => new class($tool) extends ZitadelInitCommand {},
            TwentyInitCommand::class => new class($tool) extends TwentyInitCommand {},
            NetBirdInitCommand::class => new class($tool) extends NetBirdInitCommand {},
            BulwarkInitCommand::class => new class($tool) extends BulwarkInitCommand {},
            default => throw new LogicException("No init command is registered for {$base}."),
        };
    }

    /**
     * @return class-string<AbstractToolInitCommand>
     */
    public static function family(ClusterTool $tool): string
    {
        return match ($tool->canonicalTool()) {
            ClusterTool::BULWARK => BulwarkInitCommand::class,
            ClusterTool::DIRECTUS => DirectusInitCommand::class,
            ClusterTool::DOCUMENSO => DocumensoInitCommand::class,
            ClusterTool::EXTERNAL_DNS => ExternalDnsInitCommand::class,
            ClusterTool::FORGEJO => ForgejoInitCommand::class,
            ClusterTool::GLITCHTIP => GlitchTipInitCommand::class,
            ClusterTool::GRAFANA => GrafanaInitCommand::class,
            ClusterTool::HEADLAMP => HeadlampInitCommand::class,
            ClusterTool::LIVEKIT => LiveKitInitCommand::class,
            ClusterTool::MATRIX => MatrixInitCommand::class,
            ClusterTool::NETBIRD => NetBirdInitCommand::class,
            ClusterTool::OCIS => OcisInitCommand::class,
            ClusterTool::OPENBAO => OpenBaoInitCommand::class,
            ClusterTool::OUTLINE => OutlineInitCommand::class,
            ClusterTool::PENPOT => PenpotInitCommand::class,
            ClusterTool::POCKETBASE => PocketBaseInitCommand::class,
            ClusterTool::WORDPRESS => WordpressInitCommand::class,
            ClusterTool::SENDREC => SendrecInitCommand::class,
            ClusterTool::STALWART => StalwartInitCommand::class,
            ClusterTool::SUPABASE => SupabaseInitCommand::class,
            ClusterTool::TEABLE => TeableInitCommand::class,
            ClusterTool::ERPNEXT => ErpnextInitCommand::class,
            ClusterTool::TWENTY => TwentyInitCommand::class,
            ClusterTool::VAULTWARDEN => VaultwardenInitCommand::class,
            ClusterTool::WINDMILL => WindmillInitCommand::class,
            ClusterTool::ZITADEL => ZitadelInitCommand::class,
            default => throw new LogicException("{$tool->value} has no init command family."),
        };
    }

    /**
     * Whether `tool:init` can deploy the tool through this registry.
     */
    public static function has(ClusterTool $tool): bool
    {
        try {
            self::family($tool);

            return true;
        } catch (LogicException) {
            return false;
        }
    }
}
