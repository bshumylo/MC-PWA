<?php

namespace Espo\Modules\McPwa\Classes;

/**
 * Disk cache for generated icon images. A file is written only for a non-empty image,
 * so a failed build is tried again on the next request.
 *
 * The extension removes the folder on uninstall.
 */
class IconCache
{
    public function __construct(private string $dir = 'data/cache/mc-pwa') {}

    /**
     * @param string $key Everything the image depends on.
     * @param callable(): ?string $build Makes the image when it is not in the cache.
     */
    public function get(string $key, callable $build): ?string
    {
        $file = $this->dir . '/icon-' . sha1($key) . '.png';

        if (is_file($file)) {
            $cached = @file_get_contents($file);

            if ($cached !== false && $cached !== '') {
                return $cached;
            }
        }

        $content = $build();

        if ($content !== null && $content !== '') {
            if (!is_dir($this->dir)) {
                @mkdir($this->dir, 0775, true);
            }

            @file_put_contents($file, $content, LOCK_EX);
        }

        return $content;
    }
}
