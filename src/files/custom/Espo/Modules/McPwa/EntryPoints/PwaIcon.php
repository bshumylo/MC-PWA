<?php

namespace Espo\Modules\McPwa\EntryPoints;

use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Utils\Config;
use Espo\Entities\Attachment;
use Espo\Modules\McPwa\Classes\IconCache;
use Espo\ORM\EntityManager;

/**
 * Serves the app icon, resized to a square PNG.
 *
 * Source priority:
 *  1. The icon uploaded by the admin (PWA Settings).
 *  2. The company logo (if set).
 *  3. A generated placeholder (theme-color square with the app initial).
 *
 * URL: ?entryPoint=pwaIcon&size=192|512
 */
class PwaIcon implements EntryPoint
{
    use NoAuth;

    private const SIZES = [192, 512];

    /** Source images above these limits are refused before decoding. */
    private const MAX_SIDE = 4096;
    private const MAX_PIXELS = 16000000;

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private FileStorageManager $fileStorageManager,
        private IconCache $cache,
    ) {}

    public function run(Request $request, Response $response): void
    {
        $size = (int) ($request->getQueryParam('size') ?? 192);

        if (!in_array($size, self::SIZES, true)) {
            $size = 192;
        }

        $maskable = (bool) $request->getQueryParam('maskable');

        $content = $this->getAttachmentIcon('pwaIconId', $size, $maskable)
            ?? $this->getAttachmentIcon('companyLogoId', $size, $maskable)
            ?? $this->getPlaceholder($size);

        $response->setHeader('X-Content-Type-Options', 'nosniff');

        if ($content === null || $content === '') {
            $response
                ->setStatus(404)
                ->setHeader('Cache-Control', 'no-store');

            return;
        }

        $etag = '"' . md5($content) . '"';

        $response
            ->setHeader('ETag', $etag)
            ->setHeader('Cache-Control', 'public, max-age=600');

        if ($request->getHeader('If-None-Match') === $etag) {
            $response->setStatus(304);

            return;
        }

        $response
            ->setHeader('Content-Type', 'image/png')
            ->writeBody($content);
    }

    /**
     * @param positive-int $size
     */
    private function getAttachmentIcon(string $configParam, int $size, bool $maskable = false): ?string
    {
        $attachmentId = $this->config->get($configParam);

        if (!$attachmentId || !is_string($attachmentId)) {
            return null;
        }

        $attachment = $this->entityManager
            ->getEntityById(Attachment::ENTITY_TYPE, $attachmentId);

        if (!$attachment instanceof Attachment) {
            return null;
        }

        if (!in_array($attachment->getType(), ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }

        $key = implode('|', [
            $attachmentId,
            (string) $attachment->get('modifiedAt'),
            $size,
            (int) $maskable,
            (string) $this->config->get('pwaBackgroundColor'),
            (string) $this->config->get('pwaThemeColor'),
        ]);

        return $this->cache->get($key, fn () => $this->resizeAttachment($attachment, $size, $maskable));
    }

    /**
     * @param positive-int $size
     */
    private function resizeAttachment(Attachment $attachment, int $size, bool $maskable): ?string
    {
        try {
            $source = $this->fileStorageManager->getContents($attachment);
        } catch (\Throwable) {
            return null;
        }

        $info = @getimagesizefromstring($source);

        if (
            !$info ||
            $info[0] < 1 || $info[1] < 1 ||
            $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE ||
            $info[0] * $info[1] > self::MAX_PIXELS
        ) {
            return null;
        }

        return $this->resizeToSquarePng($source, $size, $maskable);
    }

    /**
     * The placeholder is drawn once for each size, theme color and app name, then read from the cache.
     *
     * @param positive-int $size
     */
    private function getPlaceholder(int $size): ?string
    {
        $key = implode('|', [
            'placeholder',
            $size,
            (string) $this->config->get('pwaThemeColor'),
            (string) $this->config->get('pwaAppName'),
            (string) $this->config->get('applicationName'),
        ]);

        return $this->cache->get($key, fn () => $this->generatePlaceholder($size));
    }

    /**
     * @param positive-int $size
     */
    private function resizeToSquarePng(string $source, int $size, bool $maskable = false): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($source);

        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        $canvas = imagecreatetruecolor($size, $size);

        if ($maskable) {
            // Maskable icons must fill the whole canvas: solid background,
            // content within the ~80% safe zone (Android crops to a circle).
            [$r, $g, $b] = $this->parseHexColor(
                (string) ($this->config->get('pwaBackgroundColor')
                    ?: $this->config->get('pwaThemeColor')
                    ?: '#337ab7')
            );

            imagefill($canvas, 0, 0, $this->allocate($canvas, $r, $g, $b));
            imagealphablending($canvas, true);
        } else {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);

            $transparent = (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefill($canvas, 0, 0, $transparent);
            imagealphablending($canvas, true);
        }

        $safeZone = $maskable ? 0.8 : 1.0;

        $scale = min($size / $width, $size / $height) * $safeZone;

        $newWidth = (int) round($width * $scale);
        $newHeight = (int) round($height * $scale);

        imagecopyresampled(
            $canvas,
            $image,
            (int) (($size - $newWidth) / 2),
            (int) (($size - $newHeight) / 2),
            0,
            0,
            $newWidth,
            $newHeight,
            $width,
            $height
        );

        if (!$maskable) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
        }

        ob_start();
        imagepng($canvas);
        $result = ob_get_clean();

        return $result !== false ? $result : null;
    }

    /**
     * A solid theme-color square with the first letter of the app name.
     * Used only until the admin uploads a real icon.
     */
    /**
     * @param positive-int $size
     */
    private function generatePlaceholder(int $size): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }

        $canvas = imagecreatetruecolor($size, $size);

        [$r, $g, $b] = $this->parseHexColor(
            (string) ($this->config->get('pwaThemeColor') ?: '#337ab7')
        );

        imagefill($canvas, 0, 0, $this->allocate($canvas, $r, $g, $b));

        $appName = $this->config->get('pwaAppName')
            ?: $this->config->get('applicationName')
            ?: 'E';

        $letter = strtoupper(mb_substr(trim((string) $appName), 0, 1));

        if (!preg_match('/^[A-Z0-9]$/', $letter)) {
            $letter = 'E';
        }

        // Scale the built-in font up to ~50% of the icon height.
        $font = 5;
        $charWidth = max(1, imagefontwidth($font));
        $charHeight = max(1, imagefontheight($font));

        $letterImage = imagecreatetruecolor($charWidth, $charHeight);
        imagefill($letterImage, 0, 0, $this->allocate($letterImage, $r, $g, $b));
        imagestring($letterImage, $font, 0, 0, $letter, $this->allocate($letterImage, 255, 255, 255));

        $targetHeight = (int) ($size * 0.5);
        $targetWidth = (int) ($charWidth * $targetHeight / $charHeight);

        imagecopyresized(
            $canvas,
            $letterImage,
            (int) (($size - $targetWidth) / 2),
            (int) (($size - $targetHeight) / 2),
            0,
            0,
            $targetWidth,
            $targetHeight,
            $charWidth,
            $charHeight
        );

        ob_start();
        imagepng($canvas);
        $result = ob_get_clean();

        return $result !== false ? $result : null;
    }

    /**
     * @param int<0, 255> $r
     * @param int<0, 255> $g
     * @param int<0, 255> $b
     */
    private function allocate(\GdImage $image, int $r, int $g, int $b): int
    {
        return (int) imagecolorallocate($image, $r, $g, $b);
    }

    /**
     * @return array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>}
     */
    private function parseHexColor(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            return [51, 122, 183];
        }

        $value = (int) hexdec($hex);

        return [($value >> 16) & 0xFF, ($value >> 8) & 0xFF, $value & 0xFF];
    }
}
