<?php

namespace Cosmii02\ModpackManager\Support;

use RuntimeException;

/**
 * Which content providers the panel may talk to. Each provider can be switched off by an admin; a disabled
 * provider is hidden from the pages, refused by every action and blocked by the outbound HTTP guard.
 * CurseForge additionally needs an API key.
 */
final class Providers
{
    public const ALL = ['modrinth', 'curseforge', 'ftb', 'atlauncher', 'spigot', 'hangar'];

    /** Providers that are on when the admin has not chosen. */
    public const DEFAULT_ENABLED = ['modrinth', 'curseforge'];

    public const LABELS = [
        'modrinth' => 'Modrinth',
        'curseforge' => 'CurseForge',
        'ftb' => 'Feed The Beast',
        'atlauncher' => 'ATLauncher',
        'spigot' => 'Spigot (Spiget)',
        'hangar' => 'Hangar (PaperMC)',
    ];

    /** The admin's switch for a provider, ignoring whether it is usable (e.g. a missing API key). */
    public static function configured(string $provider): bool
    {
        if (!in_array($provider, self::ALL, true)) {
            return false;
        }

        $value = config("modpack-manager.providers.{$provider}");

        return is_bool($value) ? $value : in_array($provider, self::DEFAULT_ENABLED, true);
    }

    public static function enabled(string $provider): bool
    {
        $on = self::configured($provider);

        if ($on && $provider === 'curseforge') {
            return trim((string) config('modpack-manager.curseforge_api_key')) !== '';
        }

        return $on;
    }

    /**
     * @param  array<int, string>  $providers
     * @return array<int, string>
     */
    public static function filter(array $providers): array
    {
        return array_values(array_filter($providers, fn ($p) => self::enabled((string) $p)));
    }

    public static function assertEnabled(string $provider): void
    {
        if (!self::enabled($provider)) {
            $label = self::LABELS[$provider] ?? $provider;

            throw new RuntimeException("{$label} is disabled on this panel.");
        }
    }
}
