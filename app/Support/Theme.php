<?php

namespace App\Support;

use App\Models\User;

/**
 * Light / dark colour theme (users.theme). Light is the default: the theme
 * never follows the computer's own setting, the person chooses it.
 * ProfileController stores "dark" or null (null = light).
 *
 * The choice is saved per account (ProfileController@theme), mirrored to
 * localStorage['bro360.theme'] and set as data-theme on <html> by the
 * inline script in partials/theme-head (before the CSS paints, so there is
 * no flash). Signed-in users: the saved value wins. Guests (sign-in page,
 * error pages): localStorage only. Dark colours: :root[data-theme="dark"]
 * in public/css/base.css and shell.css (screen only, print stays light).
 */
final class Theme
{
    public const LIGHT = 'light';

    public const DARK = 'dark';

    /** @var list<string> */
    public const THEMES = [self::LIGHT, self::DARK];

    /** localStorage key that mirrors the choice in this browser. */
    public const STORAGE_KEY = 'bro360.theme';

    /**
     * <meta name="theme-color"> per theme (browser title bar on phones and
     * the installed app). Light is the brand green (--green-900 in
     * base.css, theme_color in manifest.webmanifest); dark is the dark
     * page background (--bg under :root[data-theme="dark"]).
     *
     * @var array<string, string>
     */
    public const META_COLORS = [
        self::LIGHT => '#153b2a',
        self::DARK => '#0e1511',
    ];

    /** The theme to show for this account (null = guest = light). */
    public static function for(?User $user): string
    {
        return self::normalize($user?->getAttribute('theme'));
    }

    /** Map any stored value to a supported theme: only "dark" is dark, anything else (null, unknown) is light. */
    public static function normalize(mixed $value): string
    {
        return $value === self::DARK ? self::DARK : self::LIGHT;
    }
}
