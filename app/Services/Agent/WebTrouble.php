<?php

namespace App\Services\Agent;

use RuntimeException;

/** Why a page or file could not be had, in words an admin can act on. */
final class WebTrouble extends RuntimeException
{
    /** Whether the same address may well answer later. */
    public bool $passing;

    public function __construct(string $why, bool $passing = false)
    {
        parent::__construct($why);
        $this->passing = $passing;
    }
}
