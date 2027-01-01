/*!
 * mods/role.js — 角色模块的 admin 端 JS。⚠️ 角色**没有 guard 列** → 表单里没有 Guard 下拉；权限勾选树**按端分组**（后台 / 前台 / 接口），每端一块，**只有该端的规则树**，没有「该端全部」开关（端级通配已废除，授权只有 `*` 与逐条规则两种形态）。⚠️ 上级角色 = **权限上限**（可跨端）：上级没授的规则在本角色里置灰禁选；上级角色**一条规则都没有**的端，**整块不渲染**。两条联动：① 上级角色切换 → 可选权限 = 上级角色拥有的权限；② 关键词筛选 → 每棵树内整枝匹配。
 */

/* HTML 转义：与 crud-table.js 同款（formatter 内的数据需防 XSS 注入）· escapeHtml 由 core.js 注入，fallback 到 String() 避免崩 */
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

/* 权限勾选树（表单页）—— 角色 / 用户组共用（用户组没有上级角色 → 上限那套逻辑自动空转）；⚠️ 必须是模块级函数，不能写成 export default 对象的方法：core.js 的 boot() 是 `const fn = module[action]; fn(Admin)` —— 脱离对象调用，ES module 严格模式 → this === undefined → 直接抛错，而且只在 console 里留一条 error，页面看起来完全正常（权限树没有级联）。 */

export const setupPermTree = () => {
    const block = document.querySelector("[data-perm-tree-block]");
    if (!block) return;

    /* ⚠️ **幂等守卫**：Admin.boot() 可能跑两遍（admin/app.js 与 embed 内联脚本各一次）→ 跑第二遍 change 监听器绑两份 → 一次切换触发两轮请求。 */
    if (block.dataset.permTreeBound === "1") return;
    block.dataset.permTreeBound = "1";

    const treeApi = window.Admin?.libs?.tree || null;
    const parentSel = () => document.querySelector('[name="parent_id"]');
    const filterEl = block.querySelector("[data-perm-tree-filter]");
    const countEl = block.querySelector("[data-perm-tree-count]");

    /** 每端一棵树：[data-perm-tree="<端>"]。 */
    const trees = Array.from(block.querySelectorAll("[data-perm-tree]"));
    /** 每端一整块：[data-perm-guard-block="<端>"]。 */
    const guardBlocks = Array.from(block.querySelectorAll("[data-perm-guard-block]"));

    // 勾选框在节点元素的 '> div > label' 里（树组件的 markup）
    const boxOf = (el) => el.querySelector(":scope > div input[type=checkbox], :scope > label input[type=checkbox]");
    // 子节点容器（树组件用 data-tree-children；折叠交互归框架 tree.js）
    const kidsOf = (el) => {
        const wrapper = el.querySelector(":scope > [data-tree-children]");
        return wrapper ? Array.from(wrapper.children).filter((c) => c.hasAttribute("data-hs-tree-view-item")) : [];
    };

    /** 展开 / 收起一个目录节点 —— 走框架的 tree API（折叠交互只有它一份实现）。 */
    const setExpanded = (item, expanded) => {
        if (treeApi?.setExpanded) {
            treeApi.setExpanded(item, expanded);
            return;
        }
        item.setAttribute("aria-expanded", String(expanded));
        const kids = item.querySelector(":scope > [data-tree-children]");
        if (kids) {
            kids.classList.toggle("h-0", !expanded);
            kids.classList.toggle("overflow-hidden", !expanded);
            if (expanded) kids.removeAttribute("inert");
            else kids.setAttribute("inert", "");
        }
        const svg = item.querySelector(":scope > div svg");
        if (svg) svg.style.transform = expanded ? "" : "rotate(-90deg)";
    };

    /** preline HSTreeView 实例（内部 items 状态要用）—— **按树**取。 */
    const treeInstance = (treeEl) =>
        (window.$hsTreeViewCollection || []).find((c) => c?.element?.el === treeEl)?.element || null;

    /**
     * 改勾选状态 —— **三处必须同步**：DOM 的 input.checked · 节点上的 data-hs-tree-view-item JSON（isSelected）· preline HSTreeView 的**内部** items 状态。
     * ⚠️ preline 的级联（勾目录 → 带上子项 / 父节点半选）算的是**内部状态**，只改 DOM → 下一次级联按旧状态算 → 勾选与半选全错位。
     */
    const applyChecked = (treeEl, el, checked) => {
        const box = boxOf(el);
        if (!box) return;
        box.checked = checked;
        if (!checked) {
            box.indeterminate = false;
            box.removeAttribute("data-indeterminate");
        }

        const raw = el.getAttribute("data-hs-tree-view-item");
        if (raw) {
            try {
                const obj = JSON.parse(raw);
                obj.isSelected = checked;
                el.setAttribute("data-hs-tree-view-item", JSON.stringify(obj));
            } catch (e) {
                /* JSON 坏了就不动 */
            }
        }

        const item = treeInstance(treeEl)?.items?.find((it) => String(it.value) === String(box.value));
        if (item) item.isSelected = checked;
    };

    // ── 权限上限：上级角色允许的授权 ──────────────────────────
    let permittedRules = null;    // null = 不限制；否则是规则 id 数组
    const parentCache = new Map();

    const fetchParentRules = async (id) => {
        if (!id) return null;
        if (parentCache.has(id)) return parentCache.get(id);

        let v = { rules: null };
        try {
            const r = await fetch(`/admin/role/permissions?id=${id}`, { headers: { Accept: "application/json" } });
            if (r.ok) {
                const j = await r.json();
                // ⚠️ 统一信封：载荷在 data 里
                const payload = (j && j.data) || {};
                // all=true → 上级是 `*` → 不限制
                v = payload.all
                    ? { rules: null }
                    : { rules: payload.rules || [] };
            }
        } catch (e) {
            v = { rules: [] };
        }
        parentCache.set(id, v);
        return v;
    };

    /**
     * 这条规则在上级授权里吗？
     * ⚠ 上级是 `*` → 不限制（permittedRules = null）；否则只有上级逐条授过的规则可选（口径与服务端 `BuildsRuleTree::ruleTreeNodes()` 一致）。
     */
    const rulePermitted = (rid) =>
        permittedRules === null || permittedRules.has(rid);

    /**
     * 同步每个节点的「可选 / 禁选」状态。
     * ⚠️ `disabled` 类加在**节点元素**上 —— preline 的级联（selectChildren / toggleParent）按 `[data-hs-tree-view-item]:not(.disabled)` 过滤，只有加在节点上才会被级联跳过（加在 input 上不管用）。
     */
    const syncDisabled = () => {
        trees.forEach((tree) => {
            tree.querySelectorAll("[data-hs-tree-view-item]").forEach((el) => {
                const box = boxOf(el);
                if (!box) return;

                const rid = Number(box.value);
                const allowed = rulePermitted(rid);

                el.classList.toggle("disabled", !allowed);
                box.disabled = !allowed;

                // 不在权限上限内的勾选**取消掉**（禁选项本来就不该看起来像已授予）
                if (!allowed && box.checked) applyChecked(tree, el, false);
            });
        });
    };

    /**
     * 这一端在**上级角色的授权里**有没有内容。
     * ⚠️ 口径与服务端 `RoleController::hasVisibleNode()` 一致：上级授了这一端里的**某条规则** → 这一端有内容。
     */
    const guardCovered = (guard) => {
        if (permittedRules === null) return true;   // 不限制

        const tree = trees.find((t) => t.dataset.permTree === guard);
        if (!tree) return false;

        return Array.from(tree.querySelectorAll('input[type=checkbox]')).some(
            (b) => permittedRules.has(Number(b.value))
        );
    };

    /**
     * 上级角色**一条规则都没有**的端 → 整块藏掉。
     * ⚠️ 藏起来的块里的 input 会被 form.js 的 excludeHiddenInputs() 置 disabled → 不参与提交 —— 这是**要的效果**：上级不覆盖的端，它的规则不该被提交（服务端 composeRules 也会按上级上限再筛一遍）。
     */
    const syncGuardBlocks = () => {
        guardBlocks.forEach((b) => {
            b.classList.toggle("hidden", !guardCovered(b.dataset.permGuardBlock));
        });
    };

    /**
     * 可见性统一算一次（关键词整枝匹配 + **上级角色的权限上限**）。
     * ⚠️ 三套筛选共用 `hidden` class —— 分开写会互相覆盖（一个 unhide 掉另一个 hide 的节点），所以合成一次算。
     */
    const applyVisibility = () => {
        const kw = (filterEl?.value || "").trim().toLowerCase();
        let leaves = 0;

        trees.forEach((tree) => {
            const walk = (el, ancestorMatched) => {
                const kids = kidsOf(el);

                const label = (el.dataset.label || "").toLowerCase();
                const selfHit = !kw || label.includes(kw);
                // 祖先命中 → 整枝保留（与「权限规则」列表的整枝匹配语义一致）
                const matched = ancestorMatched || selfHit;

                // 权限上限：自身是否在上级角色的规则集里
                const box = boxOf(el);
                const rid = box ? Number(box.value) : 0;
                const selfPermitted = rulePermitted(rid);

                let subHit = false;
                let subPermitted = false;
                kids.forEach((k) => {
                    const r = walk(k, matched);
                    if (r.kw) subHit = true;
                    if (r.permitted) subPermitted = true;
                });

                const isDir = kids.length > 0;
                const kwOk = isDir ? matched || subHit : matched;
                const permOk = isDir ? selfPermitted || subPermitted : selfPermitted;
                const keep = kwOk && permOk;

                if (keep && !isDir) leaves++;

                el.classList.toggle("hidden", !keep);
                // 树默认是折叠的 —— 筛选时自动展开命中的枝，否则筛了也看不见
                if (isDir && kw && keep) setExpanded(el, true);

                return { kw: kwOk, permitted: permOk };
            };

            tree.querySelectorAll(":scope > [data-hs-tree-view-item]").forEach((root) => walk(root, false));
        });

        // 筛选会改 hidden（display:none）—— 若此时有别的代码重新扫表单，display:none 里的勾选框会被 disable → 提交时丢权限。这里统一复一次状态
        syncDisabled();

        if (countEl) {
            countEl.textContent = leaves ? `${leaves} 条可见` : "";
        }
    };

    // ④ 上级角色切换 → 可选权限 = 上级拥有的权限
    const onParentChange = async () => {
        const parent_id = Number(parentSel()?.value || 0);
        const v = await fetchParentRules(parent_id);
        permittedRules = v ? (v.rules === null ? null : new Set(v.rules)) : null;

        syncDisabled();
        syncGuardBlocks();
        applyVisibility();
    };

    parentSel()?.addEventListener("change", onParentChange);
    filterEl?.addEventListener("input", applyVisibility);

    // 初值：上级角色 → 权限上限（服务端已按当前 parent_id 置灰，这里补齐 client 状态）
    onParentChange();
    applyVisibility();
};

export default {
    index() {
        const ctl = window.Admin.crudTable.api.init({
            table: "#la-table",

            // ── 树形模式 ─────────────────────────────────────────
            tree: {
                url: "/admin/role/tree",
                childColumn: "name",
                startExpanded: true,
                searchFields: ["name", "alias"],
                // 树形缩进 24px —— ⚠️ 与 admin.css 里 #la-role-table 的 --la-tree-indent 保持一致
                indent: 24,
            },

            add_url: "/admin/role/create",
            edit_url: "/admin/role/update?id={id}",
            del_url: "/admin/role/delete",
            pageSize: 100,

            columns: [
                {
                    title: "ID",
                    field: "id",
                    width: 60,
                    minWidth: 60,
                    hozAlign: "right",
                    cssClass: "text-faint",
                    operate: false,
                },

                // 名称（树形折叠控件所在列）—— ⚠️ 名称是长文本，居中很难读 → 表头 + 内容都左对齐
                {
                    title: "名称",
                    field: "name",
                    minWidth: 160,
                    widthGrow: 1,
                    search: "like",
                    cssClass: "la-col-left",
                    formatter: (cell) => {
                        const raw = cell.getValue();
                        const text = raw
                            ? `<span class="text-sm font-medium text-fg">${esc(raw)}</span>`
                            : '<span class="text-xs text-faint">未命名</span>';
                        return `<span class="inline-flex items-center gap-2">${text}</span>`;
                    },
                },

                {
                    title: "别名",
                    field: "alias",
                    width: 150,
                    minWidth: 120,
                    search: "like",
                    formatter: (cell) =>
                        `<span class="font-mono text-xs text-fg">${esc(cell.getValue())}</span>`,
                },

                // 备注：只读（改备注走编辑表单）；⚠️ 不参与关键词搜索（树形的关键词只搜 title / name）
                {
                    title: "备注",
                    field: "note",
                    minWidth: 200,
                    widthGrow: 1,
                    operate: false,
                    search: false,
                    cssClass: "la-col-left",
                    formatter: (cell) => {
                        const raw = cell.getValue();
                        return raw
                            ? `<span class="text-sm text-fg">${esc(raw)}</span>`
                            : '';
                    },
                },

                // 状态：停用后持有该角色的用户立刻失去它的权限（引擎按 status=1 过滤）；可筛选（与「权限规则」列表同款）：树节点上 status 是 bool → searchListPerRow 让 crud-table 逐行筛（自身命中或任一后代命中即保留）
                {
                    title: "状态",
                    field: "status",
                    width: 90,
                    minWidth: 80,
                    hozAlign: "center",
                    operate: false,
                    search: false,
                    allLabel: "全部",
                    searchList: [["1", "启用"], ["0", "已禁用"]],
                    searchListPerRow: true,
                    formatter: (cell) => {
                        const on = !!cell.getValue();
                        return on
                            ? '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">启用</span>'
                            : '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">已禁用</span>';
                    },
                },

                // 归属：framework = 框架内置；custom = 后台自建；其余是插件名；⚠️ 存标识、展示名称（与「权限规则」列表同一口径）+ 可筛选
                {
                    title: "归属",
                    field: "owner",
                    width: 130,
                    minWidth: 100,
                    hozAlign: "center",
                    operate: false,
                    search: false,
                    allLabel: "全部",
                    // 选项来自树形端点返回的 `owners`（系统 / 自定义 / 本地插件）
                    searchList: (ctx) => {
                        const out = {};
                        const owners = ctx?.treePayload?.owners || {};
                        for (const [k, v] of Object.entries(owners)) {
                            out[k] = v;
                        }
                        return out;
                    },
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        const owner = cell.getValue();
                        const label = row.owner_label || owner || "—";
                        const isPlugin = owner && owner !== "framework" && owner !== "custom";
                        return isPlugin
                            ? `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30">${esc(label)}</span>`
                            : `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-surface-2 text-muted border border-line">${esc(label)}</span>`;
                    },
                },

                {
                    title: "操作",
                    // 2 个 24px 图标按钮（24×2 + 4×1 间距）+ 单元格内边距 28 + 余量 → 86px
                    width: 86,
                    minWidth: 86,
                    headerSort: false,
                    hozAlign: "right",
                    frozen: true,
                    buttons: [
                        // 全权角色不可编辑 → 不给「编辑」按钮（服务端也拦得住）
                        {
                            name: "edit",
                            title: "编辑",
                            icon: "ti ti-pencil",
                            variant: "primary",
                            visible: (row) => !row.is_locked,
                        },
                        // 同理不可删
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除该角色？",
                            visible: (row) => !row.is_locked,
                        },
                    ],
                },
            ],
        });
    },

    create() {
        setupPermTree();
    },
    update() {
        setupPermTree();
    },
    destroy() {
        /* noop */
    },
};
