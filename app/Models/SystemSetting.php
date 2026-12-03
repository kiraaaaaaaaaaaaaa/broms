<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * System-wide settings, one row per key (table system_settings).
 *
 *   SystemSetting::get('app_mode', 'unconfigured')
 *   SystemSetting::set('app_mode', 'demo')
 *
 * All rows are read with one cached query (forgotten on every set()) and
 * kept on the container for the rest of the request. A missing table
 * (before `php artisan migrate`) reads as "no settings", so the app keeps
 * working as an unconfigured system.
 *
 * Known keys:
 *   app_mode            unconfigured | demo | production (see mode())
 *   setup_completed_at  ISO date the setup wizard finished (production)
 *   mode_changed_at     ISO date of the last Demo/Production switch
 */
class SystemSetting extends Model
{
    public const MODE = 'app_mode';

    public const SETUP_COMPLETED_AT = 'setup_completed_at';

    public const MODE_CHANGED_AT = 'mode_changed_at';

    public const MODE_UNCONFIGURED = 'unconfigured';

    public const MODE_DEMO = 'demo';

    public const MODE_PRODUCTION = 'production';

    public const MODES = [self::MODE_UNCONFIGURED, self::MODE_DEMO, self::MODE_PRODUCTION];

    private const CACHE_KEY = 'bro360.system_settings';

    private const MEMO = 'bro360.system_settings.memo';

    protected $table = 'system_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    /**
     * Value of one setting, or $default when the key is missing or stored as
     * null. Served from the per-request memo, so repeated reads cost nothing.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        $value = static::allSettings()[$key] ?? null;

        return $value ?? $default;
    }

    /** Insert or update one setting and drop the cached copy so the next read sees it. */
    public static function set(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);

        static::flush();
    }

    /** Forget the cached values (after writing rows directly). */
    public static function flush(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // A broken cache store must not stop a settings write.
        }

        app()->forgetInstance(self::MEMO);
    }

    /* ------------------------------------------------------------------
     | System mode
     * ------------------------------------------------------------------ */

    /**
     * Current system mode (MODE_UNCONFIGURED, MODE_DEMO or MODE_PRODUCTION).
     * Any unrecognised stored value reads as unconfigured.
     */
    public static function mode(): string
    {
        $mode = static::get(self::MODE);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_UNCONFIGURED;
    }

    /** True when the system runs in Demo mode. */
    public static function isDemo(): bool
    {
        return static::mode() === self::MODE_DEMO;
    }

    /** True when the system runs in Production mode. */
    public static function isProduction(): bool
    {
        return static::mode() === self::MODE_PRODUCTION;
    }

    /** When the setup wizard finished, or null if never (or the stored value is unreadable). */
    public static function setupCompletedAt(): ?Carbon
    {
        $value = static::get(self::SETUP_COMPLETED_AT);

        try {
            return filled($value) ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * True only in Production mode before the setup wizard has finished.
     * An unconfigured system (or one without the settings table) is ready,
     * so existing installs keep working until someone picks a mode.
     * While this is true, EnsureSystemReady sends system managers to the
     * setup wizard and shows everyone else a "being set up" page.
     */
    public static function needsSetup(): bool
    {
        return static::isProduction() && static::get(self::SETUP_COMPLETED_AT) === null;
    }

    /** Plain-language name of a mode, for the UI. */
    public static function modeLabel(?string $mode = null): string
    {
        return match ($mode ?? static::mode()) {
            self::MODE_DEMO => 'Demo',
            self::MODE_PRODUCTION => 'Production',
            default => 'Not set yet',
        };
    }

    /**
     * Every setting, read once per request. Two layers: the application cache
     * (shared across requests, cleared by flush()) and a container instance
     * (this request only), so a request never re-reads the cache store.
     *
     * @return array<string, string|null>
     */
    private static function allSettings(): array
    {
        $app = app();

        if ($app->bound(self::MEMO)) {
            return $app->make(self::MEMO);
        }

        try {
            $values = Cache::rememberForever(
                self::CACHE_KEY,
                fn (): array => static::query()->pluck('value', 'key')->all(),
            );
        } catch (Throwable) {
            // No table yet (or no database): behave as an unconfigured system.
            return [];
        }

        $values = is_array($values) ? $values : [];
        $app->instance(self::MEMO, $values);

        return $values;
    }
}
