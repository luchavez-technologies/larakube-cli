<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Services\Kubectl;

/**
 * Helpers for the Team Chat data app (Matrix / Synapse + Element Web),
 * discovered through `InstalledDataApps::providing('chat')`.
 */
trait InteractsWithChat
{
    use ReadsClusterSecrets;

    /** The first (or host-matching) installed chat data app on this cluster. */
    protected function installedChat(string $kubectl, ?string $host = null): ?InstalledApp
    {
        return app(InstalledDataApps::class)->providing($kubectl, 'chat', $host)[0] ?? null;
    }

    /** Whether a chat data app is installed on the cluster. */
    protected function isChatInstalled(string $kubectl, ?string $host = null): bool
    {
        return $this->installedChat($kubectl, $host) !== null;
    }

    /** Read a key from the installed chat app's credentials Secret. */
    protected function readChatSecret(string $kubectl, string $ns, string $key, ?string $host = null): ?string
    {
        $chat = $this->installedChat($kubectl, $host);
        $spec = $chat?->appSpec();
        if ($chat === null || $spec === null) {
            return null;
        }

        return $this->readClusterSecretKey($kubectl, $chat->namespace(), $spec->tokenName('secrets', $chat->instance()), $key);
    }

    /** Write (or overwrite) a key on the installed chat app's credentials Secret. */
    protected function storeChatSecret(string $kubectl, string $ns, string $key, string $value, ?string $host = null): bool
    {
        $chat = $this->installedChat($kubectl, $host);
        $spec = $chat?->appSpec();
        if ($chat === null || $spec === null) {
            return false;
        }

        return Kubectl::fromPrefix($kubectl)->patchSecret(
            $chat->namespace(),
            $spec->tokenName('secrets', $chat->instance()),
            [$key => $value],
        )->ok;
    }
}
