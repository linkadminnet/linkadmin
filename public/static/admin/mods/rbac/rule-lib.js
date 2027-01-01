/*!
 * mods/rbac/rule-lib.js — 规则表的**共享件**（列定义 + 父节点树交互 + crud-table 参数）。⚠️ 「权限规则」（后台端 `sys_admin_rule`）与「用户规则」（前台端 `sys_user_rule`）是两个独立模块，各有自己的视图 / mod / 端点前缀，但**表格列**与**父节点树交互**是同一套 → 放这里共用，不复制两份（复制会被死代码体检判成「跨文件重复实现」）。⚠️ **两页的差异由参数给出**：`menus: false` → 前台端去掉「菜单 / 图标」两列；`guardSearchList` → Guard 筛选下拉的选项（**筛选不挂列**）；端点前缀由各自的 mod 传入。
 * 两个规则页共用的口径：**列表里没有「Guard」列**（Guard 只是筛选维度，独立声明不挂列 → 不占列宽、不进「列设置」下拉；没有「全部」项、默认第一项）；列名 = 名称 / Route；状态列带筛选下拉（树形表里逐行筛，祖先只作上下文）。
 */

const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

/**
 * 规则表的列定义 —— ⚠️ 没有「Guard」列：Guard 是筛选维度，不是列表里的一列（筛选见 ruleTable 的 filters）。
 * @param {{menus?: boolean}} opts
 * @returns {Array<object>}
 */
export function ruleColumns(opts = {}) {
    const menus = opts.menus !== false;

    const columns = [
        {
            title: "ID",
            field: "id",
            width: 60,
            minWidth: 60,
            hozAlign: "right",
            cssClass: "text-faint",
            operate: false,
        },

        // 名称（树形折叠控件所在列）—— ⚠️ 名称是长文本，居中很难读 → 表头 + 内容都左对齐（框架默认统一居中）
        {
            title: "名称",
            field: "title",
            minWidth: 240,
            widthGrow: 1,
            search: "like",
            cssClass: "la-col-left",
            formatter: (cell) => {
                const raw = cell.getValue();
                const row = cell.getRow().getData();
                // 「展开」标识：顶级菜单的二级菜单在侧栏按一级平铺（不另开一列）
                const badge = row.is_expand
                    ? '<span class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-[10px] bg-violet-50 dark:bg-violet-500/10 text-violet-700 dark:text-violet-300">展开</span>'
                    : "";
                // ⚠️ title 为空时**不要**回退成 rule name —— 规则名很长，七八行连续会把「显示名」列撑成一片，看着像重复；这里显示「未命名」（弱化色），真正的 rule 名在右侧 Route 列。
                return raw
                    ? `<span class="text-sm font-medium text-fg">${esc(raw)}</span>${badge}`
                    : `<span class="text-xs text-faint" title="该规则未设置显示名">未命名</span>`;
            },
        },

        // Route：宽度自适应（吃掉表格剩余宽度，权重是「名称」的两倍）+ 悬停显示全名
        // ⚠️ 固定 width 时，窄屏会把 addon.yungift.admin.gift.order.* 这类长前缀截成同一个样子，连续七八行看着一模一样（用户报的「大量重复」）；⚠️ 规则名是长文本，表头 + 内容都左对齐
        {
            title: "Route",
            field: "name",
            minWidth: 260,
            widthGrow: 2,
            search: "like",
            cssClass: "la-col-left",
            formatter: (cell) => {
                const v = cell.getValue();
                return `<span class="font-mono text-xs text-fg" title="${esc(v)}">${esc(v)}</span>`;
            },
        },
    ];

    // —— 菜单 / 图标 / 权重 —— 侧栏菜单的概念 → **只有后台端**有这三列 ——
    if (menus) {
        // 菜单:只标「是菜单」的行（✓），不写「是 / 否」文字
        columns.push({
            title: "菜单",
            field: "is_menu",
            width: 80,
            minWidth: 70,
            hozAlign: "center",
            operate: false,
            formatter: (cell) =>
                cell.getValue()
                    ? window.Admin?.util?.icon?.("ti-check", "text-primary") ||
                      '<i class="ti ti-check text-primary"></i>'
                    : '',
            // ★ 导出值：布尔 → 「是 / 否」（不是 true / false）
            exportValue: (row, value) => (value ? "是" : "否"),
        });

        // 图标 —— 菜单节点的图标（字形用框架图标集的两段式写法）
        // ★ 走 Admin.util.icon()（与侧栏菜单同一口径）：它会补全漏写的基础类 —— 手工只填图标名也能渲染（直接输出 class 则会静默空白）
        columns.push({
            title: "图标",
            field: "menu_icon",
            width: 100,
            minWidth: 80,
            hozAlign: "center",
            operate: false,
            formatter: (cell) => {
                const v = cell.getValue();
                if (!v) return '';
                // ⚠️ 越界图标会**静默渲染成空白**（框架只加载固定图标集）—— 这里原样输出，与侧栏同一口径（侧栏会回落成默认图标 + 记日志）。
                return (
                    window.Admin?.util?.icon?.(String(v), "text-muted") ||
                    `<i class="${esc(v)} text-muted"></i>`
                );
            },
        });

        // ⚠️ **没有「权重」列** —— 排序值 = 建行 id，列表里不展示排序值；顺序靠拖动手柄改（值在两行之间交换）。
    }

    columns.push(
        {
            title: "状态",
            field: "status",
            width: 100,
            minWidth: 90,
            hozAlign: "center",
            operate: false,
            // 可筛选：树节点上 status 是 bool → searchListPerRow 让 crud-table 逐行筛（自身命中或任一后代命中即保留，祖先只作上下文），不是「整枝划范围」。
            search: false,
            allLabel: "全部",
            searchList: [["1", "启用"], ["0", "已禁用"]],
            searchListPerRow: true,
            formatter: (cell) => {
                const row = cell.getRow().getData();
                if (!row.status) {
                    return '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">已禁用</span>';
                }
                return '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">启用</span>';
            },
            // ★ 导出值：布尔 → 「启用 / 已禁用」（不是 true / false）
            exportValue: (row, value) => (value ? "启用" : "已禁用"),
        },

        // 归属：系统（system）还是本地插件 —— 可筛选
        // ⚠️ 存标识、展示名称 —— 筛选值 = 标识（system / center / cms…），显示 = 插件名；选项是动态的，来自树形端点返回的 owners（系统 + 本地插件）；search:false → 不参与「关键词」模糊搜
        {
            title: "归属",
            field: "owner",
            width: 150,
            minWidth: 120,
            operate: false,
            search: false,
            allLabel: "全部",
            searchList: (ctx) => {
                const out = { system: "系统" };
                const owners = ctx?.treePayload?.owners || {};
                for (const [k, v] of Object.entries(owners)) {
                    if (k !== "system") out[k] = v;
                }
                return out;
            },
            formatter: (cell) => {
                const row = cell.getRow().getData();
                const owner = cell.getValue();
                if (owner && owner !== "system") {
                    return `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30">${esc(row.owner_label || owner)}</span>`;
                }
                return '<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-surface-2 text-muted border border-line">系统</span>';
            },
            // ★ 导出值：机器码（system / 插件标识）→ 展示名（系统 / 插件名）
            exportValue: (row, value) =>
                value && value !== "system" ? row.owner_label || value : "系统",
        },

        // Guard：**不在列表里**（端是筛选维度，不是列）→ 筛选下拉声明在 `ruleTable` 的 `filters` 里。

        {
            title: "操作",
            // 三个图标按钮（编辑 / 删除 24px + 拖动手柄 28px）+ 单元格内边距 28 + 余量 → 120px
            width: 120,
            minWidth: 120,
            headerSort: false,
            hozAlign: "right",
            frozen: true,
            buttons: [
                { name: "edit", title: "编辑", icon: "ti ti-pencil", variant: "primary" },
                {
                    name: "del",
                    title: "删除",
                    icon: "ti ti-trash",
                    variant: "danger",
                    confirm: "确定删除该权限规则？",
                },
                // ★ 拖动手柄（LinkAdmin 自研风格）—— 按住它拖动改行序 → 侧栏菜单顺序同步
        // drag:true → crud-table 渲染成拖动按钮（带 draggable + data-crud-drag-id），不带 data-crud-action → 点击不会误触发 action；图标由 crud-table 给（内联 SVG —— 后台壳不加载图标字体）
                { name: "drag", title: "拖动排序", drag: true },
            ],
        }
    );

    return columns;
}

/**
 * crud-table 的初始化参数 —— 树形数据源 / 拖动排序 / 增删改端点；⚠️ base = 本模块的端点前缀（/admin/rule 或 /admin/user_rule）—— 域由路由决定 → 端点前缀写错会打到另一张规则表上。
 * @param {{base: string, table: string, columns: Array<object>, guardSearchList?: object, export?: object}} opts
 */
export function ruleTable(opts) {
    const base = opts.base;
    const guardSearchList = opts.guardSearchList ?? {};

    return {
        table: opts.table,

        // ── 树形模式 ─────────────────────────────────────────
        //   一次性拉全量，后端按 parent_id 构树（children 挂 `_children`）
        tree: {
            url: `${base}/tree`,
            childColumn: "title",
            startExpanded: false,
            searchFields: ["title", "name"],
            // ★ **服务端筛选** —— 检索项（关键词 / 状态 / 归属 / Guard）点「搜索」才发请求，服务端筛完再构树；不在浏览器里递归过滤整棵树（规则一多就卡）。
            //   端点参数：q / status / owner / guard（空值不参与）。
            serverFilter: true,
            // 每层缩进（Tabulator 默认 9px 看不出层级）—— 调用方传；⚠️ 要与 admin.css 里该表的 --la-tree-indent 保持一致
            indent: opts.indent,
        },

        // ── 拖动排序 ─────────────────────────────────────────
        // 树形表走 crud-table 的自实现 HTML5 拖放（Tabulator 的 movableRows 与 dataTree 不兼容），语义是「同一层级内换位」；handle:'actions' → 手柄在操作列里，不再插独立手柄列；⚠️ 只有树形表能这么用（平铺表要 Tabulator 的列级 rowHandle）
        sortable: {
            url: `${base}/sort`,
            idField: "id",
            handle: "actions",
            successMessage: "排序已保存",
        },

        add_url: `${base}/create`,
        edit_url: `${base}/update?id={id}`,
        del_url: `${base}/delete`,
        pageSize: 100,

        // ★ **Guard 筛选：不挂列**（`cfg.filters`）—— 列表里没有「Guard」这一列，端只是一个筛选维度；筛完照旧发 `?guard=<端>` 给树形端点。
        //   没有「全部」项 → 必须选一个端，默认第一项；树形表里是「划范围」（不符合的整枝不出现）。
        filters: Object.keys(guardSearchList).length
            ? [{ field: "guard", title: "Guard", options: guardSearchList, allowAll: false }]
            : [],

        // ★ **导出按钮：表配置驱动**（视图里不再手写按钮）—— 框架按这份声明注入「导出」下拉按钮，文件名基名各格式各拼自己的扩展名。
        ...(opts.export ? { export: opts.export } : {}),

        columns: opts.columns,
    };
}

/**
 * 规则表单（新增 / 编辑）—— 父节点下拉 + 类型联动。
 * ⚠️ **必须是模块级函数**，不能写成 export default 对象的方法 —— core.js 的 boot 是 `const fn = module[action]; fn(Admin)`（脱离对象调用），严格模式下 `this === undefined`；表单里**没有**「节点类型」下拉时（前台端）→ 类型联动自动跳过（元素不存在）。
 */
export function setupRuleForm() {
    const form = document.querySelector("form[data-form-shell]");
    if (!form) return;

    const guardSel = form.querySelector('[name="guard"]');
    let parentSel = form.querySelector("[data-parent-select]");

    // 候选项快照（服务端给的 JSON）：[{id,label,guard,level}] —— 重建时要靠它，不能从 DOM 的 option 上读；⚠️ 解析失败 = null（不是空数组）：空数组会让重建把候选清成只剩「顶级」→ 保存时父节点被静默挪走
    let allOptions = null;
    try {
        allOptions = JSON.parse(parentSel?.dataset.parentOptions || "[]");
    } catch (e) {
        console.warn("[rule-lib] 父节点候选项解析失败", e);
    }
    const topLabel = parentSel?.querySelector('option[value="0"]')?.textContent?.trim() || "顶级";

    // —— Guard 联动：父节点候选按端过滤 —— ⚠️ 父节点是 preline HSSelect，它构造时把 option 快照进内部，改 option 不生效 → 只能换元素重建
    const applyParentGuard = (userChanged) => {
        if (!parentSel || allOptions === null) return;
        const guard = guardSel ? guardSel.value : "";
        const current = parentSel.value;

        const list = allOptions.filter((o) => !guard || o.guard === guard);
        /* ⚠️ **载入时不藏当前选中的那一项** —— 父节点在别的端时（表单允许这么挂），藏掉它就等于把父节点**悄悄改成「顶级」** → 保存后规则被无声地挪走。用户**主动切端**时才落回「顶级」（挂到别的端的父节点上 = 规则树被打散）。 */
        if (!userChanged && current !== "0" && !list.some((o) => String(o.id) === current)) {
            const cur = allOptions.find((o) => String(o.id) === current);
            if (cur) list.push(cur);
        }
        const next = current === "0" || list.some((o) => String(o.id) === current) ? current : "0";

        const options = [{ value: "0", label: topLabel }, ...list.map((o) => ({ value: String(o.id), label: o.label }))];
        options.forEach((o) => {
            o.selected = o.value === next;
        });

        parentSel = window.Admin.libs.select.rebuild(parentSel, options);

        // ⚠️ 重建后要重算一次显隐 —— 重建可能把父节点落回「顶级」（parent_id 变了）→「展开」那块（data-visible="type=menu&&parent_id=0"）的可见性跟着变；visible.js 的 change 监听比本文件的早注册 → 那次重算读到的是重建前的值
        window.Admin?.libs?.visible?.applyVisibility?.(form);
    };

    // ⚠️ 类型联动（图标 / URL / 展开 三块的显隐）已交给 data-visible（框架口径）：视图里写 data-visible="type=menu" 等，由框架的 visible.js 统一接管（隐藏 → 控件 disabled → 不提交；显示 → 恢复）
        // ⚠️ 别再手写 classList.toggle("hidden") —— 那样控件被隐藏时 disabled、显示后不恢复 → 条件满足后字段仍是禁用 → 值静默丢失（保存时压根不提交）

    guardSel?.addEventListener("change", () => applyParentGuard(true));

    applyParentGuard(false);
}
