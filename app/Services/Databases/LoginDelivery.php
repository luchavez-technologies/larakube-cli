<?php

namespace App\Services\Databases;

/** Where a login's password is delivered: one Secret in the app's namespace. */
final readonly class LoginDelivery
{
    public function __construct(
        public string $namespace,
        public string $secret = 'database-login',
        public string $passwordKey = 'DB_PASSWORD',
        public bool $databaseUrl = false,
    ) {}

    /** @return array{namespace: string, secret: string, password_key: string, database_url: bool} */
    public function toArray(): array
    {
        return [
            'namespace' => $this->namespace,
            'secret' => $this->secret,
            'password_key' => $this->passwordKey,
            'database_url' => $this->databaseUrl,
        ];
    }
}
