<?php

namespace App\Common\Traits;

use App\Common\Support\ViewBuilder;

/**
 * HasViewBuilder —— 给控制器基类装上「视图构建器」。
 *
 * @property-read ViewBuilder $view 视图构建器（虚拟属性，由 __get 提供）
 */
trait HasViewBuilder
{
    /**
     * 视图构建器的真实存储。
     * ⚠ 必须是普通 nullable 属性（不能是 typed property）—— PHP 不接受在 `__get()` 里初始化 typed property。
     */
    protected ?ViewBuilder $viewBuilder = null;

    /** 初始化视图构建器（基类构造器里调一次；子类不调也能用）。 */
    protected function initViewBuilder(): void
    {
        $this->viewBuilder = new ViewBuilder;
    }

    /**
     * 提供虚拟属性 `$view`（其它属性返回 null）。
     *
     * @return mixed
     */    public function __get(string $name)
    {
        if ($name === 'view') {
            return $this->viewBuilder ??= new ViewBuilder;
        }

        return null;
    }

    /** `isset($this->view)` 的语义（不定义 `__isset` 的话，虚拟属性恒为「未设置」）。 */
    public function __isset(string $name): bool
    {
        return $name === 'view';
    }
}
