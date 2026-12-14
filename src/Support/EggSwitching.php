<?php

namespace Cosmii02\ModpackManager\Support;

use RuntimeException;

/**
 * Egg switching (changing a server's egg, startup command, Docker image or egg variables, importing eggs
 * from GitHub, editing egg install scripts and reinstalling) changes panel-wide state. It is OFF unless an
 * admin explicitly turns it on: a missing or unreadable setting counts as "disabled".
 */
final class EggSwitching
{
    public static function disabled(): bool
    {
        return config('modpack-manager.disable_egg_switching') !== false;
    }

    public static function assertAllowed(string $what): void
    {
        if (self::disabled()) {
            throw new RuntimeException("Egg switching is disabled; refusing to {$what}.");
        }
    }
}
