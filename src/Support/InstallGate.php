<?php

namespace Cosmii02\ModpackManager\Support;

use App\Models\Server;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether a server may start a modpack install now.
 *
 * - One operation at a time per server: an install that is queued, running or
 *   being cancelled blocks the next one (it is never silently superseded).
 * - A cooldown between installs and a cap per rolling 24 hours, counted from the
 *   modpack_install_attempts table. That lives in the database, not the cache, so
 *   recreating the panel container or clearing install history does not reset it.
 *
 * Both limits are configurable by the admin; 0 turns a limit off.
 */
final class InstallGate
{
    public const ACTIVE_STATUSES = ['pending', 'installing', 'cancelling'];

    /** Matches InstallModpackJob: an active record not updated for this long is abandoned. */
    public const STALE_AFTER_SECONDS = 1200;

    public const TABLE = 'modpack_install_attempts';

    public static function cooldownMinutes(): int
    {
        return max(0, (int) config('modpack-manager.rate_limit.cooldown_minutes', 10));
    }

    public static function dailyLimit(): int
    {
        return max(0, (int) config('modpack-manager.rate_limit.daily_limit', 5));
    }

    /** The install currently queued or running on this server, if any. */
    public static function activeInstall(Server|int $server, ?int $exceptRecordId = null): ?ModpackInstall
    {
        $serverId = $server instanceof Server ? $server->id : $server;

        return ModpackInstall::query()
            ->where('server_id', $serverId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('updated_at', '>=', now()->subSeconds(self::STALE_AFTER_SECONDS))
            ->when($exceptRecordId !== null, fn ($q) => $q->whereKeyNot($exceptRecordId))
            ->latest('id')
            ->first();
    }

    /** A user-facing reason the server may not start an install now, or null when it may. */
    public static function refusal(Server $server, ?int $ignoreAttemptId = null): ?string
    {
        if (self::activeInstall($server)) {
            return 'Another modpack install is already running on this server. Wait for it to finish, or cancel it, before starting a new one.';
        }

        $now = CarbonImmutable::now();
        $next = null;

        $cooldown = self::cooldownMinutes();
        if ($cooldown > 0) {
            $last = DB::table(self::TABLE)->where('server_id', $server->id)
                ->when($ignoreAttemptId !== null, fn ($q) => $q->where('id', '!=', $ignoreAttemptId))
                ->max('created_at');
            if ($last !== null) {
                $allowedAt = CarbonImmutable::parse($last)->addMinutes($cooldown);
                if ($allowedAt->greaterThan($now)) {
                    $next = $allowedAt;
                }
            }
        }

        $limit = self::dailyLimit();
        if ($limit > 0) {
            $window = DB::table(self::TABLE)
                ->where('server_id', $server->id)
                ->where('created_at', '>', $now->subDay())
                ->when($ignoreAttemptId !== null, fn ($q) => $q->where('id', '!=', $ignoreAttemptId))
                ->orderByDesc('created_at')
                ->limit($limit)
                ->pluck('created_at');

            if ($window->count() >= $limit) {
                // The oldest of the last $limit attempts has to leave the 24-hour window.
                $allowedAt = CarbonImmutable::parse($window->last())->addDay();
                if ($next === null || $allowedAt->greaterThan($next)) {
                    $next = $allowedAt;
                }
            }
        }

        if ($next === null) {
            return null;
        }

        $reasons = [];
        if ($cooldown > 0) {
            $reasons[] = "{$cooldown} minutes between installs";
        }
        if ($limit > 0) {
            $reasons[] = "at most {$limit} per 24 hours";
        }

        return 'This server has reached its modpack install limit (' . implode(', ', $reasons) . '). '
            . 'The next install is allowed ' . self::describeWhen($next, $now) . '.';
    }

    private static function describeWhen(CarbonInterface $at, CarbonInterface $now): string
    {
        $minutes = (int) max(1, ceil($now->diffInSeconds($at, true) / 60));
        $in = $minutes < 120
            ? "{$minutes} minute" . ($minutes === 1 ? '' : 's')
            : (int) ceil($minutes / 60) . ' hours';

        $timezone = (string) (user()?->timezone ?: 'UTC');

        try {
            $local = $at->setTimezone($timezone);
        } catch (\Throwable) {
            $local = $at->setTimezone('UTC');
            $timezone = 'UTC';
        }

        return "in {$in} (at {$local->format('H:i')} {$timezone})";
    }

    /**
     * Run $create only if the server may install now. The attempt is recorded
     * first and checked afterwards, in one transaction: on SQLite (which has no
     * row locks) that first write takes the database write lock, and on
     * MySQL/MariaDB/PostgreSQL the server row is locked as well, so two clicks at
     * once cannot both get through. A refusal rolls the attempt back.
     *
     * @template T
     *
     * @param  Closure(): T  $create
     * @return array{0: T|null, 1: string|null} [result, refusal]
     */
    public static function attempt(Server $server, ?int $userId, Closure $create): array
    {
        try {
            return DB::transaction(function () use ($server, $userId, $create) {
                // Write before reading: see the note above.
                $attemptId = DB::table(self::TABLE)->insertGetId([
                    'server_id'  => $server->id,
                    'user_id'    => $userId,
                    'created_at' => now(),
                ]);

                Server::query()->whereKey($server->id)->lockForUpdate()->first();

                if ($reason = self::refusal($server, $attemptId)) {
                    throw new InstallRefusedException($reason);
                }

                return [$create(), null];
            });
        } catch (InstallRefusedException $e) {
            return [null, $e->getMessage()];
        }
    }
}
