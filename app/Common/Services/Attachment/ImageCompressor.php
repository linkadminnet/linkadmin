<?php

namespace App\Common\Services\Attachment;

use Illuminate\Http\UploadedFile;

/**
 * 图片压缩器 —— **框架基础能力**（GD，无外部依赖）；配置见 `config/upload.php` 的 `compress` 段，**默认关闭**（开启会改变所有站点的上传产物）。
 *
 * @see UploadService::compressImage()
 */
class ImageCompressor
{
    /**
     * 支持的 mime → GD 读图函数。
     *
     * ⚠️ **不含 gif** —— 动图缩放要逐帧处理，且 GIF 调色板转真彩会放大体积。
     */
    private const LOADERS = [
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png' => 'imagecreatefrompng',
        'image/webp' => 'imagecreatefromwebp',
    ];

    /** 临时文件名前缀（便于识别与清理）。 */
    private const TMP_PREFIX = 'imgcmp_';

    /** GD 是否可用（缺 GD 时框架静默跳过压缩，不影响上传）。 */
    public static function isAvailable(): bool
    {
        return function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled')
            && function_exists('imagejpeg');
    }

    /**
     * 压缩图片。
     *
     * @param  array{
     *     max_width?:  int,       // 最大宽度（0 = 不限）
     *     max_height?: int,       // 最大高度（0 = 不限）
     *     quality?:    int,       // 1-100，仅对 jpeg / webp 生效（png 是无损的，走压缩级别）
     *     min_size?:   int,       // 小于该字节数不处理（0 = 不限）
     *     mimes?:      string[],  // 参与压缩的 mime（空 = 不限）
     * }  $options
     * @return UploadedFile|null 压缩后的新文件；**null = 不适用 / 没变小 → 调用方保留原图**
     */
    public function compress(UploadedFile $file, array $options = []): ?UploadedFile
    {
        if (! self::isAvailable()) {
            return null;
        }

        $mime = strtolower((string) ($file->getClientMimeType() ?: $file->getMimeType()));
        if (! isset(self::LOADERS[$mime])) {
            return null;   // 不支持的格式（含 GIF）→ 不碰
        }

        $mimes = array_map('strtolower', (array) ($options['mimes'] ?? []));
        if ($mimes !== [] && ! in_array($mime, $mimes, true)) {
            return null;
        }

        $minSize = (int) ($options['min_size'] ?? 0);
        if ($minSize > 0 && (int) $file->getSize() < $minSize) {
            return null;   // 太小，压了也省不下几个字节
        }

        $source = $file->getRealPath();
        if (! is_string($source) || ! is_file($source)) {
            return null;
        }

        $info = @getimagesize($source);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return null;   // 读不出尺寸 → 当作非图片处理
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $quality = max(1, min(100, (int) ($options['quality'] ?? 85)));

        [$newWidth, $newHeight] = $this->targetSize(
            $width,
            $height,
            max(0, (int) ($options['max_width'] ?? 0)),
            max(0, (int) ($options['max_height'] ?? 0)),
        );

        $img = $this->load($source, $mime);
        if ($img === null) {
            return null;
        }

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            imagedestroy($img);

            return null;
        }

        if ($mime === 'image/jpeg') {
            // JPEG 没有 alpha 通道 → 先铺白底，否则原图的透明区重编码后变黑
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);
        } else {
            // PNG / WebP 保留 alpha（关混合 + 开 savealpha 才能把透明通道一起搬过去）
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }

        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($img);

        $tmp = tempnam(sys_get_temp_dir(), self::TMP_PREFIX);
        if ($tmp === false) {
            imagedestroy($canvas);

            return null;
        }

        $ok = match ($mime) {
            'image/jpeg' => @imagejpeg($canvas, $tmp, $quality),
            // PNG 无损 → 用最高压缩级别（quality 对它没有意义）
            'image/png' => @imagepng($canvas, $tmp, 9),
            'image/webp' => @imagewebp($canvas, $tmp, $quality),
            default => false,
        };
        imagedestroy($canvas);

        if (! $ok || ! is_file($tmp)) {
            @unlink($tmp);

            return null;
        }

        // 压完不比原图小 → 保留原图（压缩不该把文件撑大）
        if ((int) filesize($tmp) >= (int) $file->getSize()) {
            @unlink($tmp);

            return null;
        }

        $this->cleanupOnTerminate($tmp);

        return new UploadedFile(
            $tmp,
            $file->getClientOriginalName(),
            $mime,
            null,
            true,   // test mode：文件已经在磁盘上，不用再 move
        );
    }

    /**
     * 目标尺寸 —— **只缩不放**，并保持原比例。
     *
     * @return array{0: int, 1: int} [宽, 高]
     */
    private function targetSize(int $width, int $height, int $maxWidth, int $maxHeight): array
    {
        $scale = 1.0;

        if ($maxWidth > 0 && $width > $maxWidth) {
            $scale = min($scale, $maxWidth / $width);
        }
        if ($maxHeight > 0 && $height > $maxHeight) {
            $scale = min($scale, $maxHeight / $height);
        }

        return [
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        ];
    }

    /** 读图；调色板图（老 PNG）先转真彩，否则重采样质量差。 */
    private function load(string $path, string $mime)
    {
        $img = @call_user_func(self::LOADERS[$mime], $path);
        if ($img === false || $img === null) {
            return null;
        }

        if (! imageistruecolor($img) && function_exists('imagepalettetotruecolor')) {
            $converted = @imagepalettetotruecolor($img);
            if ($converted) {
                imagedestroy($img);
                $img = $converted;
            }
        }

        return $img;
    }

    /**
     * 请求结束时删掉临时压缩图。
     *
     * ⚠️ PHP 只清**自己**的上传临时文件，我们 `tempnam()` 造的不会自动消失 → 必须自己收。
     */
    private function cleanupOnTerminate(string $path): void
    {
        try {
            app()->terminating(static function () use ($path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
        } catch (\Throwable) {
            // 拿不到容器（纯函数式调用）→ 交给系统清理临时目录
        }
    }
}
