<?php

namespace App\Support;

/**
 * Which icon names actually render with the shipped Font Awesome Free build.
 * Theme/subtheme cards use the solid family (class "fa fa-…"); a stored brand
 * or unknown name (fa-accusoft, fa-amilia, …) would draw the missing-glyph box.
 * The package's svgs/solid directory is the authoritative list, cached per run.
 */
final class FontAwesomeIcons
{
    /** @var array<string, true>|null */
    private static ?array $solid = null;

    /** @param  string  $name  Icon name including the fa- prefix, e.g. fa-ambulance. */
    public static function solidExists(string $name): bool
    {
        if (! preg_match('/^fa-[a-z0-9][a-z0-9-]*$/', $name)) {
            return false;
        }

        $set = self::solidSet();
        if ($set === []) {
            // Icon metadata missing on this deployment: fail open on shape-valid names.
            return true;
        }

        return isset($set[substr($name, 3)]);
    }

    /** @return array<string, true> */
    private static function solidSet(): array
    {
        if (self::$solid !== null) {
            return self::$solid;
        }

        self::$solid = [];
        $dir = public_path('assets/plugins/fontawesome-free/svgs/solid');
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $file) {
                if (str_ends_with($file, '.svg')) {
                    self::$solid[substr($file, 0, -4)] = true;
                }
            }
        }

        return self::$solid;
    }
}
