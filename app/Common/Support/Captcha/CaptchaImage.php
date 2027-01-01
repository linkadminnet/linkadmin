<?php

namespace App\Common\Support\Captcha;

/**
 * 字符图形验证码的图像渲染（GD）。
 * ⚠️ 零外部依赖：优先用系统 TTF 字体（imagettftext），探测不到就退回 GD 自带点阵字体 —— 不要求 Imagick 或额外字体包。
 */
class CaptchaImage
{
    /** 常见系统字体（探测顺序）—— 命中第一个可读的就用它。 */
    private const FONT_CANDIDATES = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
        '/usr/share/fonts/TTF/DejaVuSans.ttf',
        '/System/Library/Fonts/Supplemental/Arial.ttf',
        '/System/Library/Fonts/Supplemental/Verdana.ttf',
        '/Library/Fonts/Arial.ttf',
    ];

    /** 渲染成 PNG 二进制。
     * @param  array  $opt  width / height / lines / noise / font_size / font_path
     */
    public function render(string $text, array $opt = []): string
    {
        $width = max(60, (int) ($opt['width'] ?? 130));
        $height = max(24, (int) ($opt['height'] ?? 40));

        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, true);
        imagesavealpha($image, false);

        // 背景
        imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 248, 250, 252));

        $this->drawNoise($image, $width, $height, (int) ($opt['lines'] ?? 3), (int) ($opt['noise'] ?? 120));

        $font = $this->resolveFont($opt['font_path'] ?? null);
        if ($font !== null && $this->drawTtf($image, $text, $font, (int) ($opt['font_size'] ?? 28), $width, $height)) {
            // TTF 绘制成功
        } else {
            $this->drawBitmap($image, $text, $width, $height);
        }

        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);

        return $binary;
    }

    /** 干扰线 + 噪点。 */
    private function drawNoise(\GdImage $image, int $width, int $height, int $lines, int $noise): void
    {
        for ($i = 0; $i < $lines; $i++) {
            $color = imagecolorallocate($image, random_int(150, 220), random_int(150, 220), random_int(150, 220));
            imageline(
                $image,
                random_int(0, $width),
                random_int(0, $height),
                random_int(0, $width),
                random_int(0, $height),
                $color
            );
        }

        for ($i = 0; $i < $noise; $i++) {
            $color = imagecolorallocate($image, random_int(120, 200), random_int(120, 200), random_int(120, 200));
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $color);
        }
    }

    /** TTF 字体绘制（每个字符独立随机角度/颜色/位置）。 */
    private function drawTtf(\GdImage $image, string $text, string $font, int $size, int $width, int $height): bool
    {
        if (! function_exists('imagettftext')) {
            return false;
        }

        $chars = $this->splitChars($text);
        if ($chars === []) {
            return false;
        }

        try {
            $count = count($chars);
            $slot = max(8, (int) floor(($width - 20) / $count));
            foreach ($chars as $i => $char) {
                $angle = random_int(-18, 18);
                $color = imagecolorallocate($image, random_int(20, 80), random_int(20, 80), random_int(60, 140));
                $box = imagettfbbox($size, $angle, $font, $char);
                $charWidth = max(1, $box[2] - $box[0]);
                $x = 10 + $i * $slot + random_int(0, max(0, $slot - $charWidth - 4));
                $y = (int) round($height / 2 + $size * 0.35) + random_int(-2, 2);
                imagettftext($image, $size, $angle, $x, $y, $color, $font, $char);
            }
        } catch (\Throwable $e) {
            return false;   // GD 没编 FreeType 等 → 落回点阵字体
        }

        return true;
    }

    /** 点阵字体（imagestring）—— 先画在小图上再放大，避免字太小看不清。 */
    private function drawBitmap(\GdImage $image, string $text, int $width, int $height): void
    {
        $font = 5;
        $charWidth = imagefontwidth($font);
        $charHeight = imagefontheight($font);
        $chars = $this->splitChars($text);

        if ($chars === []) {
            return;
        }

        $count = count($chars);
        $scale = max(1, (int) floor(min(($width - 12) / max(1, $count * $charWidth), ($height - 8) / $charHeight)));

        $tmp = imagecreatetruecolor($count * $charWidth + 4, $charHeight + 4);
        imagefilledrectangle($tmp, 0, 0, imagesx($tmp), imagesy($tmp), imagecolorallocate($tmp, 248, 250, 252));

        foreach ($chars as $i => $char) {
            $color = imagecolorallocate($tmp, random_int(20, 80), random_int(20, 80), random_int(60, 140));
            imagestring($tmp, $font, 2 + $i * $charWidth, 2, substr($char, 0, 1), $color);
        }

        $dstW = imagesx($tmp) * $scale;
        $dstH = imagesy($tmp) * $scale;
        imagecopyresampled(
            $image,
            $tmp,
            (int) (($width - $dstW) / 2),
            (int) (($height - $dstH) / 2),
            0,
            0,
            $dstW,
            $dstH,
            imagesx($tmp),
            imagesy($tmp)
        );
        imagedestroy($tmp);
    }

    /** 定位一个可用的 TTF 字体；找不到返回 null（调用方落回点阵字体）。 */
    private function resolveFont(?string $configured): ?string
    {
        $candidates = is_string($configured) && $configured !== ''
            ? [$configured]
            : self::FONT_CANDIDATES;

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return string[] */
    private function splitChars(string $text): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($chars) ? $chars : [];
    }
}
