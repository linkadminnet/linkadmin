<?php

namespace App\Common\Services\Attachment;

use App\Common\Models\Attachment;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Support\Facades\Storage;

/**
 * 媒体库缩略图 —— 把**本地盘**的图片缩到指定宽度，缓存成 JPEG。
 * ⚠️ 压缩分两层：基础压缩在框架（`ImageCompressor`，上传时限宽高 + 重编码）；本服务只按宽度档位出缩略图。
 */
class MediaThumbnailService
{
    /** 缩略图缓存目录（相对 storage/app）。 */
    public const CACHE_DIR = 'media-thumbs';

    /**
     * 允许的宽度档位 —— 请求的宽度会**就近吸附**到其中一档。
     * 目的：防止有人请求 `?w=4000` 把内存打爆，同时让缓存命中率不因宽度抖动而失效。
     */
    public const WIDTHS = [96, 160, 240, 320, 480, 640];

    public static function isAvailable(): bool
    {
        return function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled')
            && function_exists('imagejpeg');
    }

    public function normalizeWidth(int $width): int
    {
        if ($width <= 0) {
            return self::WIDTHS[2];
        }

        $best = self::WIDTHS[0];
        $diff = PHP_INT_MAX;
        foreach (self::WIDTHS as $w) {
            $d = abs($w - $width);
            if ($d < $diff) {
                $diff = $d;
                $best = $w;
            }
        }

        return $best;
    }

    /** 缓存文件的绝对路径（**不一定存在**）。 */
    public function cachePath(Attachment $att, int $width): string
    {
        return storage_path('app/'.self::CACHE_DIR.'/'.$this->cacheKey($att).'-'.$this->normalizeWidth($width).'.jpg');
    }

    /**
     * 缩略图缓存的键 —— **按物理文件**（disk + path），不按附件行 id。
     * ⚠️ 同内容去重后同一份文件会有多行 ⇒ 按 id 会给同一张图生成 N 份缩略图；**必须带 disk**（不同盘上可能有同名 path）。
     */
    protected function cacheKey(Attachment $att): string
    {
        return substr(sha1((string) $att->disk.'|'.(string) $att->path), 0, 16);
    }

    /**
     * 取缩略图（命中缓存直接返回）—— 没有就现生成一张。
     *
     * ⚠️ **任何失败都回落 null**（调用方回落原图）—— 缩略图只是省流量，不该把请求变成 500。
     *
     * @return string|null 缩略图绝对路径；**null = 取不到**（调用方回落原图）
     */
    public function make(Attachment $att, int $width): ?string
    {
        try {
            return $this->generate($att, $width);
        } catch (\Throwable) {
            return null;
        }
    }

    /** 真正的生成流程（`make()` 包了 try/catch）。 */
    private function generate(Attachment $att, int $width): ?string
    {
        if (! self::isAvailable() || ! $att->isImage()) {
            return null;
        }

        $width = $this->normalizeWidth($width);
        $target = $this->cachePath($att, $width);

        if (is_file($target)) {
            return $target;
        }

        $source = $this->sourcePath($att);
        if ($source === null) {
            return null;
        }

        $info = @getimagesize($source);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return null;
        }

        [$w, $h] = [(int) $info[0], (int) $info[1]];

        // ⚠️ GD truecolor 画布 = 宽 × 高 × 4 字节（4000×3000 就是 48MB）→ 解码前先估内存，超 `memory_limit` 就回落原图（超限是 **fatal**，catch 不住）。
        if ($this->exceedsMemoryLimit($w * $h * 4)) {
            return null;
        }

        $img = $this->load($source, (string) ($info['mime'] ?? ''));
        if ($img === null) {
            return null;
        }

        $newW = $width;
        $newH = max(1, (int) round($h * $width / $w));

        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) {
            imagedestroy($img);

            return null;
        }

        // 透明像素转 JPEG 会变黑 → 先铺一层白底
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);
        imagedestroy($img);

        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            imagedestroy($dst);

            return null;
        }

        $ok = imagejpeg($dst, $target, 82);
        imagedestroy($dst);

        return ($ok && is_file($target)) ? $target : null;
    }

    /** 再要这么多字节会不会超 `memory_limit`（`-1` = 不限 → 永不为真）。 */
    private function exceedsMemoryLimit(int $bytes): bool
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return false;
        }

        $unit = strtolower(substr($limit, -1));
        $number = (float) $limit;
        $limitBytes = match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };

        return $limitBytes > 0 && (memory_get_usage(true) + $bytes) > $limitBytes;
    }

    /** 删掉某附件的缩略图缓存（附件被删时调用）。 */
    public function forget(Attachment $att): void
    {
        $dir = storage_path('app/'.self::CACHE_DIR);
        foreach (glob($dir.'/'.$this->cacheKey($att).'-*.jpg') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** 原图在磁盘上的绝对路径（云盘 / 读不到 → null）。 */
    private function sourcePath(Attachment $att): ?string
    {
        $disk = (string) $att->disk;
        if (! StorageDiskService::isLocalDisk($disk)) {
            return null;   // 云盘对象不在本机
        }

        try {
            $path = Storage::disk($disk)->path(StoragePath::diskPath((string) $att->path));
        } catch (\Throwable $e) {
            return null;
        }

        return ($path !== '' && is_file($path)) ? $path : null;
    }

    /** 按 mime 读图（读不了返回 null）。 */
    private function load(string $path, string $mime)
    {
        $loader = match ($mime) {
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            default => null,
        };

        if ($loader === null || ! function_exists($loader)) {
            return null;
        }

        $img = @$loader($path);

        return ($img === false || $img === null) ? null : $img;
    }
}
