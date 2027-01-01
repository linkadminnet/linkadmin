<?php

namespace App\Admin\Forms\Rbac;

use App\Admin\Models\UserRule;
use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Common\Models\AdminRule;
use App\Common\Rules\TablerIconRule;
use App\Common\Services\Rbac\RuleGuardService;
use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\Rbac\FrameworkRuleTree;
use App\Common\Support\Rbac\RbacDomain;
use App\Common\Support\Rbac\RuleNaming;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ⚠️ 「(name, guard) 唯一」与「guard 不可改」写成 rules() 里的闭包；菜单字段只对后台域生效 —— 前台规则表只有能力规则。
 */
class RuleForm extends FormRequest
{
    use HandlesScenario;
    use HasFieldConstraints;

    /** 表单里的「节点类型」选项 —— view-only，不是表列；⚠️ const 里存英文原文（不能调 `__()`），已翻译文案走 `typeOptions()`。 */
    public const TYPE_OPTIONS = [
        'menu' => 'common.administrator.menu_node',
        'file' => 'admin.rbac.permission_node',
    ];

    /** 「节点类型」下拉的已翻译选项（key 与 {@see TYPE_OPTIONS} 逐字一致）；⚠️ const 位置不允许函数调用 → `TYPE_OPTIONS` 只能存英文原文。 */
    public static function typeOptions(): array
    {
        return array_map(
            static fn (string $label): string => __($label),
            self::TYPE_OPTIONS
        );
    }

    /** update 场景当前行 id —— unique 检查要放过它。由 normalizeInput() 记录。 */
    protected ?int $ignoreId = null;

    /** 本次校验的完整输入；⚠️ 闭包规则里读不到请求数据 —— `CrudController::validateScenario()` 用 `new ()` 跳过容器，FormRequest 没绑 request。 */
    protected array $normalizedInput = [];

    /** 本次提交是否改了归属；归属 = 规则名里的插件标识前缀 → 改归属 = 改 name → 插件规则的「name 不可改」规则要让路。 */
    protected bool $ownerChanged = false;

    public function rules(): array
    {
        if ($this->scenario() === FormAction::Index->value) {
            return [
                'search' => 'nullable|string|max:100',
                'guard' => 'nullable|string|max:64',
                'page' => 'sometimes|integer|min:1',
            ];
        }

        if ($this->scenario() === FormAction::Delete->value) {
            return ['id' => 'required|integer|min:1'];
        }

        $required = $this->isCreate() ? 'required' : 'sometimes';

        $rules = [
            'name' => [$required, 'string', 'max:100', $this->uniqueNameGuardRule(), $this->pluginNameImmutableRule()],
            'title' => ['nullable', 'string', 'max:100'],
            'guard' => [$required, 'string', 'max:64', Rule::in($this->guardValues()), $this->builtinImmutableRule('guard')],
            'parent_id' => ['nullable', 'integer', 'min:0'],
            // 「归属」：系统 + 本地插件（标识）—— 存标识、展示名称。
            'owner' => ['nullable', 'string', 'max:64', Rule::in(array_keys($this->ownerOptions()))],
            'note' => ['nullable', 'string', 'max:200'],
            // ⚠️ **不收 `sort`** —— 排序值 = 建行 id（见 `HasSortById`），表单里不展示、不设置。
            'status' => [$required, 'boolean'],
        ];

        // ⚠️ **菜单字段只对后台域生效** —— 前台规则表没有这些列
        if ($this->isAdminDomain()) {
            $rules['type'] = [$required, 'string', Rule::in(array_keys(self::typeOptions()))];
            // ★ `is_menu` 是由 `type` 翻出来的真实列 → 必须有规则：没规则的字段会被悄悄丢掉 → 列落默认值 0 → 「菜单节点」建出来成了权限节点。
            $rules['is_menu'] = ['nullable', 'integer', 'in:0,1'];
            // 菜单地址只允许站内路径或 http(s) —— 伪协议（javascript: / data:）会变成存储型 XSS
            $rules['menu_url'] = ['nullable', 'string', 'max:255', 'regex:#^(?:/(?!/)|https?://)#i'];
            // 图标必须落在框架固定图标集内 —— 白名单外的图标静默渲染成空白，`TablerIconRule` 把这种静默失败变成保存时的明确报错；⚠️ max 255（原 32）：图标字段也可能存图片路径，32 会截断。
            $rules['menu_icon'] = ['nullable', 'string', 'max:255', new TablerIconRule];
            $rules['is_expand'] = ['nullable', 'boolean', $this->expandRule()];
        }

        return $rules;
    }

    /** 当前是不是后台域（`sys_admin_rule`，带菜单字段）。 */
    protected function isAdminDomain(): bool
    {
        return RbacDomain::fromRequest()->key !== RbacDomain::USER;
    }

    /**
     * ⚠️ 与表单下拉同一份（{@see RuleGuardService}）⇒ 界面上能选的一定存得进去；域由路由族决定（`admin.rule.*` / `admin.user_rule.*`）。
     *
     * @return array<int,string>
     */
    protected function guardValues(): array
    {
        return app(RuleGuardService::class)->values(RbacDomain::fromRequest());
    }

    /**
     * ⚠️ 当前这一行的归属一定要在列 —— 归属的插件被停用后既不在「已启用」名单里，也不在列 → 表单选了它也被判「无效」→ 改个标题都存不进去。
     *
     * @return array<string,string>
     */
    protected function ownerOptions(): array
    {
        $owners = app(RuleOwnerService::class);

        $options = $owners->options(true);

        if ($this->ignoreId !== null) {
            $name = (string) ($this->ruleModel()::query()->where('id', $this->ignoreId)->value('name') ?? '');
            if ($name !== '') {
                $identifier = $owners->identifierOf($name);
                if (! isset($options[$identifier])) {
                    $options[$identifier] = $owners->optionLabel($identifier);
                }
            }
        }

        return $options;
    }

    /** 规则名是不是框架内置规则（`config/rbac.php` 规则树里声明的那些）；⚠️ 覆盖菜单 + 动作权限两类节点（规则树里同属一棵树），框架菜单行同样受「归属不可改」保护。 */
    protected function isBuiltinRuleName(string $name): bool
    {
        return in_array($name, app(FrameworkRuleTree::class)->names(), true);
    }

    /**
     * ⚠️ 规则表按身份域拆开 → 唯一性检查、列探测、归属改写都要落在当前域那张表上；域由路由族决定。
     */
    protected function ruleModel(): string
    {
        return RbacDomain::fromRequest()->key === RbacDomain::USER ? UserRule::class : AdminRule::class;
    }

    /** (name, guard) 组合唯一，放过当前编辑行；⚠️ 规则表按域拆开 → 唯一性要查当前域那张表（两张表各有自己的 (name, guard) 唯一键）。 */
    protected function uniqueNameGuardRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail): void {
            // ⚠️ 读 `$this->normalizedInput`，不能读 `$this->input()`：FormRequest 是 new 出来的（没绑 request）→ input() 恒为 null，唯一性检查从不生效 → 重复名直接 500。
            $guard = trim((string) ($this->normalizedInput['guard'] ?? ''));
            if ($value === '' || $guard === '') {
                return;
            }

            $exists = $this->ruleModel()::query()
                ->where('name', $value)
                ->where('guard', $guard)
                ->when($this->ignoreId !== null, fn ($q) => $q->where('id', '!=', $this->ignoreId))
                ->exists();

            if ($exists) {
                $fail(__('admin.rbac.rule_value_guard_guard_exists', [
                    'value' => $value,
                    'guard' => $guard,
                ]));
            }
        };
    }

    /** 框架内置规则（name 不以 `addon.` 开头）的 guard 不可改；插件规则（`addon.<x>.…`）的 guard 同样不可改 —— 它由插件配置生成。 */
    protected function builtinImmutableRule(string $field): \Closure
    {
        // ⚠️ $field 必须显式 use —— 闭包不会自动继承外层函数的变量
        return function (string $attribute, $value, \Closure $fail) use ($field): void {
            if ($this->ignoreId === null) {
                return;
            }

            $current = $this->ruleModel()::query()->where('id', $this->ignoreId)->first();
            if (! $current) {
                return;
            }

            if ((string) $current->{$field} !== (string) $value) {
                $fail(__('admin.rbac.field_built_rule_modified', ['field' => $field]));
            }
        };
    }

    /** 「展开」标记的约束；⚠️ 跨字段取值一律读 `$this->normalizedInput`（见类属性上的说明）。 */
    protected function expandRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail): void {
            if ((int) filter_var($value, FILTER_VALIDATE_BOOLEAN) !== 1) {
                return;   // 没标记「展开」→ 无约束
            }

            $input = $this->normalizedInput;

            if (($input['type'] ?? null) !== 'menu' || (int) ($input['parent_id'] ?? 0) !== 0) {
                $fail(__('admin.rbac.only_top_level_menu_nodes_marked_expanded'));

                return;
            }

            $exists = $this->ruleModel()::query()
                ->where('is_expand', 1)
                ->where('is_menu', 1)
                ->where('parent_id', 0)
                ->when($this->ignoreId !== null, fn ($q) => $q->where('id', '!=', $this->ignoreId))
                ->exists();

            if ($exists) {
                $fail(__('admin.rbac.only_one_top_level_menu_marked_expanded'));
            }
        };
    }

    /**
     * 插件规则的 name 不可改 —— 它由插件 Config 生成，手改后下次 `addon:enable` 会被覆盖；⚠️ 例外：改了「归属」→ 换归属必然换 name → 这时不再拦。
     */
    protected function pluginNameImmutableRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail): void {
            if ($this->ignoreId === null) {
                return;
            }

            if ($this->ownerChanged) {
                return;   // 归属改了 → name 前缀跟着变是预期行为
            }

            $current = $this->ruleModel()::query()->where('id', $this->ignoreId)->first();
            if (! $current) {
                return;
            }

            if (! RuleNaming::isAddonRule($current->name)) {
                return;
            }

            if ((string) $current->name !== (string) $value) {
                $fail(__('admin.rbac.name_plugin_rule_modified_generated'));
            }
        };
    }

    /** 输入归一化（基类 validateScenario 在跑校验前调用，先于 rules()）：type → is_menu；boolean / 整数强转。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        if (in_array($this->scenario(), [FormAction::Index->value, FormAction::Delete->value], true)) {
            return $input;
        }

        $this->ignoreId = $currentId !== null ? (int) $currentId : null;
        $this->normalizedInput = $input;

        if (array_key_exists('status', $input)) {
            $input['status'] = (int) filter_var($input['status'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('is_expand', $input)) {
            $input['is_expand'] = (int) filter_var($input['is_expand'], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['parent_id'] as $intField) {
            if (isset($input[$intField]) && $input[$intField] !== '') {
                $input[$intField] = (int) $input[$intField];
            }
        }

        // ⚠️ **只有后台域有 `type` / `is_menu`** —— 前台规则表是纯能力规则表
        if ($this->isAdminDomain() && isset($input['type'])) {
            $input['is_menu'] = $input['type'] === 'menu' ? 1 : 0;
            /*
             * ⚠️ `sys_admin_rule` 没有 type 列了 → 它绝不能进库；但这里不能 unset —— `normalizeInput()` 的返回值就是校验用的数据。
             */
        }

        // 「归属」存在 name 的插件标识前缀里：归属 = 系统 → name 剥掉 `addon.<x>.`；归属 = 插件 X → name 落到 `addon.X.<guard>.<path>`；⚠️ owner 不是表列 → 归一化后 unset（否则写库报 Unknown column）。
        if (array_key_exists('owner', $input)) {
            $owner = trim((string) $input['owner']);
            unset($input['owner']);

            if ($owner !== '') {
                $guard = (string) ($input['guard'] ?? 'admin');
                $name = (string) ($input['name'] ?? '');

                if ($name !== '') {
                    $ownerService = app(RuleOwnerService::class);

                    // 现状归属（编辑时按库里那一行算；新增时按提交的名字算）
                    $currentName = $name;
                    if ($this->ignoreId !== null) {
                        $row = $this->ruleModel()::query()->where('id', $this->ignoreId)->first(['name']);
                        $currentName = $row ? (string) $row->name : $name;
                    }

                    $currentOwner = $ownerService->identifierOf($currentName);
                    $this->ownerChanged = ($currentOwner !== $owner);

                    if ($this->ownerChanged) {
                        // ⚠️ 框架内置规则的归属不可改 —— 改名 = 路由鉴权按名字推导不到 → 非超管全员 403；这里不改名，让下面的校验规则给出明确报错。
                        if ($this->isBuiltinRuleName($currentName)) {
                            // ⚠️ 直接抛 —— `owner` 字段在归一化后就被 unset 了 → rules() 里的闭包规则**不会触发**（字段不在待校验数据里）。
                            throw ValidationException::withMessages([
                                'owner' => __("admin.rbac.ownership_framework_built_rule_modified"),
                            ]);
                        } else {
                            $input['name'] = $ownerService->rewriteName($name, $guard, $owner);
                        }
                    }
                }
            }
        }

        // 表单不再暴露这些列 —— 防止前端塞进来改坏插件归属 / 引擎行为
        foreach (['condition', 'menu_route', 'source'] as $hidden) {
            unset($input[$hidden]);
        }

        return $input;
    }

    public function messages(): array
    {
        return [
            'name.required' => __('admin.rbac.fill_rule_name'),
            'name.max' => __('admin.rbac.rule_name_most_100_characters'),
            'guard.required' => __('admin.rbac.fill_guard'),
            'guard.in' => __('admin.rbac.guard_registered_area_value_rule_table'),
            'type.required' => __('admin.rbac.select_type'),
            'type.in' => __('admin.rbac.type_only_menu_file'),
            'menu_url.regex' => __('admin.rbac.menu_url_site_path_starting_http_s'),
        ];
    }

    public function attributes(): array
    {
        return $this->ruleModel()::labels();
    }
}
