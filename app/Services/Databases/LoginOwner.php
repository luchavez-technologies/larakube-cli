<?php

namespace App\Services\Databases;

/** Who sets a database login's password. Only the owner ever writes it (ADR 0052). */
enum LoginOwner: string
{
    /** OpenBao's database secrets engine, through a static role. */
    case OPENBAO = 'openbao';

    /** A Kubernetes Secret next to the database, used when OpenBao isn't installed. */
    case CLUSTER = 'cluster';
}
