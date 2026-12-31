<?php

namespace App\Services\Agent;

use RuntimeException;

/** Why a page or file could not be had, in words an admin can act on. */
final class WebTrouble extends RuntimeException
{
    /** Whether the same address may well answer later. */
    public bool $passing;

    /** What the site answered, 0 when that was not the trouble. */
    public int $status;

    public function __construct(string $why, bool $passing = false, int $status = 0)
    {
        parent::__construct($why);
        $this->passing = $passing;
        $this->status = $status;
    }
}
