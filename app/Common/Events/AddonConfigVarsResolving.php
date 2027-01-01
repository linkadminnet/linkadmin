<?php

namespace App\Common\Events;

use Illuminate\Support\Facades\Log;

/**
 * 插件配置页的「变量征集」事件 —— 插件提供任意命名变量（`config.php` 用 `addon_config_var('名字')` 引用，变量名不带插件前缀）。
 * ⚠️ 只在配置页渲染时派发 → 这里的查询只在打开配置页时跑一次；监听器必须自己判目标插件，否则变量串到别的插件配置页。
 */
class AddonConfigVarsResolving
{
    /** @var array<string, mixed> */
    protected array $vars = [];

    public function __construct(protected readonly string $addon) {}

    /** 目标插件名（= 正在渲染哪个插件的配置页）。 */
    public function addon(): string
    {
        return $this->addon;
    }

    /**
     * @param  mixed  $value  任意值；闭包 = 惰性（解引用那一刻才调用）
     */
    public function set(string $name, mixed $value): void
    {
        $name = trim($name);

        if ($name === '') {
            return;
        }

        // ⚠️ 同名重复提供 → 后者静默覆盖前者
        if (array_key_exists($name, $this->vars)) {
            Log::warning(
                '[addon-config] 变量「'.$name.'」被重复提供（目标插件 '.$this->addon.'）—— 后者覆盖前者'
            );
        }

        $this->vars[$name] = $value;
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    public function setMany(array $vars): void
    {
        foreach ($vars as $name => $value) {
            $this->set((string) $name, $value);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->vars;
    }
}
