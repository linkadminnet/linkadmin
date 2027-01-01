<?php

namespace App\Common\Support\Captcha;

use App\Common\Contracts\CaptchaProviderInterface;

/**
 * 多 captcha provider addon 的中央注册表；生效顺序：**插件 provider 优先 → 框架内置 → 无验证码**。
 * 抢占位 = `sys_setting.captcha.active`（框架启停插件时自动维护），默认 = `config('captcha.provider')`，开关 = `config('captcha.enabled')`。
 */
class CaptchaManager
{
    /** @var array<string, CaptchaProviderInterface> name => provider */
    private array $providers = [];

    /** 注册一个 provider；同 name 二次注册直接覆盖。 */
    public function register(CaptchaProviderInterface $provider): void
    {
        $this->providers[$provider->name()] = $provider;
    }

    /** 当前生效的 provider。
     * @param  string  $area  'admin' | 'web'
     */
    public function provider(string $area = 'admin'): ?CaptchaProviderInterface
    {
        if (! $this->enabled() || ! $this->areaEnabled($area)) {
            return null;
        }

        // ⚠️ 插件 provider 优先 —— DB 里残留着一个已卸载插件的名字（provider 没注册）→ 落回框架默认，不报错。
        $name = $this->activeSetting();
        if ($name !== '') {
            $plugin = $this->resolveProvider($name);
            if ($plugin) {
                return $plugin;
            }
        }

        $default = (string) config('captcha.provider', 'image');

        return $this->providers[$default] ?? null;
    }

    /**
     * 按 DB 里的 active 名找 provider。
     * ⚠️ 两种写法都要认：provider 注册名（`turnstile`）与插件名（`captcha-turnstile`）—— 框架写进 DB 的是插件名，去掉 `captcha-` 前缀再试一次。
     */
    private function resolveProvider(string $name): ?CaptchaProviderInterface
    {
        if (isset($this->providers[$name])) {
            return $this->providers[$name];
        }

        if (str_starts_with($name, 'captcha-')) {
            $alias = substr($name, strlen('captcha-'));
            if (isset($this->providers[$alias])) {
                return $this->providers[$alias];
            }
        }

        return null;
    }

    /** 是否有生效的 provider（给 LoginController 决定是否加 captcha_token 必填）。 */
    public function hasProvider(string $area = 'admin'): bool
    {
        return $this->provider($area) !== null;
    }

    /** 某端某场景是否要验证码（总开关 + 该场景自己的开关）。
     * @param  string  $area  'admin' | 'web'
     * @param  string  $scene  'login' | 'register'
     */
    public function enabledFor(string $area, string $scene): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        return (bool) config("captcha.areas.{$area}.{$scene}", false);
    }

    /** 实际生效的 provider 名（插件名或框架默认名）；给前端日志/调试用。 */
    public function currentName(string $area = 'admin'): ?string
    {
        return $this->provider($area)?->name();
    }

    /** 全站总开关（`captcha.enabled`）。 */
    private function enabled(): bool
    {
        return (bool) config('captcha.enabled', true);
    }

    /** 该端是否还有场景开着（**推导值，不是配置项**）—— 场景全关 = 该端不出现验证码 → 不解析 provider（图片/刷新端点也就 404）。 */
    private function areaEnabled(string $area): bool
    {
        $scenes = config("captcha.areas.{$area}", []);

        if (! is_array($scenes)) {
            return false;
        }

        foreach ($scenes as $on) {
            if ($on) {
                return true;
            }
        }

        return false;
    }

    /**
     * 读 `sys_setting.captcha.active`（全局 key，不带 group）。
     * ⚠️ 必须兜住异常：`sys_setting` 表没迁移（全新安装 / 迁移未跑）时查询会抛异常。
     */
    private function activeSetting(): string
    {
        // ⚠️ `setting()` 自身已兜住「表还不存在」→ 返回默认值，不会抛。
        return trim((string) setting('captcha.active', ''));
    }
}
