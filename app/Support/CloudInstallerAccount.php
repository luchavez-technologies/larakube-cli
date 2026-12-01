<?php

namespace App\Support;

use App\Services\Kubectl;
use Illuminate\Support\Sleep;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * Provisions the OpenBao-backed `larakube-cloud-installer` ServiceAccount (ADR 0038 Tier 3)
 * and verifies its generated kubeconfig against `/version` before returning it.
 */
final class CloudInstallerAccount
{
    public const string IDENTITY = 'larakube-cloud-installer';

    public const string SECRET = 'larakube-cloud-installer-token';

    public const string NAMESPACE = 'larakube-access';

    /** @return array{kubeconfig: string, subject: string} */
    public static function create(Kubectl $kubectl, string $serverUrl, string $caBase64): array
    {
        $ns = self::NAMESPACE;
        $identity = self::IDENTITY;
        $secret = self::SECRET;

        $manifest = <<<YAML
apiVersion: v1
kind: Namespace
metadata:
  name: {$ns}
  labels:
    app.kubernetes.io/managed-by: larakube
---
apiVersion: v1
kind: ServiceAccount
metadata:
  name: {$identity}
  namespace: {$ns}
  labels:
    app.kubernetes.io/managed-by: larakube
---
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: {$identity}
  labels:
    app.kubernetes.io/managed-by: larakube
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: cluster-admin
subjects:
- kind: ServiceAccount
  name: {$identity}
  namespace: {$ns}
---
apiVersion: v1
kind: Secret
metadata:
  name: {$secret}
  namespace: {$ns}
  labels:
    app.kubernetes.io/managed-by: larakube
  annotations:
    kubernetes.io/service-account.name: {$identity}
type: kubernetes.io/service-account-token
YAML;

        if (! $kubectl->apply($manifest)->ok) {
            throw new RuntimeException('Could not create the LaraKube Cloud installer ServiceAccount.');
        }

        $token = '';
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            $b64 = trim($kubectl->raw(['get', 'secret', $secret, '-n', $ns, '-o', 'jsonpath={.data.token}'])->output);
            $decoded = $b64 !== '' ? base64_decode($b64, true) : false;
            if (is_string($decoded) && $decoded !== '') {
                $token = $decoded;
                break;
            }
            Sleep::usleep(300000);
        }

        if ($token === '') {
            throw new RuntimeException('Timed out waiting for Kubernetes to populate the installer ServiceAccount token.');
        }

        $kubeconfigJson = (string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Config',
            'current-context' => $identity,
            'clusters' => [['name' => $identity, 'cluster' => ['server' => $serverUrl, 'certificate-authority-data' => $caBase64]]],
            'users' => [['name' => $identity, 'user' => ['token' => $token]]],
            'contexts' => [['name' => $identity, 'context' => ['cluster' => $identity, 'user' => $identity]]],
        ], JSON_UNESCAPED_SLASHES);

        $dir = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $tmpPath = $dir->path('installer.kubeconfig');
        file_put_contents($tmpPath, $kubeconfigJson);
        @chmod($tmpPath, 0600);

        $probe = Kubectl::forKubeconfig($tmpPath)->raw(['get', '--raw=/version', '--request-timeout=10s']);
        $dir->delete();

        if (! $probe->ok) {
            throw new RuntimeException('The generated installer ServiceAccount could not reach the Kubernetes API.');
        }

        return [
            'kubeconfig' => $kubeconfigJson,
            'subject' => "system:serviceaccount:{$ns}:{$identity}",
        ];
    }
}
