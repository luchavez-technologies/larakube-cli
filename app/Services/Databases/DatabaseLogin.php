<?php

namespace App\Services\Databases;

use App\Enums\DatabaseDriver;
use App\Services\PlexService;

/** One login on a Commons database: its database, its role, and where the password goes. */
final readonly class DatabaseLogin
{
    /** @param  list<LoginDelivery>  $deliveries */
    public function __construct(
        public DatabaseDriver $driver,
        public string $database,
        public string $role,
        public array $deliveries,
        public bool $withVector = false,
        public ?string $openBaoRole = null,
    ) {}

    /** The OpenBao static role that manages this login. */
    public function staticRole(): string
    {
        return $this->openBaoRole ?? 'tenant-'.$this->role;
    }

    /** The key this login is recorded under in the logins ConfigMap. */
    public function key(): string
    {
        return $this->driver->value.'.'.$this->role;
    }

    /** The in-cluster host apps use to reach this login's database. */
    public function host(): string
    {
        return $this->driver->commonsServiceName().'.'.PlexService::NAMESPACE.'.svc.cluster.local';
    }
}
