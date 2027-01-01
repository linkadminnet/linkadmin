/*!
 * mods/system/region.js — 地区模块的 admin 端 JS（列定义不再由 PHP 生成，改由本文件声明式传给 Admin.crudTable）。
 * 列字段语义（与 user.js 同构）：`search` = 关键词搜参与与否 + 类型（'like' | '=' | false）· `operate: false` = 不参与 kw 模糊搜（合成字段 / JSON 数组）· `download: false` = 导出时排除该列。
 */

// HTML 转义（formatter 内 user 数据需防 XSS 注入）
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

const LEVEL_LABEL = {
    province: "省",
    city: "市",
    district: "区/县",
    street: "街道",
};

/** 级别顺序（与 `Region::LEVELS` 一致）。 */
const LEVELS = ["province", "city", "district", "street"];

/**
 * 父级 → 它**下面**的所有等级（父级是省 → 市 / 区 / 街道）。
 * ⚠️ 不是「只有下一级」—— 父级只管上限，落在哪一级由人定（服务端 `Region::levelsBelow()` 同一口径）；没有父级 = 顶级 = **省或市**（直辖市：北京 / 重庆）。
 */
const levelsBelow = (parentLevel) => {
    if (!parentLevel) return ["province", "city"];
    const idx = LEVELS.indexOf(parentLevel);
    return idx < 0 ? [] : LEVELS.slice(idx + 1);
};

/** 级联筛选的三级（省 → 市 → 区）。 */
const CASCADE_LEVELS = ["province", "city", "district"];

/**
 * 拉级联候选项 —— `GET /admin/region/options`（框架信封：载荷在 data 里）。
 * ⚠️ 不给 `parent_id` = 取**顶级**（省 / 直辖市 —— 顶级不只有省）；给了 = 取它的直接下级。
 */
const loadCascadeOptions = async (parentId) => {
    const url = `/admin/region/options?parent_id=${encodeURIComponent(parentId || 0)}`;
    try {
        const r = await fetch(url, { headers: { Accept: "application/json" } });
        const j = await r.json();
        return Array.isArray(j?.data) ? j.data : [];
    } catch (e) {
        console.warn("[region] 级联候选项拉取失败", e);
        return [];
    }
};

/**
 * 级联筛选（省 → 市 → 区）—— **整组算一个输入**：只把最深的那个已选值发给服务端。
 * ⚠️ preline 的 HSSelect 在构造时把 option 快照进内部 → 改 option 不生效 → 只能换元素重建（`Admin.libs.select.rebuild()`）；⚠️ 换上级要**清掉下级** —— 否则下级留着上一支的 id → 筛出来的结果莫名其妙。
 */
function setupCascade() {
    const group = document.querySelector("[data-crud-cascade-group]");
    if (!group) return;
    /* ⚠️ **只绑一次** —— boot 可能跑两遍（同容器二次 init），重复监听会一次改动重载两遍列表。 */
    if (group.dataset.cascadeBound === "1") return;
    group.dataset.cascadeBound = "1";

    const sel = {};
    CASCADE_LEVELS.forEach((lv) => {
        sel[lv] = group.querySelector(`[data-crud-cascade-input="${lv}"]`);
    });
    if (!sel.province) return;

    const placeholder = window.__("admin.ui.all");

    /** 重建某一级下拉（候选 = [{value,label}]）；返回新元素（旧元素已被换掉）。 */
    const rebuild = (level, items) => {
        const el = sel[level];
        if (!el) return null;
        /* ⚠️ 筛选条里**只显示名称** —— 编号是表单里的事（父级下拉仍然带编号）。 */
        sel[level] = window.Admin.libs.select.rebuild(el, [
            { value: "", label: placeholder },
            ...items.map((o) => ({ value: String(o.id), label: o.name })),
        ]);
        return sel[level];
    };

    /** 清空某一级（只留「全部」项）。 */
    const clear = (level) => rebuild(level, []);

    /**
     * 下拉值变了 → **只重建下级候选**（联动），**不刷新列表**。
     * ⚠️ 列表刷新统一走「点搜索」—— 级联组只是一个检索条件（?region_id=），和其它下拉一样属于「填条件」；要「选完立刻刷新」就在视图上给这个组加 `data-crud-cascade-auto="1"`（框架接管），默认不设 = 点搜索才刷。
     */
    const onChange = async (level) => {
        const idx = CASCADE_LEVELS.indexOf(level);
        const nextLevel = CASCADE_LEVELS[idx + 1];

        /* ⚠️ 选到**最后一级**（区）就没有下级了 —— 这时**什么都别动**：再去重建自己 = 把刚选中的区换成它下面的街道 → 选中的值被抹掉。 */
        if (!nextLevel) {
            return;
        }

        // 换上级 → 先清掉下级（否则下级留着上一支的 id → 筛出来的结果莫名其妙）
        CASCADE_LEVELS.slice(idx + 1).forEach((lv) => clear(lv));

        const pid = sel[level]?.value || "";
        if (pid) {
            const items = await loadCascadeOptions(pid);
            rebuild(nextLevel, items);
        }
    };

    /* ⚠️ 监听挂在**组**上（冒泡）—— rebuild 会换掉下拉元素，挂在元素上的监听会丢。 */
    group.addEventListener("change", (e) => {
        const input = e.target?.closest?.("[data-crud-cascade-input]");
        if (!input) return;
        const level = input.getAttribute("data-crud-cascade-input");
        if (!CASCADE_LEVELS.includes(level)) return;
        onChange(level);
    });

    /* 首屏：把省拉下来；市 / 区先给「全部」——
     * ⚠️ **空下拉看着像坏了**（一个 option 都没有 → preline 只渲染出一个空框）。 */
    (async () => {
        clear("city");
        clear("district");
        const items = await loadCascadeOptions("province", null);
        rebuild("province", items);
    })();
}

/**
 * 新增 / 编辑表单 —— **父级决定等级的取值范围**：选了父级，等级可以取它**下面**的所有等级（父级是省 → 市 / 区 / 街道）；父级选「无」（顶级）→ 等级取「省」或「市」（直辖市）。
 * ⚠️ 父级候选项的 level 来自 `data-parent-options` 这份 JSON（服务端给的）—— 不能从 DOM 的 option 上读（option 只有值和文字）。
 */
export function setupRegionForm() {
    const form = document.querySelector("form[data-form-shell]");
    if (!form) return;

    const parentSel = form.querySelector("[data-parent-select]");
    let levelSel = form.querySelector('[name="level"]');
    if (!parentSel || !levelSel) return;

    let options = null;
    try {
        options = JSON.parse(parentSel?.dataset.parentOptions || "[]");
    } catch (e) {
        console.warn("[region] 父级候选项解析失败", e);
    }

    /* 级别的显示文案**取服务端渲染好的那一份**（`Region::levelList()`）—— ⚠️ 别用 JS 字典现翻：两套字典的口径不同（js.php 的 'Province' 是「省份」，common.php 的是「省」）→ 重建后文案会跟首屏对不上。 */
    const LEVEL_TEXT = {};
    [...(levelSel?.options || [])].forEach((o) => {
        LEVEL_TEXT[o.value] = o.textContent.trim();
    });

    /* 当前选中的等级 —— rebuild 会换元素，选项只能靠这个变量记住。 */
    let currentLevel = levelSel.value;

    /* ⚠️ 监听挂在**表单**上（change 冒泡）—— rebuild 把等级下拉整个换掉，挂在元素上的监听会跟着旧元素一起消失。 */
    form.addEventListener("change", (e) => {
        if (e.target?.name === "level") currentLevel = e.target.value;
    });

    const applyLevel = () => {
        const pid = parentSel.value;
        const opt = (options || []).find((o) => String(o.id) === String(pid));
        /* 没有父级 = 顶级 = 省或市（直辖市）；有父级 = 父级之下的所有等级。 */
        const allowed = levelsBelow(opt ? opt.level : "");
        if (!allowed.includes(currentLevel)) currentLevel = allowed[0] ?? "";
        /* ⚠️ rebuild 是「换元素」—— 返回值是**新**的 select，必须接回来，否则下一次联动拿到的还是那个已经被换掉的旧元素 → 改到脱离文档的节点上（等于没改）。 */
        const fresh = window.Admin.libs.select.rebuild(
            levelSel,
            allowed.map((lv) => ({
                value: lv,
                label: LEVEL_TEXT[lv] || lv,
                selected: lv === currentLevel,
            })),
        );
        if (fresh) levelSel = fresh;
    };

    /* ⚠️ 父级下拉不会被 rebuild 换掉（候选是服务端一次给全的）→ 监听可以挂在元素上。 */
    parentSel.addEventListener("change", applyLevel);

    applyLevel();
}

export default {
    index() {
        window.Admin.crudTable.api.init({
            table: "#la-table",
            index_url: "/admin/region?format=json",
            add_url: "/admin/region/create",
            edit_url: "/admin/region/update?id={id}",
            del_url: "/admin/region/delete",
            /* 关键词输入框的宽度 —— 要能把整条 placeholder（按 编号 / 名称 模糊搜索）显示全。 */
            search: { keywordClass: "w-48" },
            /* ★ 导出按钮：表配置驱动（视图里不再手写按钮） */
            export: { filePrefix: "regions" },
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

                {
                    title: "编号",
                    field: "code",
                    width: 110,
                    minWidth: 100,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        return v
                            ? `<span class="font-mono text-xs text-fg">${esc(v)}</span>`
                            : '';
                    },
                },

                { title: "名称", field: "name", minWidth: 140, widthGrow: 2, search: "like" },

                {
                    title: "级别",
                    field: "level",
                    width: 90,
                    minWidth: 80,
                    hozAlign: "center",
                    operate: false,
                    formatter: (cell) => {
                        const v = cell.getValue();
                        const label = LEVEL_LABEL[v] ?? v;
                        return label
                            ? `<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">${esc(label)}</span>`
                            : '';
                    },
                    // ★ 导出值：英文枚举（province）→ 中文标签（省）
                    exportValue: (row, value) => LEVEL_LABEL[value] ?? value,
                },

                // 父级名在 toArray() 里是嵌套的 parent.name（indexQuery 里 with('parent:id,name')）
                {
                    title: "父级",
                    field: "parent",
                    minWidth: 140,
                    widthGrow: 1,
                    operate: false,
                    // 顶级（没有父级）→ 留空；「顶级」两个字属于表单里的说法，列表不重复。
                    formatter: (cell) => {
                        const name = cell.getValue()?.name;
                        return name ? `<span class="text-fg">${esc(name)}</span>` : "";
                    },
                    // ★ 导出值：值是对象 → 导出**父级名**（不是 {"id":1,"name":"北京市"} 这样的 JSON 文本）
                    exportValue: "parent.name",
                },

                // 权重：排序按它倒序（大的在前）—— 手工填，不参与拖动排序。
                { title: "权重", field: "weight", width: 80, minWidth: 70, hozAlign: "right", operate: false },

                {
                    title: "启用",
                    field: "status",
                    width: 80,
                    minWidth: 70,
                    hozAlign: "center",
                    operate: false,
                    // ⚠️ 状态下拉 → ?status=1 / ?status=0（精确筛选，走列名而不是塞进关键词）
                    search: false,
                    searchListMinWidth: 80,
                    searchList: { 1: "启用", 0: "禁用" },
                    formatter: (cell) =>
                        cell.getValue()
                            ? '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">启用</span>'
                            : '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">禁用</span>',
                    // ★ 导出值：1 / 0 → 「启用 / 禁用」
                    exportValue: (row, value) => (value ? "启用" : "禁用"),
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
                        { name: "edit", title: "编辑", icon: "ti ti-pencil", variant: "primary" },
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除该地区？",
                        },
                    ],
                },
            ],
        });

        setupCascade();
    },

    create() {
        setupRegionForm();
    },
    update() {
        setupRegionForm();
    },
    destroy() {
        /* 列表的删除走 crud-table 自带流程 */
    },
};
