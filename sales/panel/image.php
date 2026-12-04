<?php
/**
 * Which picture public/sales-image.php may serve (SALES_MERGE_PLAN.md S6). Logos, signatures and hero photos are written
 * into sales/assets at run time (settings_save.php, sx_photodesk.php, sx_sitelook.php, the hero upload in the sales front controller),
 * so the panel serves them from there, never from a copy. Pure: no output, no database; sales_image_test.php checks it.
 */

declare(strict_types=1);

/** The picture types served, by extension. No svg (it can carry script), nothing else. */
const PM_IMAGE_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'];

/**
 * ['path' => real file path, 'type' => Content-Type] for a plain file name directly inside $dir, or null.
 * Refused: anything not a string, a path or separator of any kind, other extensions, and a file whose real path
 * (links resolved) is not directly inside $dir.
 */
function pm_image_pick($name, string $dir): ?array
{
    if (!is_string($name) || !preg_match('/^[a-z0-9_]{1,80}\.(png|jpe?g|webp|gif)$/D', $name, $m) || basename($name) !== $name) {
        return null;
    }
    $base = realpath($dir);
    if ($base === false || !is_dir($base)) {
        return null;
    }
    $path = realpath($base . DIRECTORY_SEPARATOR . $name);
    if ($path === false || !is_file($path) || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)
        || dirname($path) !== $base) {
        return null;
    }
    return ['path' => $path, 'type' => PM_IMAGE_TYPES[$m[1]]];
}
