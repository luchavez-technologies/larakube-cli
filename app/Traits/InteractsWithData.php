<?php

namespace App\Traits;

use App\Data\ToolInstance;
use App\Enums\ClusterTool;

trait InteractsWithData
{
    use ReadsClusterSecrets;

    protected function dataNamespace(): string
    {
        return ClusterTool::WORDPRESS->namespace();
    }

    protected function readDataSecret(string $kubectl, string $ns, string $key, string $instance = '', ?string $engine = null): ?string
    {
        if ($instance === '') {
            return null;
        }

        $engine ??= ClusterTool::WORDPRESS->value;
        $secretName = ToolInstance::forInstance(ClusterTool::from($engine), $instance, $engine)->secret();

        return $this->readClusterSecretKey($kubectl, $ns, $secretName, $key);
    }
}
