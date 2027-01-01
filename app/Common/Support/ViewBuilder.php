<?php

namespace App\Common\Support;

use Illuminate\Support\Facades\View;
use Illuminate\View\View as ViewInstance;

/**
 * ViewBuilder —— **视图构建器**（把视图变量一次性收进 `window.__config` 的现代写法）。
 * ⚠ 配置键名请带命名空间（如 `rbacRole`）—— `window.__config` 顶层还有框架自带的 csrf / asset / routes / perms / strings … 键，撞名会被框架那份盖掉。
 */
class ViewBuilder
{
    /** @var array<string,mixed> 视图变量 → blade 里 `$key` */
    protected array $viewData = [];

    /** @var array<string,mixed> 页面配置 → `window.__config` */
    protected array $configData = [];

    // ── 视图变量 ──────────────────────────────────────────────────────────

    /**
     * 加一个视图变量（同名覆盖）。
     *
     * @param  string  $key  blade 里的变量名
     */
    public function with(string $key, mixed $value): static
    {
        $this->viewData[$key] = $value;

        return $this;
    }

    /**
     * 批量加视图变量（同名覆盖）。
     *
     * @param  array<string,mixed>  $data
     */
    public function withMany(array $data): static
    {
        $this->viewData = array_merge($this->viewData, $data);

        return $this;
    }

    // ── 页面配置 ──────────────────────────────────────────────────────────

    /**
     * 加一项页面配置 → 前端 `window.__config.<key>`。
     * ⚠ 键名带命名空间（`'rbacRole'` 而不是 `'searchList'`）—— 顶层还有框架自带键。
     */
    public function config(string $key, mixed $value): static
    {
        $this->configData[$key] = $value;

        return $this;
    }

    /**
     * 批量加页面配置（同名覆盖）。
     *
     * @param  array<string,mixed>  $data
     */
    public function configMany(array $data): static
    {
        $this->configData = array_merge($this->configData, $data);

        return $this;
    }

    // ── 渲染 ──────────────────────────────────────────────────────────────

    /**
     * 渲染视图，返回原生 View 实例（和 `View::make()` 一样，可继续 `->render()`）。
     *
     * @param  string  $viewName  视图名（`'admin::role.index'`）
     * @param  array<string,mixed>  $mergeData  本次渲染的额外数据（**优先级最高**）
     * @param  array<string,mixed>  $common  公共数据（**优先级最低** —— 如 `$errors` / `$site`）
     */
    public function make(string $viewName, array $mergeData = [], array $common = []): ViewInstance
    {
        $finalData = array_merge(
            $common,
            $this->viewData,
            $mergeData,
        );

        // 页面配置 → PageConfig（前端唯一读出口 `window.__config`）。
        // ⚠ 走 PageConfig 这条既有通道 → 前端**不需要**为新配置改读法（ESM 读 `config.page('rbacRole.searchList')`，静态 mod 直接读 `window.__config`）。
        PageConfig::instance()->mergeMany($this->configData);

        return View::make($viewName, $finalData);
    }
}
