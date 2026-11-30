<?php

namespace App\Services\Lines;

use RuntimeException;

/**
 * Line detection or cropping failed. The message is safe to show on screen.
 */
class LineMarkersException extends RuntimeException
{
    /**
     * A reason meant for people ("The four corners are too close together ..."):
     * the script's ValueError text without its prefix, else the whole message.
     */
    public function reason(): string
    {
        return preg_match('/ValueError: (.+)$/s', $this->getMessage(), $match) === 1
            ? $match[1]
            : $this->getMessage();
    }
}
