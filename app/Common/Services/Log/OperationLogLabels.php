<?php

namespace App\Common\Services\Log;

use Closure;

/**
 * 操作日志「动作 / 资源」语义化文字的唯一真相源。
 * ⚠️ 登记发生在 ServiceProvider::boot()（早于 SetLocale 中间件）→ 那时 locale 还是站点默认值，登记时就翻译 = 用户切语言也不变。
 */
class OperationLogLabels
{
    /**
     * 动作码 → 文案 key（**语义 key**，读取时 `__()` 按当前 locale 翻译）。
     * ⚠️ 同义码（destroy / delete）指向同一个 key，但两个码都要留 —— 库里两种码都真实存在。
     */
    protected const ACTIONS = [
        'create' => 'common.log.create',
        'update' => 'common.user.update',
        'destroy' => 'common.log.delete',
        'delete' => 'common.log.delete',
        'bulk_destroy' => 'common.administrator.bulk_delete',
        'change_password' => 'common.log.change_password',
        'update_profile' => 'common.log.update_profile',
        'enable' => 'common.region.enabled',
        'disable' => 'common.user.disabled',
        'send' => 'common.log.send',
        'install' => 'common.log.install',
        'uninstall' => 'common.log.uninstall',
        'upgrade' => 'common.log.upgrade',
        'login' => 'common.ui.log',
        'logout' => 'common.ui.log_out',
        'sort' => 'common.log.sort',
    ];

    /** 资源码 → 文案 key（**框架自己的**口径；业务资源由插件登记）。 */
    protected const RESOURCES = [
        'users' => 'common.auth.user',
        'user' => 'common.auth.user',
        'roles' => 'common.administrator.roles',
        'rules' => 'common.administrator.permission_rules',
        'addons' => 'common.log.plugin',
        'settings' => 'common.common.system_settings',
        'media' => 'common.common.media_library',
        'crud' => 'common.log.records',
    ];

    /** 插件登记的动作码 → 文案（运行时填充；插件登记覆盖框架内置）。 */
    protected static array $extraActions = [];

    /** 插件登记的资源码 → 文案（运行时填充；插件登记覆盖框架内置）。 */
    protected static array $extraResources = [];

    /** 登记一个动作码的语义化文案（插件在 ServiceProvider::boot() 里调）；闭包在读取时才跑 → 拿得到用户当前语言。
     *
     * @param  string|callable  $label  文案 key、现成文案，或**惰性求值的闭包**
     */
    public static function registerAction(string $code, string|callable $label): void
    {
        $code = trim($code);
        if ($code !== '' && $label !== '') {
            static::$extraActions[$code] = $label;
        }
    }

    /** 登记一个资源码的语义化文案（插件在 ServiceProvider::boot() 里调）。 */
    public static function registerResource(string $code, string|callable $label): void
    {
        $code = trim($code);
        if ($code !== '' && $label !== '') {
            static::$extraResources[$code] = $label;
        }
    }

    /** 动作码 → 语义化文字；**未知码返回 null**（让调用方决定兜底，别硬编一个）。
     * @param  string|null  $subAction  次级动作（`method_extra.action`，如拖动排序记的 'sort'）—— 更具体，优先用它
     */
    public static function actionLabel(?string $code, ?string $subAction = null): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        $map = array_merge(self::ACTIONS, static::$extraActions);

        $sub = trim((string) $subAction);
        if ($sub !== '' && $sub !== $code && isset($map[$sub])) {
            return static::resolve($map[$sub]);
        }

        return isset($map[$code]) ? static::resolve($map[$code]) : null;
    }

    /** 资源码 → 语义化文字；未知码返回 null。 */
    public static function resourceLabel(?string $code): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        $map = array_merge(self::RESOURCES, static::$extraResources);

        return isset($map[$code]) ? static::resolve($map[$code]) : null;
    }

    /**
     * 关键词 → 命中的动作码（列表页「按语义化文字搜日志」用）。
     * ⚠️ 列上显示的是中文、搜的也是中文 —— 只按机器码 LIKE 查会一条都搜不到。
     */
    public static function actionCodesMatching(string $keyword): array
    {
        return static::codesMatching($keyword, array_merge(self::ACTIONS, static::$extraActions));
    }

    /** 关键词 → 命中的资源码（同上）。 */
    public static function resourceCodesMatching(string $keyword): array
    {
        return static::codesMatching($keyword, array_merge(self::RESOURCES, static::$extraResources));
    }

    /**
     * 文案 key → 实际文字。
     * ⚠️ `__()` 查不到 key 时返回 key 本身（英文原文）—— 正是要的兜底：未登记的业务码也不空白。
     */
    protected static function resolve(string|callable $label): ?string
    {
        if ($label instanceof Closure) {
            $text = $label();
        } else {
            $text = __($label);
        }

        return is_string($text) ? $text : null;
    }

    /** 关键词命中的码（含文案匹配，大小写不敏感）。 */
    protected static function codesMatching(string $keyword, array $map): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $codes = [];
        foreach ($map as $code => $label) {
            $text = static::resolve($label);
            if ($text !== null && $text !== '' && mb_stripos($text, $keyword) !== false) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
