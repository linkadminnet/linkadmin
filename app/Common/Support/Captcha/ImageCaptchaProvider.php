<?php

namespace App\Common\Support\Captcha;

use App\Common\Contracts\CaptchaProviderInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * 框架内置「字符图形验证码」provider（注册名 `image`）；插件 provider 经 `sys_setting.captcha.active` 抢占后它自动让位。
 * ⚠️ 无 JS 也能提交：widget 生成 key + 字符（真值存缓存）→ 表单拼成 `key:字符` 交 verify()，通过即作废。
 */
class ImageCaptchaProvider implements CaptchaProviderInterface
{
    public function name(): string
    {
        return 'image';
    }

    /** 渲染 widget（图片 + 输入框 + 隐藏 key）。
     * @param  array  $attrs  ['area' => 'admin'|'web']
     */
    public function renderWidget(array $attrs = []): string
    {
        $area = (string) ($attrs['area'] ?? 'admin');

        $key = $this->newKey();
        $this->put($key, $this->generateText());

        return view('components.captcha.image', [
            'providerName' => $this->name(),
            'formToken' => $key,
            'imageUrl' => $this->routeUrl($area, 'image'),
            'refreshUrl' => $this->routeUrl($area, 'refresh'),
            'answerLength' => (int) config('captcha.image.length', 4),
            'area' => $area,
        ])->render();
    }

    /** 校验 `key:字符`（key 由 CaptchaTokenRule 拼好；插件格式已自带 `:` 时原样透传）。 */
    public function verify(string $token, ?string $ip = null, array $context = []): bool
    {
        $pos = strpos($token, ':');
        if ($pos === false || $pos < 1) {
            return false;
        }

        $key = substr($token, 0, $pos);
        $answer = trim(substr($token, $pos + 1));
        if ($key === '' || $answer === '') {
            return false;
        }

        $record = $this->get($key);
        if ($record === null) {
            return false;   // 过期 / 不存在 / 已作废
        }

        if (! hash_equals($this->normalize((string) $record['text']), $this->normalize($answer))) {
            $this->bumpTries($key);

            return false;
        }

        $this->forget($key);   // 一次性消费，防重放

        return true;
    }

    /** 换一题 —— 生成新 key + 新字符；旧 key 立即作废。
     * @return array{form_token: string, question: string}
     */
    public function refresh(string $oldFormToken): array
    {
        if ($oldFormToken !== '') {
            $this->forget($oldFormToken);
        }

        $key = $this->newKey();
        $this->put($key, $this->generateText());

        // question 留空 —— 图片题没有「题干」，前端用 form_token 换图片 URL（data-captcha-image-url）
        return ['form_token' => $key, 'question' => ''];
    }

    /** 出图（图片端点用）—— 按 key 取真值渲染 PNG；key 不存在时重新生成一题（避免图片 404 空白）。 */
    public function image(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        $record = $this->get($key);
        if ($record === null) {
            $text = $this->generateText();
            $this->put($key, $text);
        } else {
            $text = (string) $record['text'];
        }

        return app(CaptchaImage::class)->render($text, (array) config('captcha.image', []));
    }

    // ---------------------------------------------------------------- 内部

    /** 随机 key（32 位 hex）。 */
    private function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** 随机字符（字符集可配，默认去掉易混的 0/O/1/I）。 */
    private function generateText(): string
    {
        $charset = (string) config('captcha.image.charset', '23456789ABCDEFGHJKLMNPQRSTUVWXYZ');
        if ($charset === '') {
            $charset = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        }

        $length = max(1, (int) config('captcha.image.length', 4));
        $max = strlen($charset) - 1;
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $charset[random_int(0, $max)];
        }

        return $text;
    }

    /** 大小写归一（默认不区分大小写）。 */
    private function normalize(string $text): string
    {
        $text = trim($text);
        if (! config('captcha.image.case_sensitive', false)) {
            $text = mb_strtolower($text);
        }

        return $text;
    }

    private function cacheKey(string $key): string
    {
        return 'captcha:'.$key;
    }

    private function put(string $key, string $text): void
    {
        $this->store()->put($this->cacheKey($key), ['text' => $text, 'tries' => 0], $this->ttl());
    }

    /** @return array{text: string, tries: int}|null */
    private function get(string $key): ?array
    {
        $record = $this->store()->get($this->cacheKey($key));

        return is_array($record) && isset($record['text']) ? $record : null;
    }

    private function forget(string $key): void
    {
        $this->store()->forget($this->cacheKey($key));
    }

    /** 记一次答错；超过上限直接作废该挑战。 */
    private function bumpTries(string $key): void
    {
        $record = $this->get($key);
        if ($record === null) {
            return;
        }

        $record['tries'] = (int) $record['tries'] + 1;
        if ($record['tries'] >= (int) config('captcha.image.max_tries', 3)) {
            $this->forget($key);

            return;
        }

        $this->store()->put($this->cacheKey($key), $record, $this->ttl());
    }

    private function ttl(): \DateInterval|int
    {
        return (int) config('captcha.image.expire', 300);
    }

    private function store(): Repository
    {
        $store = config('captcha.store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    /** 端点 URL —— 分端路由（admin / web 各一套）；一端被关时回落到另一端。 */
    private function routeUrl(string $area, string $name): string
    {
        $candidates = $area === 'web'
            ? ['web.captcha.'.$name, 'admin.captcha.'.$name]
            : ['admin.captcha.'.$name, 'web.captcha.'.$name];

        foreach ($candidates as $routeName) {
            if (Route::has($routeName)) {
                return route($routeName);
            }
        }

        return '#';
    }
}
