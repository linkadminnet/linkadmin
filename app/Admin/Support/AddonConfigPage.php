<?php

namespace App\Admin\Support;

use App\Common\Events\AddonConfigVarsResolving;
use App\Common\Helpers\RegexPattern;
use App\Common\Http\FormResponse;
use App\Common\Services\Addon\AddonConfigService;
use App\Common\Services\Log\OperationLogService;
use Illuminate\Contracts\Validation\InvokableRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;

/**
 * ⚠️ 框架「插件管理 → 配置」与插件自带 standalone 配置页共用这一份；口径是「文件是种子、表是权威」（值以 `sys_addon_config` 为准）。
 */
class AddonConfigPage
{
    public function __construct(
        protected readonly AddonManager $manager,
    ) {}

    /** 插件目录（不存在 → 404）。 */
    public function addonDir(string $name): string
    {
        $dir = $this->manager->path($name);

        if (! is_dir($dir)) {
            abort(404, __('admin.addon.plugin_name', ['name' => $name]));
        }

        return $dir;
    }

    /**
     * @param  array<string, mixed>  $extra  追加的 view 变量（如 title / formAction）
     * @param  array<int, string>|null  $groups  只看这几组（null = 全部分组）
     * @return array<string, mixed>
     */
    public function viewData(string $name, array $extra = [], ?array $groups = null): array
    {
        $addonDir = $this->addonDir($name);
        $manifest = AddonManifest::fromPath($addonDir);

        // 文件字段清单（种子源）+ 表里的字段（元数据 + 值，权威）→ 合并
        $definition = AddonConfigDefinition::parse($addonDir);

        // ⚠️ **必须传 $name** —— 漏传 → `translateFieldText(null, …)` 返回原文 → **配置页永远是英文/源语言**，而保存时（configStore 走 fields(..., $name)）又是译过的 → 同一个字段，渲染和校验两套文案。
        // ★ **变量征集 + 解引用**（config.php 里的 addon_config_var('x') → 真值）—— 只有渲染路径需要；store()（校验）不查。
        $vars = $this->collectVars($name);
        $fields = $this->resolveVars($this->fieldsOf($name), $vars);

        // ★ 分组过滤 —— 插件按分组开多个配置入口时，只留本次要看的那几组
        if ($groups !== null && $groups !== []) {
            $fields = $this->filterByGroups($fields, $groups);
        }

        $groupLabels = $this->groupLabels($fields, $definition->groups(), $groups);
        $grouped = $this->grouped($fields, $groupLabels);
        $values = $this->values($fields);

        return array_merge([
            'title' => __('admin.addon.configuration_name', ['name' => $manifest->displayName()]),
            // 页面标题块 —— **没有默认值**：不传 title 就不渲染标题块，页面只剩页签条。
            'pageTitle' => null,
            'pageDesc' => null,
            'name' => $name,
            'manifest' => $manifest,
            'mode' => 'grouped',
            'fields' => $fields,
            'grouped' => $grouped,
            'groupLabels' => $groupLabels,
            'values' => $values,
            // ★ **关联配置**（config.php 顶层 `related`）—— 别的插件的配置入口，做成按钮放右上角。
            'relatedLinks' => $this->relatedLinks($definition->related()),
        ], $extra);
    }

    /**
     * ⚠️ 三种目标：`route` = 直接写路由名；`custom` = 该插件自己的配置页（`admin.addon.<插件名>.config.index`）；`default` = 框架的插件配置页（`admin.marketplace.plugins.config?name=xxx`）。路由没注册 / 插件没装 → 不给按钮（点不动的按钮比没有更糟）。
     *
     * @param  array<int, array<string, mixed>>  $related
     * @return array<int, array<string, mixed>>
     */
    private function relatedLinks(array $related): array
    {
        $links = [];

        foreach ($related as $item) {
            $addon = (string) ($item['addon'] ?? '');
            if ($addon === '') {
                continue;
            }

            $url = '';

            $explicit = trim((string) ($item['route'] ?? ''));

            if ($explicit !== '') {
                if (Route::has($explicit)) {
                    $url = route($explicit);
                }
            } elseif (($item['target'] ?? 'default') === 'custom') {
                $routeName = 'admin.addon.'.$addon.'.config.index';

                if (Route::has($routeName)) {
                    $url = route($routeName);
                }
            } else {
                // ⚠️ **目标插件没装 / 没有 config.php → 不给按钮**（框架那个配置页会开出一个**空页面**）。
                $dir = $this->manager->path($addon);

                if (is_dir($dir) && is_file($dir.'/config.php') && Route::has('admin.marketplace.plugins.config')) {
                    $url = route('admin.marketplace.plugins.config', ['name' => $addon]);
                }
            }

            if ($url === '') {
                continue;
            }

            $links[] = [
                'addon' => $addon,
                'label' => (string) ($item['label'] ?? $addon),
                'icon'  => (string) ($item['icon'] ?? ''),
                'url'   => $url,
            ];
        }

        return $links;
    }

    /**
     * ⚠️ 只在渲染配置页时派发 ⇒ 插件放在监听器里的查询只在打开配置页时跑一次；监听器抛异常 → 整个袋为空（不 500）。
     *
     * @return array<string, mixed>
     */
    private function collectVars(string $addon): array
    {
        $event = new AddonConfigVarsResolving($addon);

        try {
            event($event);
        } catch (\Throwable $e) {
            Log::warning('[addon-config] 变量征集失败（'.$addon.'）：'.$e->getMessage());

            return [];
        }

        return $event->all();
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $vars  变量袋
     * @return array<string, array<string, mixed>>
     */
    private function resolveVars(array $fields, array $vars): array
    {
        foreach ($fields as $key => $field) {
            $resolved = $this->resolveMarkers($field, $vars);

            // ⚠️ **候选项必须是数组** —— 变量解引用出来不是数组时不能硬塞（`(array) 'x'` 会变成一条假候选项，零报错）。
            $content = $resolved['content'] ?? [];
            if (! is_array($content)) {
                Log::warning('[addon-config] 字段「'.$key.'」的候选项不是数组 —— 已置空');
                $content = [];
            }
            $resolved['content'] = $content;

            // ★ **整袋挂到字段上** —— 任何 partial 都能取 `$item['vars']['xxx']`（候选型组件读的是 `content`）。
            $resolved['vars'] = $vars;

            $fields[$key] = $resolved;
        }

        return $fields;
    }

    /**
     * ⚠️ 袋里的值是闭包 → 在此刻调用（只在渲染配置页时查库）；袋里没有这个 key → 空数组 + 一条 warning（不能静默：下拉是空的，零提示）。
     */
    private function resolveMarkers(mixed $value, array $vars): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        // 精确标记 = 两个键（'@var' + '@lazy'）—— 单键会跟真候选项撞车
        if (count($value) === 2 && isset($value['@var'], $value['@lazy']) && is_string($value['@var'])) {
            $name = $value['@var'];

            if (! array_key_exists($name, $vars)) {
                Log::warning('[addon-config] 变量「'.$name.'」没人提供（插件没监听 AddonConfigVarsResolving？）');

                return [];
            }

            $resolved = $vars[$name];

            if ($resolved instanceof \Closure) {
                try {
                    $resolved = $resolved();
                } catch (\Throwable $e) {
                    Log::warning('[addon-config] 变量「'.$name.'」求值失败：'.$e->getMessage());

                    return [];
                }
            }

            return $resolved;
        }

        $out = [];

        foreach ($value as $k => $v) {
            $out[$k] = $this->resolveMarkers($v, $vars);
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<int, string>  $groups
     * @return array<string, array<string, mixed>>
     */
    public function filterByGroups(array $fields, array $groups): array
    {
        $want = array_flip(array_map('strval', $groups));

        return array_filter(
            $fields,
            fn (array $f) => isset($want[(string) ($f['group'] ?? 'default')]),
        );
    }

    /**
     * ⚠️ 用来判定「请求的分组存不存在」—— 不存在就 404，别静默出一个空配置页。
     *
     * @return array<int, string>
     */
    public function effectiveGroups(string $name): array
    {
        $fields = $this->fieldsOf($name);

        $groups = [];
        foreach ($fields as $field) {
            $g = trim((string) ($field['group'] ?? 'default'));
            $groups[$g !== '' ? $g : 'default'] = true;
        }

        return array_keys($groups);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function fieldsOf(string $name): array
    {
        return $this->fields(
            AddonConfigDefinition::parse($this->addonDir($name))->fields(),
            AddonConfigService::getAllFields($name),
            $name
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields  本次要管的字段（分组入口已先过滤过）
     * @param  array<string, mixed>  $raw  提交的 `values`
     * @return array{ok: bool, errors: array<string, array<int, string>>, message: string}
     */
    public function save(string $name, array $fields, array $raw): array
    {
        $values = $this->normalizeValues($fields, $raw);

        $errors = $this->validate($fields, $values);
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'message' => __('admin.addon.validation_failed')];
        }

        try {
            AddonConfigService::setMany($name, $values, (int) (admin_user_id() ?? 0));
        } catch (\Throwable $e) {
            OperationLogService::record(
                'update',
                'addons',
                null,
                ['label' => $name, 'keys' => array_keys($values), 'error' => $e->getMessage()],
                false,
                $e->getMessage(),
            );

            return ['ok' => false, 'errors' => [], 'message' => __('admin.addon.failed_save_msg', ['msg' => $e->getMessage()])];
        }

        OperationLogService::record(
            'update',
            'addons',
            null,
            ['label' => $name, 'keys' => array_keys($values)],
        );

        return ['ok' => true, 'errors' => [], 'message' => __('admin.addon.saved_count_settings', ['count' => count($values)])];
    }

    /**
     * 保存结果的响应 —— AJAX 走统一信封（`FormResponse`），普通 POST 走调用方给的跳转目标。
     *
     * @param  array{ok: bool, errors: array<string, array<int, string>>, message: string}  $result  {@see save()}
     * @param  callable(): RedirectResponse  $redirect  非 AJAX 分支的跳转（两个入口的目标不同）
     */
    public function respond(Request $request, array $result, callable $redirect): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            $response = $redirect();

            if ($result['errors'] !== []) {
                return $response->withErrors($result['errors'])->withInput();
            }

            return $response->with('status', $result['message']);
        }

        // ⚠️ 信封口径统一走 `FormResponse`（HTTP 恒 200；成败与字段级错误都在信封里）
        return $result['ok']
            ? FormResponse::ok($request, $result['message'], null, false)
            : FormResponse::fail($request, $result['message'], $result['errors']);
    }

    /**
     * ⚠️ 表里不再存 type / label / description / options / group / sort；表里独有的 key → 不进清单（孤儿字段）；不再兜默认值 —— `$fileFields` 是引擎 `AddonConfigDefinition::normalizeField()` 的产物，各项已归一化好（缺 name 的字段引擎直接丢弃）。
     *
     * @param  array<int, array<string, mixed>>  $fileFields
     * @param  array<string, array<string, mixed>>  $dbFields
     * @param  string|null  $name  插件名 —— 给了就把 label / hint 过一遍插件的语言包
     * @return array<string, array<string, mixed>>
     */
    public function fields(array $fileFields, array $dbFields, ?string $name = null): array
    {
        $fields = [];

        foreach ($fileFields as $f) {
            $key = (string) $f['name'];

            $db = $dbFields[$key] ?? null;

            $fields[$key] = [
                'name' => $key,
                // 标题 / 类型 / 分组 / 候选项 / 顺序 —— **全部来自文件**（表里不再存这些列）
                'label' => $this->translateFieldText($name, (string) $f['title']),
                'type' => (string) $f['type'],
                // ⚠️ **有效 cast = 显式声明的 `cast` ?? 字段的 `type`**（值按什么类型存/取）
                'cast' => (string) $f['cast'] ?: (string) $f['type'],
                'hint' => $this->translateFieldText($name, (string) $f['tip']),
                'group' => (string) $f['group'],
                'rule' => (string) $f['rule'],
                // ⚠️ 候选项来自文件 —— 声明顺序保得住（表里的 JSON 列会被 MySQL 按键长重排）
                'content' => $f['content'],
                // ⚠️ **占位提示**（不是值）—— 填了才知道该填什么的字段用它，别写进 value
                'placeholder' => $this->translateFieldText($name, (string) $f['placeholder']),
                // ⚠️ **条件显示**：`data-visible` 表达式（`字段=值` / `字段>=23` / `a=1&&b=2`）—— 条件不满足时整行隐藏，行内控件 disabled → 不参与必填校验、不提交（保存时保留现值）；例：`'visible' => 'upload_mode=server'`。
                'visible' => (string) $f['visible'],
                'default' => $f['value'],
                // ⚠️ **值以表为准**（管理员改过的）→ 表里没这一行才用文件里的出厂默认
                'value' => $db !== null ? $db['value'] : $f['value'],
                'sort' => (int) $f['sort'],
                'required' => str_contains((string) $f['rule'], 'required'),
                // ⚠️ **落盘标志**只认文件字段 —— 漏带 = 插件声明了也白声明。
                'local' => (bool) $f['local'],
                'private' => (bool) $f['private'],
                'internal' => (bool) $f['internal'],
                // ⚠️ **字段级按钮** —— 声明在字段里，渲染在控件**右侧**（只认文件里的声明）；引擎已归一成**列表**（label / icon / variant / action / url / confirm / notify）。
                'buttons' => $f['buttons'],
                // ⚠️ **选项来源**（select / selects 专用）—— 静态 / 远程（URL）两选一；⚠️ **动态候选项不走 source** —— 走 addon_config_var()（值由插件监听器现算）。
                'source' => $f['source'],
            ];
        }

        return $fields;
    }

    /**
     * ⚠️ 插件语言包走「命名空间 + group」，不进框架那条「默认命名空间」通道 → 这里显式拼命名空间去查；查不到就原样返回（存量插件写的是中文标题，不是 key）。
     *
     * @param  string|null  $name  插件名（null = 不翻译）
     */
    private function translateFieldText(?string $name, string $text): string
    {
        if ($name === null || $name === '' || $text === '') {
            return $text;
        }

        $key = "addons-{$name}::admin.{$text}";
        $translated = __($key);

        // 查不到 → `__()` 返回 key 本身（含命名空间前缀）→ 回落原文
        return $translated === $key ? $text : $translated;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, string>  $groupLabels
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function grouped(array $fields, array $groupLabels): array
    {
        $buckets = [];

        foreach ($fields as $field) {
            $g = (string) ($field['group'] ?? 'default');
            $g = $g !== '' ? $g : 'default';
            $buckets[$g][] = $field;
        }

        foreach ($buckets as $g => $list) {
            usort($list, fn ($a, $b) => ($a['sort'] ?? 0) <=> ($b['sort'] ?? 0));
            $buckets[$g] = $list;
        }

        // 分组顺序：声明顺序优先，未声明的排后面
        $ordered = [];
        foreach (array_keys($groupLabels) as $g) {
            if (isset($buckets[$g])) {
                $ordered[$g] = $buckets[$g];
                unset($buckets[$g]);
            }
        }
        foreach ($buckets as $g => $list) {
            $ordered[$g] = $list;
        }

        return $ordered;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, string>  $declared
     * @param  array<int, string>|null  $only  只保留这几组（null = 全留）
     * @return array<string, string>
     */
    public function groupLabels(array $fields, array $declared = [], ?array $only = null): array
    {
        $labels = $declared;

        $seen = [];
        foreach ($fields as $field) {
            $g = (string) ($field['group'] ?? 'default');
            $g = $g !== '' ? $g : 'default';
            $seen[$g] = true;
        }

        foreach (array_keys($seen) as $g) {
            if (! isset($labels[$g])) {
                $labels[$g] = $g;
            }
        }

        if ($only !== null && $only !== []) {
            $labels = array_intersect_key($labels, array_flip(array_map('strval', $only)));
        }

        return $labels;
    }

    /**
     * 解析字段的显示值 —— **表优先**。标量 → 字符串；数组字段 → **数组**（多选控件要拿数组比对）。
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public function values(array $fields): array
    {
        $values = [];

        foreach ($fields as $key => $field) {
            $type = (string) ($field['type'] ?? 'string');
            $value = $field['value'] ?? null;
            $isArray = is_array($value)
                || is_object($value)
                || in_array($type, ['selects', 'checkbox', 'checkboxs', 'files', 'images', 'json'], true);

            if ($isArray) {
                if (is_array($value)) {
                    $values[$key] = $value;
                } elseif (is_object($value)) {
                    $values[$key] = (array) $value;
                } else {
                    $decoded = json_decode((string) $value, true);
                    if (is_array($decoded)) {
                        $values[$key] = $decoded;
                    } else {
                        // 不是 JSON → 按逗号切（多选的紧凑写法）
                        $values[$key] = ($value === '' || $value === null)
                            ? []
                            : array_map('trim', explode(',', (string) $value));
                    }
                }

                continue;
            }

            $values[$key] = self::displayValue($value);
        }

        return $values;
    }

    /** 值 → **表单显示值**（一律字符串：bool → `'1'`/`'0'`、array → JSON 文本）—— 数组/布尔直接渲染会变 "Array" / "1"。 */
    protected static function displayValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    /**
     * 提交值归一化 —— **只接受字段清单里的 key**；没提交的字段**保留现值**（绝不用默认值覆盖）。
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    public function normalizeValues(array $fields, array $raw): array
    {
        $values = [];

        foreach ($fields as $key => $field) {
            $type = (string) ($field['type'] ?? 'string');

            // notice 是纯提示文本 —— 没有值，不入表、不参与校验
            if ($type === 'notice') {
                continue;
            }

            if (! array_key_exists($key, $raw)) {
                // 没提交 → 保留现值（表里没有就用文件默认值）
                $cur = $field['value'] ?? null;
                $values[$key] = is_array($cur)
                    ? (string) json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : self::displayValue($cur);

                continue;
            }

            $input = $raw[$key];

            // ⚠️ 全局中间件 `ConvertEmptyStringsToNull` 把 "" 变成 null —— 存回空串（「清空字段」要能存下去）。
            if ($input === null) {
                $input = '';
            }

            if (is_array($input)) {
                // 多选：过滤掉 hidden 空标记
                $clean = array_values(array_filter(
                    array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $input),
                    fn ($v) => $v !== ''
                ));
                $values[$key] = (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                continue;
            }

            $values[$key] = (string) $input;
        }

        return $values;
    }

    /**
     * 校验规则 —— 字段自己的 rule；没有 rule 的走宽松规则。
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, array<int, string>>
     */
    public function rules(array $fields): array
    {
        $rules = [];

        foreach ($fields as $key => $field) {
            if ((string) ($field['type'] ?? 'string') === 'notice') {
                continue;
            }
            $rule = trim((string) ($field['rule'] ?? ''));
            // ⚠️ **不能直接 explode('|')** —— 正则参数里的 `|` 是「或」不是分隔符（`regex:#^(?:/(?!/)|https?://)#i` 会被截成半截 → 校验直接报错）。
            $rules["values.{$key}"] = $rule !== ''
                ? array_map($this->resolveRule(...), RegexPattern::splitRules($rule))
                : ['nullable', 'string', 'max:65535'];
        }

        return $rules;
    }

    /**
     * ⚠️ Laravel 的 `ValidationRuleParser` 不解析类名字符串 —— 规则串里写类名会被当成「去调 `validateXxx` 方法」⇒ 抛「Method ... does not exist」（500）→ 这里把类名解析成对象再交给校验器；只认 `ValidationRule` / `InvokableRule` 两种现代契约。
     */
    protected function resolveRule(string $rule): mixed
    {
        if (! str_contains($rule, '\\') || ! class_exists($rule)) {
            return $rule;
        }

        $instance = app($rule);

        return ($instance instanceof ValidationRule || $instance instanceof InvokableRule)
            ? $instance
            : $rule;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, string>
     */
    public function messages(array $fields): array
    {
        $messages = [];

        foreach ($this->rules($fields) as $ruleKey => $ruleList) {
            $key = substr($ruleKey, strlen('values.'));
            $label = (string) ($fields[$key]['label'] ?? $key);

            foreach ($ruleList as $r) {
                // ⚠️ 规则对象（插件自定义规则）没有「规则名」→ 跳过，消息由规则自己给
                if (! is_string($r)) {
                    continue;
                }
                $name = explode(':', $r)[0];
                $messages[$ruleKey.'.'.$name] = __('admin.addon.invalid_value_label_hint', [
                    'label' => $label,
                    'hint' => $this->ruleHint($name),
                ]);
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, string>  $values
     * @return array<string, array<int, string>>
     */
    public function validate(array $fields, array $values): array
    {
        $rules = $this->rules($fields);
        if ($rules === []) {
            return [];
        }

        $v = Validator::make(['values' => $values], $rules, $this->messages($fields));

        return $v->fails() ? $v->errors()->toArray() : [];
    }

    /** 校验规则 → 提示后缀（可翻译）。 */
    public function ruleHint(string $rule): string
    {
        return match ($rule) {
            'required' => __('admin.addon.empty'),
            'string' => __('admin.addon.text'),
            'integer' => __('admin.addon.integer'),
            'numeric' => __('admin.addon.number'),
            'boolean' => __('admin.addon.value_invalid'),
            'email' => __('common.user.email_address_valid'),
            'array' => __('admin.addon.format_invalid'),
            'max' => __('admin.addon.exceeds_allowed_range'),
            'min' => __('admin.addon.below_allowed_range'),
            default => __('admin.addon.format_invalid'),
        };
    }
}
