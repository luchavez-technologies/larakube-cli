<?php

namespace App\Exceptions;

use RuntimeException;

/** The cluster turned the caller away: its access has expired, been replaced, or never covered this. */
class ClusterAccessRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This server refused the access it was given. Reconnect the server, then try again.');
    }
}
