<?php

namespace App\Infra;

/**
 * Small JPEG previews for task lists, cached on disk (images never change after upload).
 */
final class Thumbnails
{
    public const WIDTH = 320;

    public function __construct(private readonly string $cacheDir)
    {
    }

    /**
     * Returns the path of the cached thumbnail, creating it from $source() if needed.
     *
     * @param callable(): string $source returns the original image bytes
     */
    public function path(string $objectKey, callable $source): string
    {
        $path = $this->cacheDir.'/'.sha1($objectKey).'.jpg';
        if (is_file($path)) {
            return $path;
        }
        if (!is_dir($this->cacheDir) && !mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException('Cannot create '.$this->cacheDir);
        }

        $jpeg = self::resize($source(), self::WIDTH);
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, $jpeg);
        rename($tmp, $path);

        return $path;
    }

    public static function resize(string $imageBytes, int $width): string
    {
        $src = imagecreatefromstring($imageBytes);
        if ($src === false) {
            throw new \RuntimeException('Unsupported image format');
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $newW = min($width, $w);
        $newH = max(1, (int) round($h * $newW / $w));

        $dst = imagecreatetruecolor($newW, $newH);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);

        ob_start();
        imagejpeg($dst, null, 82);

        return (string) ob_get_clean();
    }
}
