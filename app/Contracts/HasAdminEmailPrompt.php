<?php

namespace App\Contracts;

interface HasAdminEmailPrompt
{
    /** The human-readable label shown when prompting for the admin email (e.g. 'Forgejo', 'Zitadel'). */
    public function adminEmailLabel(): string;
}
