/*!
 * crud-table.js — linkadmin 声明式 CRUD Table facade，init 一行接管按钮 + 列 + 行为。⚠️ 提示文案走 i18n：__(英文原文) 查得到字典用字典，查不到原样返回英文原文。
 * ★ 工具栏按钮：导出按钮由表配置说了算（export: { filePrefix?, formats? }，不写就没有）；「列设置」是框架级能力，所有列表页都有。
 */
import { __ } from "../../shared/core/i18n.js";
import { config } from "../../shared/core/config.js";
import { exportTable, exportRows, enhanceExportButtons } from "./export.js";
import { enhanceColumnPicker, findToolbar } from "./column-picker.js";
import { MSG, EVT, onMessage } from "../../shared/core/protocol.js";
import { setTableContext } from "./table-context.js";
import { select } from "../../shared/widgets/select.js";
import { tabulator } from "./tabulator.js";
import { escapeHtml } from "../../shared/core/util.js";


/* ⚠️ 操作列按钮统一走 la-btn-* 颜色档位 + la-btn-sm 紧凑尺寸（24px）—— 别再手写「颜色 + 尺寸」拼装，否则各页尺寸口径不一致 */
const styleBtn = (variant) => {
    const v = ["primary", "default", "danger", "success", "info", "warn"].includes(variant) ? variant : "default";
    return `la-btn-${v} la-btn-sm`;
};

/* 操作列里「只显示图标」的内置按钮名（见 renderButton） */
const ICON_ONLY_NAMES = new Set(["edit", "del"]);

/* 模板字符串里 {key} → row[key](encodeURIComponent 防 XSS) */
const applyTemplate = (str, row) => {
    if (typeof str !== "string") return str;
    return str.replace(/\{(\w+)\}/g, (_, k) => {
        const v = row?.[k];
        return v == null ? "" : encodeURIComponent(String(v));
    });
};

/* 按钮 URL 解析(name → extend.xxx_url) —— 优先级：btn.url(function) > btn.url(模板串) > 内置 name→route */
const resolveButtonUrl = (btn, row, routes) => {
    if (typeof btn.url === "function") return btn.url(row); // function 形式(动态生成)
    if (typeof btn.url === "string") return applyTemplate(btn.url, row); // 模板字符串
    switch (btn.name) {
        case "add":
            return routes.add;
        case "edit":
            return routes.edit ? applyTemplate(routes.edit, row) : null;
        case "del":
            return routes.del;
        case "multi":
            return routes.multi;
        default:
            return null;
    }
};


/* 拖动手柄的默认图标(6 点抓手)。用内联 SVG —— 不依赖图标字体子集，字体没加载时也不会零宽高。 */
const DRAG_ICON_SVG =
    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' +
    '<circle cx="9" cy="6" r="1.4"/><circle cx="15" cy="6" r="1.4"/>' +
    '<circle cx="9" cy="12" r="1.4"/><circle cx="15" cy="12" r="1.4"/>' +
    '<circle cx="9" cy="18" r="1.4"/><circle cx="15" cy="18" r="1.4"/>' +
    "</svg>";

const renderButton = (btn, row, routes) => {
    if (typeof btn.visible === "function" && !btn.visible(row)) return "";

    /* ⚠️ 拖动手柄按钮依赖列级 rowHandle（Tabulator 6 的列级选项）—— 只有该列的单元格能发起拖动 → 点按钮不会误拖 */
    if (btn.drag === true) {
        const id = row?.id ?? "";
        const ttl = btn.title || __("admin.ui.drag_reorder");
        return `<button type="button"
            class="la-btn-drag"
            data-crud-drag-id="${escapeHtml(id)}"
            title="${escapeHtml(ttl)}"
            aria-label="${escapeHtml(ttl)}"
        >${btn.svg || DRAG_ICON_SVG}</button>`;
    }

    const url = resolveButtonUrl(btn, row, routes) || "";
    /* ⚠️ 别再加右边距 —— la-btn-sm 的 gap 已经负责图标与文字的间距，再加就是双份 */
    const icon = btn.icon ? `<i class="${escapeHtml(btn.icon)}"></i>` : "";
    const title = btn.title ?? btn.name;
    const label = escapeHtml(title);
    /* 内置的编辑 / 删除按钮默认只留图标（文案进 title / aria-label）；没配 icon 的仍显示文字，否则是空按钮；btn.iconOnly = false 可显式要回文字 */
    const iconOnly = btn.iconOnly ?? (ICON_ONLY_NAMES.has(btn.name) && !!btn.icon);
    return `<button type="button"
        class="${escapeHtml(styleBtn(btn.variant || "default"))}${iconOnly ? " la-btn-icon" : ""}"
        data-crud-action="${escapeHtml(btn.name)}"
        data-crud-id="${escapeHtml(row.id ?? "")}"
        data-crud-url="${escapeHtml(url)}"
        data-crud-title="${escapeHtml(btn.title || "")}"
        data-crud-size="${escapeHtml(btn.size || "lg")}"
        data-crud-height="${escapeHtml(btn.height || "")}"
        data-crud-confirm="${escapeHtml(btn.confirm || "")}"
        data-crud-field="${escapeHtml(btn.field || "")}"
        data-crud-payload="${escapeHtml(btn.payload ? JSON.stringify(btn.payload) : "")}"
        title="${label}"
        aria-label="${label}"
    >${icon}${iconOnly ? "" : label}</button>`;
};

/* 列级 wrapper-only 元数据(不传给 Tabulator,否则 Tabulator console.warn) */
const COL_META_KEYS = [
    "search",
    "operate",
    "placeholder",
    "searchList",
    "searchListDefault",
    "searchListSearch",
    "searchListPerRow",
    "searchListAllowAll",
    "searchListAdjacent",
    "searchListMinWidth",
    "searchRemote",
    "allLabel",
    "searchInput",
];

const sanitizeColumn = (col) => {
    const out = { ...col };
    for (const k of COL_META_KEYS) delete out[k];
    return out;
};

/* ⚠️ exportValue 不再挂到列定义上（Tabulator 会把不认识的列选项当错误打印）→ 改成按字段名收集到 exportValues（每张表一份，免得同页两张表同名字段互相串）；formatter 自带的导出值天然就在 formatter 函数上 */
const applyExportMeta = (out, col, exportValues) => {
    if (col.export === false) out.download = false;
    delete out.export;
    if (col.exportValue !== undefined && out.field && exportValues) {
        exportValues[out.field] = col.exportValue;
    }
    delete out.exportValue;
};

/* 列排序：默认「只有数字列可排序」。⚠️ `_` 是词边界 —— 否则 "format" 里的 "at" 会被误判。 */
const SORTABLE_FIELD_RE =
    /(^|_)(id|ids|count|cnt|sort|order|weight|price|amount|money|fee|total|sum|balance|point|points|score|rate|ratio|percent|level|rank|view|views|click|clicks|like|likes|comment|comments|download|downloads|star|stars|stock|inventory|quantity|qty|num|number|age|duration|second|seconds|minute|minutes|hour|hours|day|days|at|date|time)($|_)/i;

const isSortableColumn = (col) => {
    if (col.headerSort !== undefined) return !!col.headerSort;
    if (col.buttons) return false; // 操作列永远不排
    const keys = [col.field, col.title].filter(Boolean).map(String);
    return keys.some((k) => SORTABLE_FIELD_RE.test(k));
};

/* 按钮级权限：① 按钮带显式规则（btn.perm）→ 按规则判；② 否则按按钮名映射到本页动作（edit→update / del→delete / add→create …） */
const permOf = () => (typeof window !== "undefined" ? window.Admin?.perm : null);

const buttonAllowed = (btn) => {
    const perm = permOf();
    if (!perm) return true;
    if (btn.perm) return perm.can(btn.perm);
    const action = perm.actionOfButton(btn.name);
    if (!action) return true;
    return perm.canAction(action);
};

/* ⚠️ 拖动排序走本模块的 sort 规则（<模块>.sort）—— 不能按 update 判，否则「有 update 没 sort」的角色看得见手柄、拖下去吃 403；没有 sort 规则的模块 → 规则不存在 → fail-open 放行 */
const sortableAllowed = () => {
    const perm = permOf();
    if (!perm) return true;
    return perm.canAction("sort");
};

const buildColumns = (columns, routes, opts = {}) => {
    return columns.map((col) => {
        if (!col.buttons) {
            const out = sanitizeColumn(col);
            /* 显式 headerSort 优先;没写 → 按「数字列」判定 */
            out.headerSort = isSortableColumn(col);
            applyExportMeta(out, col, opts.exportValues);
            return out;
        }
        /* 先按权限过滤 —— 没权限的按钮**不渲染**（连列宽都按过滤后的算） */
        const permButtons = col.buttons.filter(buttonAllowed);
        const btnCount = permButtons.length;
        /* ★ 原生 `rowHandle`(列级选项)—— movableRows 看到它就不再给整行绑 mousedown,只有该列 cell 能发起拖动 */
        const hasDragBtn = permButtons.some((b) => b.drag === true);
        /* ★ 操作列默认宽度 = 按钮占位 + 单元格左右内边距(28) + 边框(1) + 余量(5)：全是 24px 见方的图标按钮时 = 24×n + 4×(n-1) + 34；⚠️ 旧口径偏宽 → 列里一大片空白；别卡死在「刚好装下」—— 差 1px 就会出省略号（按钮被裁） */
        const allIconOnly = permButtons.every(
            (b) => b.drag === true || (b.iconOnly ?? (ICON_ONLY_NAMES.has(b.name) && !!b.icon))
        );
        const actionWidth = col.width ?? (allIconOnly ? 28 * btnCount + 30 : Math.max(160, 60 + btnCount * 60));
        return {
            title: col.title || __("admin.ui.action"),
            field: col.field || "_actions",
            width: actionWidth,
            /* ★ minWidth 必须兜底 —— Tabulator 的 fitColumns 布局里 parseInt(e.minWidth) 拿到 undefined 就是 NaN ⇒ 整张表的列宽计算全变 NaN ⇒ 表头与数据行的列对不上；⚠️ 只有「操作列」会踩：别的列都自带 minWidth */
            minWidth: col.minWidth ?? actionWidth,
            hozAlign: col.hozAlign || "right",
            headerSort: false,
            cssClass: col.cssClass || "col-actions",
            frozen: col.frozen,
            rowHandle: (opts.handleInActions && hasDragBtn) || !!col.rowHandle,
            /* ⚠️ 操作列是纯 UI（渲染的是按钮 HTML）→ **不进导出** */
            download: false,
            formatter: (cell) => {
                const row = cell.getData();
                return `<div class="inline-flex items-center gap-1">${permButtons.map((b) => renderButton(b, row, routes)).join("")}</div>`;
            },
        };
    });
};

/* 分页/筛选文案（Tabulator 默认英文，langs 传 zh-cn）。⚠️ 做成函数而不是常量 —— __() 要在字典到位之后才查得到译文，模块顶层常量在 import 时求值 → 永远回落英文原文。 */
const zhLangs = () => ({
    "zh-cn": {
        pagination: {
            page_size: __("admin.ui.rows_per_page"),
            page_title: __("admin.ui.go_page"),
            first: __("admin.ui.home"),
            first_title: __("admin.ui.home"),
            prev: __("admin.ui.previous_page"),
            prev_title: __("admin.ui.previous_page"),
            next: __("admin.ui.next_page"),
            next_title: __("admin.ui.next_page"),
            last: __("admin.ui.last_page"),
            last_title: __("admin.ui.last_page"),
            counter: {
                showing: __("admin.ui.showing"),
                of: __("admin.ui.of"),
                rows: __("admin.ui.records"),
                pages: __("admin.ui.pages"),
            },
        },
        headerFilters: { default: __("admin.ui.filter"), columns: {} },
        /* ⚠️ 加载 / 出错文案在 data 段 —— Tabulator 6 的 loading 走 alert 模块，文案取 langs[locale].data.loading（默认英文 Loading）→ 中文站要显示「加载中」。 */
        data: { loading: __("admin.ui.loading"), error: __("admin.ui.error") },
    },
});


/* ⚠️ 导出按钮按表配置注入（纯前端行为，Tabulator 的 downloader → 不需要后端导出接口）；filePrefix 可省，时间戳总是带上（连着导两次不会互相覆盖）；视图里已手写导出按钮的页面以视图为准 → 不重复注入 */
const ICON_DOWNLOAD_SVG =
    '<svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">' +
    '<path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg>';

const injectExportButton = (cfg, container) => {
    const spec = cfg.export;
    if (!spec) return null;
    /* 视图里已经写了导出按钮 → 以视图为准 */
    if (document.querySelector('[data-crud-action="export"]')) return null;
    const toolbar = findToolbar(container);
    if (!toolbar && !container?.parentNode) {
        /* ⚠️ 别静默 —— 表配置声明了导出、页面既没有工具栏也没有容器 → 按钮无处可放 */
        console.warn("[crudTable][export] 表配置声明了 export，但页面上找不到工具栏 → 导出按钮没注入");
        return null;
    }

    const opts = spec === true ? {} : spec || {};
    const btn = document.createElement("button");
    btn.type = "button";
    btn.dataset.crudAction = "export";
    /* ⚠️ 降级用：JS 没跑起来时这个按钮仍是个「导 csv」的下载按钮 */
    btn.dataset.crudExportFormat = "csv";
    if (opts.filePrefix) btn.dataset.crudExportFilePrefix = String(opts.filePrefix);
    if (Array.isArray(opts.formats) && opts.formats.length) {
        btn.dataset.crudExportFormats = opts.formats.join(",");
    }
    /* ⚠️ 右对齐用的自动外边距要写在按钮上 —— enhanceExportButton 会把它挪到外层容器（容器才是弹性布局的 item） */
    btn.className = "la-btn-default h-9 px-2 text-sm ml-auto";
    btn.innerHTML = ICON_DOWNLOAD_SVG;
    if (toolbar) {
        toolbar.appendChild(btn);
    } else {
        /* ⚠️ 没有标准工具栏（表格直接塞在按钮行里等畸形结构）→ 按钮插在表格前面，别丢按钮（丢了用户会以为没配导出）。 */
        container.parentNode.insertBefore(btn, container);
    }
    return btn;
};

/* 行多选（批量操作的前提）—— 没有批量操作按钮时不开 selectable，否则凭空多一列复选框 */
const needRowSelect = () => {
    if (typeof document === "undefined") return false;
    return !!document.querySelector('[data-crud-action^="bulk-"], [data-crud-bulk-toggle]');
};

/* 「批量」下拉里一个菜单项都不剩（被权限摘光了）→ 整块摘掉，别留一个点了没反应的下拉。 */
const pruneEmptyBulkMenus = () => {
    document.querySelectorAll("[data-crud-bulk-menu]").forEach((menu) => {
        if (!menu.querySelector('[data-crud-action^="bulk-"]')) menu.remove();
    });
};

/* 列头「全选本页」 */
const bindSelectAll = (t, container) => {
    if (!t || !container) return;

    const headerBox = () => container.querySelector(".la-select-all");

    const onChange = (e) => {
        const cb = e.target?.closest?.(".la-select-all");
        if (!cb) return;
        e.stopPropagation();
        try {
            if (cb.checked)
                t.selectRow(); // 远程分页下 selectRow() 只选**当前页**的行
            else t.deselectRow();
        } catch (err) {
            console.error("[crudTable][select-all] failed", err);
        }
    };
    container.addEventListener("change", onChange);

    /* 选中状态回写表头勾:全选 / 半选(indeterminate) / 空 */
    const sync = () => {
        const cb = headerBox();
        if (!cb) return;
        const total = t.getRows?.()?.length || 0;
        const picked = t.getSelectedRows?.()?.length || 0;
        cb.checked = total > 0 && picked >= total;
        cb.indeterminate = picked > 0 && picked < total;
        cb.disabled = total === 0;
    };
    t.on?.("rowSelectionChanged", sync);
    t.on?.("renderComplete", sync);
    t.on?.("dataLoaded", sync);
    t.on?.("pageLoaded", sync);
    sync();
};

/* 运行时上下文（最近一次 init 的配置 / 路由 / 当前检索条件）。⚠️ 模块级（不是 init 的闭包）—— 全局事件委托只绑一次，二次 init 后旧闭包里的 table 已销毁 → 处理器必须读「最新」的那份。 */
let _latestCtx = { cfg: null, routes: null, filters: {}, total: 0 };

/** ⚠️ 精确筛选(type='=')必须按字段名发 ?status=1；塞进 q 会被后端当关键词 LIKE → 下拉能选、列表纹丝不动；模糊(like/未指定)才走 ?q=。同一参数出现多次时后写的覆盖先写的 */
const collectFilters = (params) => {
    const out = [];
    const groups = Array.isArray(params?.filter) ? params.filter : [];
    for (const group of groups) {
        const list = Array.isArray(group) ? group : [group];
        for (const f of list) {
            if (!f || f.value === undefined || f.value === null) continue;
            const kw = String(f.value).trim();
            if (!kw) continue;
            const exact = f.type === "=" || f.type === "==" || f.type === "exact";
            out.push([exact ? f.field : "q", kw]);
        }
    }
    /* 范围筛选（起 / 止）—— 视图预置的控件，值直接读 DOM。⚠️ 不走 filter 通道 → 不受 setFilter 全量覆盖影响，翻页 / 排序也一直带着。 */
    for (const r of readRangeGroups()) {
        const from = String(r.fromEl.value || "").trim();
        const to = String(r.toEl.value || "").trim();
        if (from && RANGE_DATE_RE.test(from)) out.push([r.fromParam, from]);
        if (to && RANGE_DATE_RE.test(to)) out.push([r.toParam, to]);
    }
    /* 级联筛选（整组一个参数）—— 取组里最深的已选值。 */
    for (const c of readCascadeGroups()) {
        const v = cascadeValue(c);
        if (v) out.push([c.param, v]);
    }
    return out;
};

const buildTabulatorConfig = (cfg, treeData = null, exportValues = {}) => {
    // 跨 ajaxResponse / paginationCounter 共享的 total 缓存(Tabulator 默认按 last_page × size 算,会算错)
    const totalHolder = { value: 0 };

    // 树形模式（cfg.tree）—— 树形表不能用「远程分页 + setFilter(filters, true)」：分页会切碎子树，filter 逐行判定会砍掉整枝 → 一次性拉全量 + 本地 dataTree + 客户端递归过滤
    const isTree = !!cfg.tree;

    const base = {
        ajaxURL: cfg.index_url || cfg.url,
        ajaxParams: { format: "json" },
        // 统一信封：列表载荷在 response.data 里
        ajaxResponse: (url, params, response) => {
            if (!response || typeof response !== "object") return { data: [], last_page: 1 };
            const p = response.data || {};
            if (Array.isArray(p.items) || p.items !== undefined) {
                totalHolder.value = Number(p.total) || p.items?.length || 0;
                /* ★ 总行数记到运行时上下文 —— Tabulator 6.5.3 没有 getPageInfo()，「还有别的页吗」只能靠这个（getPageMax() 是末页号，反推的总数不精确）。 */
                _latestCtx.total = totalHolder.value;
                return {
                    data: p.items,
                    last_page: p.last_page || 1,
                    per_page: p.per_page || p.items?.length || 0,
                    total: totalHolder.value,
                    current_page: p.current_page,
                };
            }
            return { data: [], last_page: 1 };
        },
        // URL 拼接用 URL 对象 — 避免 '?' vs '&' 拼接 bug;Tabulator 6.5.3 的关键词在 params.filter
        ajaxURLGenerator: (url, config, params) => {
            const u = new URL(url, window.location.origin);
            u.searchParams.set("format", "json");
            if (params?.page) u.searchParams.set("page", params.page);
            if (params?.size) u.searchParams.set("size", params.size);
            /* ⚠️ sort 参数漏传就会静默失败：点列头箭头服务端收不到 → 排序永远没反应（params.sort = [{field, dir}]，Tabulator 6 已把 column 键删掉） */
            const sort = Array.isArray(params?.sort) ? params.sort : params?.sort ? [params.sort] : [];
            sort.forEach((s, i) => {
                if (!s || !s.field) return;
                u.searchParams.set(`sort[${i}][field]`, String(s.field));
                u.searchParams.set(`sort[${i}][dir]`, s.dir === "desc" ? "desc" : "asc");
            });
            /* 筛选条件 → query（映射见 collectFilters：精确筛选按字段名、模糊走 q） */
            const filterParams = collectFilters(params);
            for (const [k, v] of filterParams) u.searchParams.set(k, v);

            /* ★ 记下「当前检索条件」（批量操作的「全部匹配行」与「导出全部」都要用它 → 与列表口径一致）；⚠️ 只留筛选参数：分页 / 排序 / format 不算条件 */
            const filters = {};
            for (const [k, v] of filterParams) filters[k] = v;
            _latestCtx.filters = filters;

            return u.pathname + u.search;
        },
        layout: cfg.layout || "fitColumns",
        pagination: true,
        /* ⚠️ Tabulator 6 的行选择开关叫 selectableRows（v5 的 selectable 已移除，写了也不生效）；保持 v6 默认的 'highlight' —— 点行不选中，只勾复选框 */
        selectable: cfg.selectable === true || (cfg.selectable !== false && needRowSelect()),
        selectableRange: false,
        // ⚠️ filter 必须独立配 'remote'(paginationMode:'remote' 不够)—— 否则 setFilter 只做客户端过滤,不重拉
        filterMode: isTree ? "local" : "remote",
        paginationMode: isTree ? "local" : "remote", // 必须显式 'remote' — default 'local' 期望 array
        /* ★ 排序也必须 'remote' —— 默认 'local' 只在当前页里排 → 分页表上点箭头只重排当前页 = 看起来「排序没生效」 */
        sortMode: isTree ? "local" : "remote",
        paginationSize: cfg.pageSize || 10,
        paginationSizeSelector: [10, 20, 50, 100],
        /* ★ 页码按钮显示几个（Tabulator 默认 5）—— 面板窄时调小，分页条才不会挤成两行。 */
        ...(cfg.paginationButtonCount ? { paginationButtonCount: cfg.paginationButtonCount } : {}),
        // 自定义 counter 用 ajaxResponse 抓的真实 total —— Tabulator 默认从 last_page × size 算(会算错)
        paginationCounter: (pageSize, currentRow, currentPage, totalRows, totalPages) => {
            const realTotal = totalHolder.value || totalRows || 0;
            /* ⚠️ Tabulator 6 的 currentRow 是当前页首行的 1-based 序号 —— 别再加 1（加了会显示成「2 - 10 共 10 条」）；pageSize 在 local 模式是本页实际行数、remote 是配置行数 → 末行 = from + size - 1；空表显示 0 - 0 */
            const from = realTotal > 0 && currentRow > 0 ? currentRow : 0;
            const to = Math.max(from, Math.min(from + pageSize - 1, realTotal));
            return __("admin.ui.showing_count_count_count_records", from, to, realTotal);
        },
        placeholder: cfg.placeholder || __("common.ui.no_data"),
        locale: cfg.locale === false ? "en" : "zh-cn", // ★ 默认中文分页;cfg.locale === false 切英文
        langs: zhLangs(),
        columns: buildColumns(cfg.columns || [], cfg._routes || {}, {
            handleInActions: cfg.sortable?.handle === "actions",
            exportValues,
        }),
        ...(cfg.extra || {}),
    };

    /* ⚠️ 拖动排序走 Tabulator 原生 movableRows（官方文档说与 dataTree 不兼容会 console.warn，实测 vendored 6.5.3 机制上可用） */
    if (cfg.sortable?.url && sortableAllowed()) {
        base.movableRows = true;
    }

    /* ★ 行多选列:selectable 只是「允许勾选」,复选框要**显式声明一列** formatter:'rowSelection' 才会渲染。 */
    if (base.selectable) {
        base.columns = [
            {
                title: "",
                formatter: "rowSelection",
                hozAlign: "center",
                headerSort: false,
                /* ★ 宽度**锁死 40px**：width / minWidth / maxWidth 三者一致 + resizable:false —— 只给 minWidth 的话用户能拖宽，变窄时又被顶回来，「宽度不固定」。 */
                width: 40,
                minWidth: 40,
                maxWidth: 40,
                resizable: false,
                frozen: true,
                cellClick: false,
                /* ★ 列头「全选本页」框 —— Tabulator 6 的列头内容走 titleFormatter（v5 叫 headerFormatter，v6 已改名）；v5 的 headerCheckbox 在 v6 已完全失效 → 自己渲染 checkbox，勾选由框架接管 */
                titleFormatter: () =>
                    `<input type="checkbox" class="la-select-all" aria-label="${__("admin.ui.select_all_page")}">`,
                download: false,
                print: false,
                cssClass: "la-col-select",
            },
            ...base.columns,
        ];
    }

    if (isTree) {
        // dataTreeFilter:false 关掉「子行独立过滤」(搜索由 bindSearch 的递归整枝匹配接管,否则整枝消失)
        base.data = treeData || [];
        base.ajaxURL = null;
        base.ajaxParams = undefined;
        base.ajaxResponse = undefined;
        base.ajaxURLGenerator = undefined;
        base.dataTree = true;
        base.dataTreeElementColumn = cfg.tree.childColumn || "title";
        base.dataTreeStartExpanded = !!cfg.tree.startExpanded;
        base.dataTreeFilter = false;
        /* 每层缩进 —— Tabulator 默认 9px 太挤，看不出层级；不传则保持默认 */
        if (cfg.tree.indent) base.dataTreeChildIndent = cfg.tree.indent;
        /* 层级写进承载列单元格的 CSS 变量 --la-tree-level —— admin.css 用它画每层祖先的竖向导引线 */
        const treeColumn = base.dataTreeElementColumn;
        base.rowFormatter = (row) => {
            const el = row.getCell?.(treeColumn)?.getElement?.();
            if (!el) return;
            let level = 0;
            for (let p = row.getTreeParent?.(); p; p = p.getTreeParent?.()) level++;
            el.style.setProperty("--la-tree-level", String(level));
        };
    }

    return base;
};

/**
 * 拉取树形数据 + 原始 payload（给动态 searchList / mod 用，如规则树的 addons: [...]）。⚠️ params = 服务端筛选条件（tree.serverFilter 模式）—— 拼进 query，服务端筛完再构树；前端不再拿全量树在浏览器里递归过滤（规则一多就卡）。
 * @param {object} [treeCfg]
 * @param {Object<string,string>} [params]
 * @returns {{items: Array, raw: any}}
 */
const loadTreePayload = async (treeCfg, params = null) => {
    const url = treeCfg?.url;
    if (!url) return { items: [], raw: null };

    let target = url;
    if (params) {
        const u = new URL(url, window.location.origin);
        for (const [k, v] of Object.entries(params)) {
            if (v === "" || v == null) continue;
            u.searchParams.set(k, String(v));
        }
        target = u.pathname + u.search;
    }

    const r = await window.Admin?.api?.get?.(target);
    if (!r || !r.ok) {
        console.error("[crudTable][tree] 拉取失败:", r?.data || r);
        return { items: [], raw: null };
    }

    const payload = r.data;
    if (Array.isArray(payload)) return { items: payload, raw: payload };
    return { items: Array.isArray(payload?.items) ? payload.items : [], raw: payload };
};

/** 两组筛选条件是否等价（**忽略键序**）—— 用于「初始数据已是当前状态 → 不必重拉」。 */
const sameFilterParams = (a, b) => {
    const ka = Object.keys(a || {}).sort();
    const kb = Object.keys(b || {}).sort();
    if (ka.length !== kb.length) return false;
    return ka.every((k, i) => k === kb[i] && String(a[k]) === String(b[k]));
};


/** 拖动手柄列的 field —— `_` 前缀 = 合成字段,不进关键词搜索。 */
const SORT_HANDLE_FIELD = "_drag";

/** ★ rowHandle: true 是 Tabulator 6 的列级选项 —— movableRows 看到它就不再给整行绑 mousedown */
const buildSortHandleColumn = (cfg) => {
    const s = cfg.sortable || {};
    const idField = s.idField || "id";

    return {
        title: s.title || "",
        field: SORT_HANDLE_FIELD,
        width: s.width || 44,
        minWidth: 36,
        hozAlign: "center",
        headerSort: false,
        resizable: false,
        rowHandle: true,
        cssClass: "col-drag-handle",
        formatter: (cell) => {
            const row = cell.getRow().getData() || {};
            const id = row[idField];
            if (id == null) return "";
            /* 图标用内联 SVG（不依赖图标字体子集）。⚠️ 不加 draggable —— 拖动由列级 rowHandle + 原生 movableRows 接管。 */
            return `<span class="la-drag-handle" data-crud-drag-id="${escapeHtml(id)}" title="${__("admin.ui.hold_drag_sort")}">${DRAG_ICON_SVG}</span>`;
        },
    };
};

/**
 * 树形数据索引 —— id → { node, parentId, siblings }。⚠️ siblings 是同一层级的数组本体（不是拷贝）—— 原地 splice 它 = 直接改了树形数据顺序。
 */
const indexTreeNodes = (nodes, idField, parentId = null, map = new Map()) => {
    for (const node of nodes || []) {
        const id = node?.[idField];
        if (id != null) {
            map.set(String(id), { node, parentId, siblings: nodes });
        }
        const kids = node?._children;
        if (Array.isArray(kids)) {
            indexTreeNodes(kids, idField, id ?? parentId, map);
        }
    }
    return map;
};

/**
 * 装配拖动排序能力。
 * @returns {{submit: Function}|null}
 */
const setupSortable = (table, cfg, ctx) => {
    const s = cfg.sortable;
    if (!s || !s.url) return null;

    const idField = s.idField || "id";
    const isTree = !!cfg.tree;

    /** 把新顺序 POST 给服务端;成功返回 true。 */
    const submit = async (ids, parentId) => {
        const base = { ids };
        if (parentId !== null && parentId !== undefined) base.parent_id = parentId;

        const payload = typeof s.payload === "function" ? s.payload(base, { ids, parentId, cfg }) : base;

        const r = await window.Admin?.api?.post?.(s.url, payload);
        if (!r || !r.ok) {
            window.Admin?.notify?.error?.(r?.data || __("admin.ui.failed_save_sort_order"));
            return false;
        }
        window.Admin?.notify?.success?.(s.successMessage || __("admin.ui.sort_order_saved"));
        return true;
    };

    /* ───────── 平铺表:Tabulator 原生 movableRows ───────── */
    if (!isTree) {
        const bindRowMoved = () => {
            const t = table.instance;
            if (!t || t.__crudSortableBound) return;
            t.__crudSortableBound = true;

            t.on("rowMoved", () => {
                /* ⚠️ 读 getRows()（内部行数组，moveRow 后已重排）而不是 getData() —— 后者要 reactiveData 才会跟着变，ajax 表上不保险。 */
                const ids = t
                    .getRows()
                    .map((r) => r.getData?.()?.[idField])
                    .filter((v) => v != null);
                if (ids.length) submit(ids, null);
            });
        };

        if (table.instance) bindRowMoved();
        else
            table
                .ready?.()
                .then(bindRowMoved)
                .catch(() => {
                    /* noop */
                });

        return { submit };
    }

    /* ⚠️ 树形表用 Tabulator 原生 movableRows（同级换位）：官方说与 dataTree 不兼容（console.warn），实测 6.5.3 可用 —— 子行在 DOM 上是兄弟节点 → 原生拖动即可同级换位 */
    const bindTreeRowMoved = () => {
        const t = table.instance;
        if (!t || t.__crudSortableBound) return;
        t.__crudSortableBound = true;

        /* 内部事件总线:table.eventBus.subscribe(事件名, 回调) */
        const bus = t.eventBus;
        if (!bus || typeof bus.subscribe !== "function") {
            console.warn("[crudTable][sortable] 拿不到 Tabulator 内部事件总线 —— 树形表拖动排序不可用");
            return;
        }

        bus.subscribe("row-moved", (fromRow, toRow, after) => {
            commitTreeMove(
                fromRow?.getData?.()?.[idField],
                toRow?.getData?.()?.[idField],
                !!after // ⚠️ 语义见下
            );
        });
    };

    /* ⚠️ `after` 的语义以代码为准（官方文档写反了）：moveRowInArray `s ? splice(n+1) : splice(n)` → after=true = 落在目标行后面（下方），after=false = 落在前面。 */
    const commitTreeMove = async (dragId, targetId, after) => {
        if (dragId == null || targetId == null) return;

        const map = indexTreeNodes(ctx.treeItems, idField);
        const src = map.get(String(dragId));
        const dst = map.get(String(targetId));
        if (!src || !dst) {
            await ctx.reloadTree?.();
            return;
        }

        /* 跨层级拖 → 不放行(后端只支持同 parent_id 下重排)→ 弹回原位 */
        if (src.parentId !== dst.parentId) {
            window.Admin?.notify?.error?.(
                __("admin.ui.items_only_sorted_same_level")
            );
            await ctx.reloadTree?.();
            return;
        }

        const siblings = src.siblings;
        const fromIdx = siblings.findIndex((n) => String(n?.[idField]) === String(dragId));
        const targetIdx = siblings.findIndex((n) => String(n?.[idField]) === String(targetId));
        if (fromIdx < 0 || targetIdx < 0) {
            await ctx.reloadTree?.();
            return;
        }

        /* 先按「原数组」算插入点,再摘掉被拖行 —— 否则往下拖会算错位置 */
        let insertIdx = after ? targetIdx + 1 : targetIdx;
        const [moved] = siblings.splice(fromIdx, 1);
        if (fromIdx < insertIdx) insertIdx -= 1;
        siblings.splice(insertIdx, 0, moved);

        const ids = siblings.map((n) => n?.[idField]).filter((v) => v != null);
        const parentId = src.parentId == null ? 0 : src.parentId;

        await submit(ids, parentId);
        /* 无论成败都重载 —— 原生拖动只改了 DOM,树的 `_children` 没变,必须从服务端重拉(失败时也是回滚) */
        await ctx.reloadTree?.();
    };

    if (table.instance) bindTreeRowMoved();
    else
        table
            .ready?.()
            .then(bindTreeRowMoved)
            .catch(() => {
                /* noop */
            });

    return { submit };
};


/* ⚠️ 「全部匹配行」是服务端算的（同一套 index 规则 + 同一个 indexQuery）→ 与列表口径一致；勾选状态分三种：一部分 / 勾满当前页（可能还有别的页）/ 没勾 */
const resolveSelectionScope = (ctl) => {
    const t = ctl?.instance;
    const selected = t?.getSelectedRows?.() || [];
    const pageRows = t?.getRows?.("active") || [];

    const pageCount = pageRows.length;
    /* ★ 总行数：服务端返回的 total（ajaxResponse 记下的）→ 退到「末页 × 每页」→ 再退到本页行数 */
    const pageMax = Number(t?.getPageMax?.() || 0);
    const pageSize = Number(t?.getPageSize?.() || 0);
    const total =
        Number(_latestCtx.total || 0) || (pageMax > 0 ? pageMax * pageSize : 0) || pageCount;

    return {
        selectedCount: selected.length,
        pageCount,
        total,
        ids: selected.map((r) => r.getData?.()?.id).filter((v) => v != null),
        /* 勾满了当前页 */
        full: selected.length > 0 && selected.length >= pageCount,
        /* 勾满当前页 **且** 还有别的页 → 两种范围真的不同（只有一个按钮就没必要问） */
        hasMore: total > pageCount,
    };
};

/**
 * 范围确认 —— 勾满当页且还有别的页时才给两个按钮。
 * ⚠️ 文案里的占位符交给 __() 按位置填（%d / %s）—— 不要自己 .replace('%d', …)：__() 取不到参数时会把占位符替换成空串 → 后面的 replace 没有可替的了（数字会消失）⇒ texts 里的每一项都是函数，由本方法把数字传进去。
 * @returns {Promise<"page"|"all"|null>} null = 用户取消
 */
const askScope = async (scope, texts) => {
    const needChoice = scope.full && scope.hasMore;

    if (!needChoice) {
        const ok = await window.Admin.confirm(texts.confirm(scope.selectedCount), {
            danger: !!texts.danger,
        });
        return ok ? "page" : null;
    }

    return await window.Admin.confirmChoice(
        texts.scopeConfirm(scope.selectedCount, scope.total),
        [
            {
                value: "page",
                text: texts.pageText(scope.selectedCount),
                variant: "default",
            },
            {
                value: "all",
                text: texts.allText(scope.total),
                variant: texts.danger ? "danger" : "primary",
            },
        ],
        { danger: !!texts.danger, title: texts.title }
    );
};

/**
 * 范围 → 请求载荷："page" → 勾选的那些行（ids）；"all" → 当前筛选条件命中的全部行（服务端算）。
 */
const scopePayload = (scope, choice) =>
    choice === "all" ? { all: true, filters: { ..._latestCtx.filters } } : { ids: scope.ids };

/**
 * 按当前筛选条件把全部匹配行拉下来（先探第 1 页拿 last_page，再分批并发）。
 * ⚠️ 走列表端点（?format=json）—— 与界面看到的口径完全一致；行数大时会有明显等待（服务端每页最多 100 行 → 一万行就是 100 次请求）→ 开始前给一条提示。
 */
const fetchAllMatchingRows = async (baseUrl, filters, size = 100) => {
    const fetchPage = async (page) => {
        const u = new URL(baseUrl, window.location.origin);
        u.searchParams.set("format", "json");
        u.searchParams.set("size", String(size));
        u.searchParams.set("page", String(page));
        for (const [k, v] of Object.entries(filters || {})) {
            if (v === undefined || v === null || v === "") continue;
            u.searchParams.set(k, String(v));
        }

        const r = await window.Admin.api.get(u.toString());
        if (!r?.ok) {
            throw new Error(r?.message || r?.data || __("admin.ui.export_failed_text", ""));
        }
        return r.data || {};
    };

    const first = await fetchPage(1);
    const rows = Array.isArray(first.items) ? [...first.items] : [];
    const total = Number(first.total || 0);

    /* 页数：服务端给 last_page；没给就按 total / size 反推（恒至少 1 页） */
    const pageCount = Math.max(1, Number(first.last_page) || Math.ceil(total / size) || 1);
    /* 兜底：最多 1000 页（10 万行）—— 再多就别导了（浏览器扛不住） */
    const truncated = pageCount > 1000;
    const lastPage = Math.min(pageCount, 1000);

    /* 第 2 页起按批并发（列表端点是幂等 GET）—— 100 次串行压成 ~20 轮；行序仍按页号 */
    const CONCURRENCY = 5;
    for (let start = 2; start <= lastPage; start += CONCURRENCY) {
        const pages = [];
        for (let p = start; p < start + CONCURRENCY && p <= lastPage; p++) pages.push(p);
        const batch = await Promise.all(pages.map(fetchPage));
        batch.forEach((data) => {
            if (Array.isArray(data.items)) rows.push(...data.items);
        });
    }

    /* ⚠️ 撞到上限 → **明说**，别让人以为导全了（静默截断 = 数据看着完整其实缺了一截） */
    if (truncated) {
        window.Admin.notify.warn(__("admin.ui.export_truncated_count_items", rows.length));
    }

    return { rows, total };
};

/**
 * 批量更新的提示 —— 实际处理了多少 / 相同跳过多少（两种形态共用）。⚠️ 服务端 message 里已经带这两个数；这里是兜底。
 */
const notifyBulkUpdated = (r, fallbackCount = 0) => {
    const affected = Number(r?.data?.affected ?? fallbackCount ?? 0);
    const skipped = Number(r?.data?.skipped ?? 0);
    window.Admin.notify.success(r?.message || __("admin.ui.bulk_updated_count_items_skipped", affected, skipped));
};

/* 批量修改（弹窗形态）：与工具栏「批量」下拉里的预设动作（如「设为启用」）是两种形态 —— 下拉形态（动作与取值写死在按钮上）、弹窗形态（先选字段再填值，字段与候选值由服务端给 window.__config.crud.bulkFields）。两者走同一个端点（bulk-update）⇒ 提示口径一致。
 */

/**
 * 批量修改弹窗的 HTML —— 字段下拉 + 每个字段一个值控件（按选中字段切换显示）。
 * ⚠️ 弹窗的 body 没有内边距（modal.js 的 data-modal-body 是裸的）→ 间距在这一层自己给。下拉不要传 la-select-inline —— 那是筛选条用的「宽度随内容」；表单里的下拉要跟 label 同宽（默认 wrapper 就是 width:100%）。
 */

/* 下拉的 HSSelect 配置 —— 与文本框同高（42px = admin .la-input 基准）。⚠️ preline 的 toggle 只有 38px（min-height 2.25rem + 上下 padding）→ 比输入框矮 4px ⇒ 这里把 toggle 拉齐到 42px。 */
const BULK_SELECT_HS = '{"wrapperClasses":"[&_.la-select-toggle]:h-[42px]"}';

const buildBulkEditHtml = (fields, count) => {
    const fieldOptions = Object.entries(fields)
        .map(([name, def]) => `<option value="${escapeHtml(name)}">${escapeHtml(def.label || name)}</option>`)
        .join("");

    const valueBoxes = Object.entries(fields)
        .map(([name, def]) => {
            if (def.type === "select") {
                const opts = Object.entries(def.options || {})
                    .map(([v, l]) => `<option value="${escapeHtml(String(v))}">${escapeHtml(String(l))}</option>`)
                    .join("");
                return `<div data-bulk-value-for="${escapeHtml(name)}" hidden>
                    <select data-bulk-value class="hidden" data-hs-select='${BULK_SELECT_HS}'>${opts}</select>
                </div>`;
            }
            /* ⚠️ 不写死 maxlength —— 字段的长度上限由模块自己的 bulkRules() 说了算（有的模块允许 512 字符，写死 255 会让用户输不进去）。 */
            return `<div data-bulk-value-for="${escapeHtml(name)}" hidden>
                <input type="text" data-bulk-value class="la-input w-full" />
            </div>`;
        })
        .join("");

    return `
    <div class="space-y-4 px-5 py-4">
        <p class="text-sm text-muted">${escapeHtml(__("admin.ui.bulk_edit_target_count", count))}</p>
        <div>
            <label class="la-label" for="la-bulk-field">${escapeHtml(__("admin.ui.bulk_edit_field"))}</label>
            <select id="la-bulk-field" data-bulk-field class="hidden" data-hs-select='${BULK_SELECT_HS}'>${fieldOptions}</select>
        </div>
        <div>
            <label class="la-label">${escapeHtml(__("admin.ui.bulk_edit_value"))}</label>
            ${valueBoxes}
        </div>
    </div>`;
};

/**
 * 打开「批量修改」弹窗 —— 选字段 → 填值 → 提交。
 */
const openBulkEditDialog = async (ctl) => {
    const crud = config.crud || {};
    const fields = crud.bulkFields || {};
    const url = crud.bulkUpdateUrl;

    if (!url || !Object.keys(fields).length) return;

    const scope = resolveSelectionScope(ctl);

    if (scope.selectedCount === 0) {
        window.Admin.notify.warn(__("admin.ui.select_items_update_first"));
        return;
    }

    /* ★ 勾满当前页 → 先定范围（只处理本页 / 全部匹配行） */
    let choice = "page";
    if (scope.full && scope.hasMore) {
        choice = await askScope(scope, {
            confirm: (n) => __("admin.ui.update_selected_count_items", n),
            scopeConfirm: (d, t) => __("admin.ui.bulk_scope_confirm_update", d, t),
            pageText: (d) => __("admin.ui.bulk_scope_page_only", d),
            allText: (t) => __("admin.ui.bulk_scope_all_matching", t),
            title: __("admin.ui.scope_select_title"),
        });
        if (!choice) return;
    }

    const count = choice === "all" ? scope.total : scope.selectedCount;
    const payload = scopePayload(scope, choice);

    window.Admin.modal.open({
        title: __("admin.ui.bulk_edit_title"),
        html: buildBulkEditHtml(fields, count),
        size: "md",
        /* 小表单弹窗 —— 放大 / 最小化按钮是噪声（与 row-actions 的确认弹窗同口径） */
        maximizable: false,
        onLoaded: (el, handle) => {
            const fieldSel = el.querySelector("[data-bulk-field]");
            const boxes = Array.from(el.querySelectorAll("[data-bulk-value-for]"));

            /* ★ 按钮挂**卡片底栏**（不是 body 里）—— 与框架其它弹窗一致（分隔线 + 右对齐） */
            const footer = document.createElement("div");
            footer.className = "flex flex-wrap justify-end gap-2 border-t border-line px-5 py-3.5";
            footer.innerHTML = `
                <button type="button" data-bulk-cancel class="la-btn-default whitespace-nowrap shrink-0">${escapeHtml(__("common.ui.cancel"))}</button>
                <button type="button" data-bulk-submit class="la-btn-primary whitespace-nowrap shrink-0">${escapeHtml(__("common.ui.confirm"))}</button>`;
            el.querySelector("[data-modal-card]")?.appendChild(footer);

            /* 字段切换 → 只显示该字段的值控件（其余隐藏 + 禁用，不参与提交） */
            const syncValue = () => {
                boxes.forEach((box) => {
                    const on = box.getAttribute("data-bulk-value-for") === fieldSel?.value;
                    box.hidden = !on;
                    const ctl = box.querySelector("[data-bulk-value]");
                    if (ctl) ctl.disabled = !on;
                });
            };
            fieldSel?.addEventListener("change", syncValue);
            syncValue();

            el.querySelector("[data-bulk-cancel]")?.addEventListener("click", () => handle.close());

            el.querySelector("[data-bulk-submit]")?.addEventListener("click", async (ev) => {
                const btn = ev.currentTarget;
                const field = fieldSel?.value || "";
                const box = boxes.find((b) => b.getAttribute("data-bulk-value-for") === field);
                const valueCtl = box?.querySelector("[data-bulk-value]");
                const value = valueCtl ? valueCtl.value : "";

                if (!field || value === "" || value === null) {
                    window.Admin.notify.warn(__("admin.ui.bulk_edit_value_required"));
                    return;
                }

                btn.disabled = true;
                const r = await window.Admin.api.post(url, { ...payload, field, value });
                btn.disabled = false;

                if (r?.ok) {
                    notifyBulkUpdated(r);
                    handle.close();
                    ctl.reload();
                } else {
                    window.Admin.notify.error(r?.message || r?.data || __("admin.ui.bulk_update_failed"));
                }
            });
        },
    });
};

/**
 * 注入「批量修改」入口 —— 有「批量」下拉就挂成下拉里的一项；没有就单独放个按钮。
 * ⚠️ 字段与端点由服务端给（window.__config.crud.bulkFields）—— 那是弹窗形态的字段（服务端只在模块声明了 $bulkEditFields 时才给）→ 没有就不注入。
 */
const injectBulkEditButton = (cfg, container) => {
    const crud = config.crud || {};
    const fields = crud.bulkFields || {};

    if (!crud.bulkUpdateUrl || !Object.keys(fields).length) return null;
    if (document.querySelector('[data-crud-action="bulk-edit"]')) return null;

    /* ⚠️ 权限与下拉里的「批量更新」同一条规则（<模块>.bulk-update）；⚠️ 全局 applyPerms() 跑在 mod 加载之前 → 框架注入的按钮它管不着 → 这里自己判 */
    const perm = window.Admin?.perm;
    if (perm && typeof perm.canAction === "function" && !perm.canAction("bulk")) return null;

    const btn = document.createElement("button");
    btn.type = "button";
    btn.dataset.crudAction = "bulk-edit";
    btn.textContent = __("admin.ui.bulk_edit");

    /* ① 有「批量」下拉 → 挂进去（一个入口，不在工具栏里再摆一个） */
    const menu = document.querySelector("[data-crud-bulk-menu] .hs-dropdown-menu");
    if (menu) {
        btn.className =
            "flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2";
        menu.appendChild(btn);
        return btn;
    }

    /* ② 没有下拉 → 工具栏里单独一个按钮 */
    const toolbar = findToolbar(container);
    if (!toolbar) return null;
    btn.className = "la-btn-default h-9 px-2 text-sm";
    toolbar.appendChild(btn);
    return btn;
};

/**
 * 导出「当前筛选条件命中的全部行」（跨页）。
 * ⚠️ 列表端点是分页的 → 先分页循环把行全拉下来，再用离屏表导出（见 export.js 的 exportRows）。
 */
const exportAllMatching = async (fmt, opts) => {
    const cfg = _latestCtx.cfg;
    const baseUrl = cfg?.index_url || cfg?.url;
    if (!baseUrl) {
        /* ⚠️ 树形表没有分页列表端点（只有 tree.url，且它回的是嵌套树不是分页信封）→ 「全部匹配行」拉不到 ⇒ 退回导出当前表里的行。别直接抛错 —— 那样树形表（权限规则 / 用户规则）的导出按钮就是死的。 */
        const ctl = opts.ctl;
        if (!ctl) {
            throw new Error(__("admin.ui.current_table_support_export"));
        }
        const filename = await exportTable(ctl, fmt, {
            prefix: opts.prefix,
            title: document.title,
            exportValues: opts.exportValues,
        });
        window.Admin.notify.success(__("admin.ui.exported_text", filename));
        return;
    }

    /* ⚠️ 全量导出会按页拉（服务端一页最多 100 行）→ 给个提示，别让人对着不动的界面干等 */
    const total = Number(_latestCtx.total || 0);
    if (total > 100) {
        window.Admin.notify.info(__("admin.ui.exporting_count_items", total));
    }

    const { rows } = await fetchAllMatchingRows(baseUrl, _latestCtx.filters);
    /* ⚠️ 列要按「表里当前的列」来（可见的 + 用户排的顺序）：用 buildColumns 出的干净列定义（剥掉框架私有键）+ 按活表的可见列排序；不能直接把 Tabulator 的 column.definition 塞进离屏表 —— 那是 Tabulator 重新生成过的，标题 / 导出值都会丢 */
    const sanitized = buildColumns(cfg.columns || [], cfg._routes || _latestCtx.routes || {}, {
        exportValues: opts.exportValues,
    });
    const live = opts.ctl?.instance?.getColumns?.() || [];
    const visibleFields = live
        /* ⚠️ **可见性问组件的 isVisible()** —— `visible` 标记在内层列对象上，组件身上没有 */
        .filter((c) => (typeof c.isVisible === "function" ? c.isVisible() : c.visible !== false))
        .map((c) => c.getField && c.getField())
        .filter(Boolean);
    const byField = new Map(sanitized.map((c) => [c.field, c]));
    const columns = visibleFields.length
        ? visibleFields.map((f) => byField.get(f)).filter(Boolean)
        : sanitized;

    const filename = await exportRows(rows, fmt, {
        columns,
        prefix: opts.prefix,
        title: document.title,
        exportValues: opts.exportValues,
    });

    window.Admin.notify.success(__("admin.ui.exported_text", filename));
};

const buildHandlers = (table, routes) => ({
    add: async ({ btn }) => {
        window.Admin.modal.open({
            url: btn.dataset.crudUrl || routes.add,
            title: btn.dataset.crudTitle || __("admin.ui.create"),
            size: btn.dataset.crudSize || "lg",
            /* ★ 弹窗高度可配（data-crud-height / 列的 buttons[].height）—— 表单只有一两个字段时，70vh 的默认高度留一屏空白。 */
            height: btn.dataset.crudHeight || undefined,
            /* ⚠️ 这里不再 onClose → reload —— 刷新统一走宿主的 pat:table-refresh 事件（见 init 里的监听）；两处都 reload 会发两次请求。 */
        });
    },
    edit: async ({ btn }) => {
        window.Admin.modal.open({
            url: btn.dataset.crudUrl,
            title: btn.dataset.crudTitle || __("admin.ui.edit"),
            size: btn.dataset.crudSize || "lg",
            height: btn.dataset.crudHeight || undefined,
        });
    },

    /* 删除 — confirm + Admin.api.post(del_url, {id}) + notify + reload（端点只有 POST） */
    del: async ({ btn }) => {
        const id = btn.dataset.crudId;
        const confirm = btn.dataset.crudConfirm;
        if (confirm && !(await window.Admin.confirm(confirm, { danger: true }))) return;
        btn.disabled = true;
        const url = btn.dataset.crudUrl || routes.del;
        const payload = { id: id ? Number(id) || id : undefined };
        const r = await window.Admin.api.post(url, payload);
        btn.disabled = false;
        if (r?.ok) {
            window.Admin.notify.success(id ? __("admin.ui.deleted_text", id) : __("admin.ui.deleted"));
            table.reload();
        } else {
            window.Admin.notify.error(r?.data || __("admin.ui.delete_failed"));
        }
    },

    refresh: async ({ btn }) => {
        const iconId = btn.dataset.crudRefreshIcon || "la-table-refresh-icon";
        const icon = document.getElementById(iconId);
        if (icon) {
            icon.style.transition = "transform .6s ease";
            icon.style.transform = "rotate(360deg)";
            setTimeout(() => {
                icon.style.transform = "";
            }, 700);
        }
        table.reload(true);
    },

    "bulk-delete": async ({ btn }) => {
        const ctl = getLatestCtl();
        const scope = resolveSelectionScope(ctl);
        if (scope.selectedCount === 0) {
            window.Admin.notify.warn(__("admin.ui.select_items_delete_first"));
            return;
        }

        /* ⚠️ 勾满当前页 → 「只删本页」/「删全部匹配行」两个按钮；只勾了一部分 → 单按钮。 */
        const choice = await askScope(scope, {
            confirm: (n) =>
                (btn.dataset.crudConfirm || __("admin.ui.delete_selected_count_items", n)).replace(
                    "%d",
                    n
                ),
            scopeConfirm: (d, t) => __("admin.ui.bulk_scope_confirm_delete", d, t),
            pageText: (d) => __("admin.ui.bulk_scope_page_only", d),
            allText: (t) => __("admin.ui.bulk_scope_all_matching", t),
            title: __("admin.ui.scope_select_title"),
            danger: true,
        });
        if (!choice) return;

        const url = btn.dataset.crudUrl || routes.multi;
        const r = await window.Admin.api.post(url, scopePayload(scope, choice));
        if (r?.ok) {
            window.Admin.notify.success(r.message || __("admin.ui.bulk_deleted_count_items", scope.selectedCount));
            ctl.reload();
        } else {
            window.Admin.notify.error(r.message || r.data || __("admin.ui.bulk_delete_failed"));
        }
    },

    /* 批量改单字段 —— POST { ids, field, value }（对应 CrudController::bulk()，端点 {module}/bulk-update）；按钮上声明 data-crud-field / data-crud-value / data-crud-confirm */
    "bulk-update": async ({ btn }) => {
        const ctl = getLatestCtl();
        const scope = resolveSelectionScope(ctl);
        if (scope.selectedCount === 0) {
            window.Admin.notify.warn(__("admin.ui.select_items_update_first"));
            return;
        }
        const field = btn.dataset.crudField;
        const value = btn.dataset.crudValue;
        if (!field) {
            window.Admin.notify.error(__("admin.ui.bulk_update_button_missing_data_crud"));
            return;
        }

        /* ⚠️ 勾满当前页 → 「只改本页」/「改全部匹配行」两个按钮；只勾了一部分 → 单按钮。 */
        const choice = await askScope(scope, {
            confirm: (n) =>
                (btn.dataset.crudConfirm || __("admin.ui.update_selected_count_items", n)).replace(
                    "%d",
                    n
                ),
            scopeConfirm: (d, t) => __("admin.ui.bulk_scope_confirm_update", d, t),
            pageText: (d) => __("admin.ui.bulk_scope_page_only", d),
            allText: (t) => __("admin.ui.bulk_scope_all_matching", t),
            title: __("admin.ui.scope_select_title"),
        });
        if (!choice) return;

        const url = btn.dataset.crudUrl || routes.multi;
        btn.disabled = true;
        const r = await window.Admin.api.post(url, { ...scopePayload(scope, choice), field, value });
        if (r?.ok) {
            /* 成功后不手动恢复按钮 —— 重载后勾选被清空，rowSelectionChanged 会把批量按钮置灰。 */
            notifyBulkUpdated(r, scope.selectedCount);
            ctl.reload();
        } else {
            btn.disabled = false;
            window.Admin.notify.error(r.message || r.data || __("admin.ui.bulk_update_failed"));
        }
    },

    /* 批量修改（弹窗形态）—— 选字段 → 填值 → 提交（与下拉形态共用 bulk-update 端点）。 */
    "bulk-edit": async () => {
        const ctl = getLatestCtl();
        await openBulkEditDialog(ctl);
    },

    /* ⚠️ 导出走 admin/crud/export.js（xlsx / xls / csv / json / html / pdf 六种格式，前端直出，不依赖后端导出接口）；文件名 = <前缀>-<时间戳>.<扩展名>，前缀可省 → 默认 export */
    export: async ({ btn }) => {
        const fmt = btn.dataset.crudExportFormat || "csv";
        const ctl = getLatestCtl();
        const scope = resolveSelectionScope(ctl);
        const prefix =
            /* 前缀：菜单项上的是已归一的前缀；降级路径（按钮没被升级）读按钮自己的属性 */
            btn.dataset.crudExportPrefix ?? btn.dataset.crudExportFilePrefix;

        try {
            if (scope.selectedCount === 0) {
                /* ★ **没勾选 → 按当前筛选条件导出全部**（不弹窗） */
                await exportAllMatching(fmt, { prefix, exportValues: ctl.exportValues, ctl });
                return;
            }

            /* 勾了当前页的全部、且还有别的页 → 让用户选范围 */
            if (scope.full && scope.hasMore) {
                const choice = await askScope(scope, {
                    confirm: (n) => __("admin.ui.export_selected_count_items", n),
                    scopeConfirm: (d, t) => __("admin.ui.export_scope_confirm", d, t),
                    pageText: (d) => __("admin.ui.export_scope_page_only", d),
                    allText: (t) => __("admin.ui.export_scope_all_matching", t),
                    title: __("admin.ui.scope_select_title"),
                });
                if (!choice) return;
                if (choice === "all") {
                    await exportAllMatching(fmt, { prefix, exportValues: ctl.exportValues, ctl });
                    return;
                }
            }

            /* 勾了一部分（或只有一页）→ 只导勾选的那些行 */
            const filename = await exportTable(ctl, fmt, {
                prefix,
                title: document.title,
                exportValues: ctl.exportValues,
                /* ⚠️ 'selected' = 只导勾选的行（默认是 'active' = 当前页） */
                rowRange: "selected",
            });
            /* PDF 也是**直接下载 .pdf 文件**（jsPDF + 内嵌中文字库），提示语与其他格式一致 */
            window.Admin.notify.success(__("admin.ui.exported_text", filename));
        } catch (err) {
            console.error("[crudTable][export]", err);
            window.Admin.notify.error(__("admin.ui.export_failed_text", err?.message || err));
        }
    },

    multi: async ({ btn }) => {
        const id = btn.dataset.crudId;
        const url = btn.dataset.crudUrl || routes.multi;
        let payload = {};
        if (btn.dataset.crudPayload) {
            try {
                payload = JSON.parse(btn.dataset.crudPayload);
            } catch (_) {
                /* ignore */
            }
        }
        if (id) payload.id = id;
        const r = await window.Admin.api.post(url, payload);
        if (r?.ok) {
            window.Admin.notify.success(r.message || __("admin.ui.operation_succeeded"));
            table.reload();
        } else {
            window.Admin.notify.error(r.message || r.data || __("common.ui.operation_failed"));
        }
    },
});

/* 默认兜底 handler — 任何未知 name 走 modal.open(GET) */
const fallbackHandler =
    (table) =>
    async ({ btn }) => {
        window.Admin.modal.open({
            url: btn.dataset.crudUrl,
            title: btn.dataset.crudTitle || btn.dataset.crudAction || __("admin.ui.action"),
            size: btn.dataset.crudSize || "lg",
            height: btn.dataset.crudHeight || undefined,
        });
    };

/* 默认搜索挂载点约定(view 写 <div class="la-search-mount">,wrapper 自动接管;cfg.search 可覆盖) */
const DEFAULT_SEARCH_MOUNT = ".la-search-mount";


/* 字段级搜索元数据 → Tabulator filter 项（优先级：columns[i].search > columns[i].operate > 默认参与）。
 * search: true|'like'|false|'='|'in'|'range'   operate: false|'LIKE %...%'|'RANGE'|'=' */
const inferSearchFields = (cfg) => {
    const explicit = cfg.search?.fields;
    if (Array.isArray(explicit) && explicit.length) {
        return explicit.map((f) => (typeof f === "string" ? { field: f, type: "like" } : f));
    }
    const out = [];
    for (const col of cfg.columns || []) {
        if (col.buttons) continue; // 操作列不算
        if (!col.field || col.field.startsWith("_")) continue;
        if (col.visible === false) continue;
        if (col.searchInput && col.search === undefined && col.operate === undefined) continue;
        const s = col.search;
        const op = col.operate;
        /* 排除规则 —— search/operate 任意一个显式 false 都排除 */
        if (s === false || op === false) continue;
        /* 提取类型 —— search 优先 */
        let type = "like";
        if (s !== undefined) {
            if (s === true || s === "like" || s === "in") {
                type = "like";
            } else if (s === "=") {
                type = "=";
            } else if (s === "range") {
                type = "range";
            }
        } else if (op !== undefined) {
            if (op === "=" || /^\s*=\s*$/.test(String(op))) {
                type = "=";
            } else if (/^LIKE\b/i.test(String(op))) {
                type = "like";
            } else if (/^RANGE\b/i.test(String(op))) {
                type = "range";
            }
        }
        out.push({ field: col.field, type });
    }
    return out;
};

/**
 * 解析列的 searchList → [[value, label], ...]
 * 3 种写法：{key:'Label'} / [['key','Label']] / (ctx)=>...|Promise<...>（动态，ctx.treePayload/treeItems/table 可用）
 */
const resolveSearchList = async (sl, ctx) => {
    let raw = sl;
    if (typeof raw === "function") {
        try {
            raw = await raw(ctx);
        } catch (err) {
            console.warn("[crud-table] searchList 解析失败:", err);
            raw = null;
        }
    }
    if (!raw) return [];
    if (Array.isArray(raw)) return raw.filter((x) => Array.isArray(x) && x.length === 2);
    if (typeof raw === "object") return Object.entries(raw);
    return [];
};

/** 一条检索下拉的**统一内部形状** —— 列上声明的 searchList 与 `cfg.filters` 共用同一套字段。 */
const buildSearchSelectMeta = (field, title, options, opt = {}) => ({
    field,
    title: title || field,
    options,
    allLabel: opt.allLabel || __("admin.ui.all"),
    default: opt.default,
    /* ★ 树形表里「逐行筛」而不是「划范围」（祖先只为保留上下文）—— 见 applyAll 的树形分支 */
    perRow: opt.perRow === true,
    /* ★ false = 不给「全部」项（必须选一个；没声明默认值就落第一项）—— 「重置」也回到这个默认值 */
    allowAll: opt.allowAll !== false,
    /* ★ 选项多的时候（插件 / 部门 / 角色…）下拉里要能打字筛 —— opt-in，否则每个筛选下拉都挂个搜索框（状态只有两项，挂了反而占地方）。 */
    search: opt.search === true,
    /* ★ 紧挨关键词输入框的「自定义检索项」（如操作日志的「关键词 + 类型」）—— 不单独成组，渲染时挂进关键词那一组。 */
    adjacent: opt.adjacent === true,
    /* ★ 下拉的最小宽（px）—— 选项短的下拉（如「性别 / 状态」）别占那么宽。 */
    minWidth: Number(opt.minWidth) > 0 ? Number(opt.minWidth) : null,
    /* ★ 按条件粒度的「选择后立即刷新」开关 —— 默认关（一律点「搜索」才刷选）；只有联动型条件才需要开（改它会连带改别的条件的候选 → 当场就该重查）。 */
    autoApply: opt.autoApply === true,
});

/* ★ cfg.filters —— 不依赖列的检索项（列表里不要这一列，只要筛选下拉）：声明在 cfg.filters 里 → 不进 Tabulator 的列定义、不进「列设置」下拉、不占列宽；筛选照样发 ?<field>=<值>。例：权限规则列表的「Guard」是独立的筛选维度，不是表里的一列。 */
const inferSearchSelects = async (cfg, ctx) => {
    const out = [];
    for (const col of cfg.columns || []) {
        if (!col.field) continue;
        /* `_` 前缀 = 合成字段(不是真实列),默认不进筛选;显式声明了 searchList → 放行 */
        if (col.field.startsWith("_") && !col.searchList) continue;
        /* 隐藏列默认不出筛选；**显式声明了 searchList** 的除外（只要筛选下拉、不要这一列） */
        if (col.visible === false && !col.searchList) continue;
        const options = await resolveSearchList(col.searchList, ctx);
        if (!options.length) continue;
        out.push(
            buildSearchSelectMeta(col.field, col.title, options, {
                allLabel: col.allLabel,
                default: col.searchListDefault,
                perRow: col.searchListPerRow === true,
                allowAll: col.searchListAllowAll !== false,
                search: col.searchListSearch === true,
                adjacent: col.searchListAdjacent === true,
                minWidth: col.searchListMinWidth,
                autoApply: col.searchListAutoApply === true,
            })
        );
    }
    /* ★ `cfg.filters` —— **不挂列**的检索项（字段名 = 发给服务端的参数名 = 行数据里的字段名）。 */
    for (const f of cfg.filters || []) {
        if (!f || !f.field) continue;
        const options = await resolveSearchList(f.options ?? f.searchList, ctx);
        if (!options.length) continue;
        out.push(buildSearchSelectMeta(f.field, f.title, options, f));
    }
    return out;
};

/* 字段级 searchInput 元数据(column.searchInput: true → 该字段单独一个 input)→ [{field, title, placeholder, type}] */
const inferSearchInputs = (cfg) => {
    const out = [];
    for (const col of cfg.columns || []) {
        if (!col.field || col.field.startsWith("_")) continue;
        if (col.visible === false) continue;
        if (!col.searchInput) continue;
        const s = col.search,
            op = col.operate;
        let type = "like";
        if (s !== undefined) {
            if (s === true || s === "like" || s === "in") type = "like";
            else if (s === "=") type = "=";
        } else if (op !== undefined) {
            if (op === "=") type = "=";
        }
        out.push({
            field: col.field,
            title: col.title || col.field,
            placeholder: col.placeholder || __("admin.ui.search_text", col.title || col.field),
            type,
        });
    }
    return out;
};

/* 搜索条下拉 —— 统一走 preline HSSelect（后台所有列表页的筛选下拉都是这里生成的）。⚠️ 故意不加隐藏类：preline 接管前原生 select 先顶上，资源加载失败时筛选控件不会整个消失。 */

/**
 * 选项文字的估算宽度（px）—— 中文 / 全角标点 / 制表符号按双倍字宽算，其余按半角。
 * ⚠️ 只是估算（不测量）：够用来定下拉面板的 min-width。
 */
const estimateTextWidth = (text) => {
    let w = 0;
    for (const ch of String(text ?? "")) {
        w += /[─-╿⺀-鿿豈-﫿＀-￯]/.test(ch) ? 14 : 7.5;
    }
    return Math.ceil(w);
};

const buildSearchSelect = (field, allLabel, options, defaultValue, searchable, allowAll = true, minWidth = 0) => {
    const sel = document.createElement("select");
    sel.dataset.searchListField = field;
    /* ⚠️ 宽度下限默认 8rem；列声明了 searchListMinWidth 就按它来（选项短的下拉别占那么宽）。 */
    const minW = Number(minWidth) > 0 ? Number(minWidth) : 128;
    sel.className = "la-input h-9 w-auto px-2 text-sm" + (minW >= 128 ? " min-w-32" : "");
    if (minW < 128) sel.style.minWidth = minW + "px";
    /* ★ 声明的宽度要落到 wrapper（preline 生成的容器）上 —— .la-select-inline 的 CSS 写死 min-width: 8rem，只改隐藏的原生 select 不起作用（触发器宽度由 wrapper 决定）→ 不声明这一条，searchListMinWidth 就是形同虚设。见 select.js 的 applyWrapperWidth()。 */
    if (Number(minWidth) > 0) sel.dataset.laSelectWrapperWidth = String(minW);
    sel.setAttribute(
        "data-hs-select",
        JSON.stringify({
            optionAllowEmptyOption: true,
            /* ★ hasSearch —— preline HSSelect 的下拉内搜索框（选项多时才能翻） */
            ...(searchable ? { hasSearch: true } : {}),
            wrapperClasses: "la-select-inline la-select-compact",
        })
    );
    if (allowAll) {
        const all = document.createElement("option");
        all.value = "";
        all.textContent = allLabel || __("admin.ui.all");
        sel.appendChild(all);
    }
    for (const [val, label] of options) {
        const opt = document.createElement("option");
        opt.value = String(val);
        opt.textContent = String(label);
        sel.appendChild(opt);
    }

    /* ⚠️ 下拉宽度自适应 —— preline 的下拉面板宽度 = 触发器宽度 → 触发器太窄，长选项被压扁；按最长选项估一个 min-width 写进 dataset.laSelectMinWidth，由 select.js 在摆下拉面板时套上（上限 24rem） */
    const longest = options.reduce((max, [, label]) => Math.max(max, estimateTextWidth(label)), 0);
    sel.dataset.laSelectMinWidth = String(Math.min(Math.max(longest + 40, minW), 384));

    /* 默认选中（column.searchListDefault）—— 下拉初始就按这个值筛（如 guard=admin）；⚠️ 默认值真正「生效」只覆盖树形表，远程表走 ajaxURLGenerator → ?q=，只认关键词 */
    if (defaultValue !== undefined && defaultValue !== null && defaultValue !== "") {
        const want = String(defaultValue);
        if (Array.from(sel.options).some((o) => o.value === want)) {
            sel.value = want;
        }
    }
    /* ⚠️ 没有「全部」项 → 必须有一个选中值：声明的默认值不在候选里就落第一项。记进 dataset，「重置」要回到它（而不是清成空）。 */
    if (!allowAll && !sel.value && options.length) {
        sel.value = String(options[0][0]);
    }
    if (!allowAll) {
        sel.dataset.searchListDefault = sel.value;
    }
    return sel;
};

/* ⚠️ 端点约定：GET {url}?q={关键词} → 框架信封 {code,message,data}，data 就是候选数组，每行 {id, name}；选中后走 Tabulator 的精确筛选（type '='）→ ajaxURLGenerator 发 ?<field>=<value>，服务端按字段名收（与 searchList 下拉同一条通道） */
const buildRemoteSearch = (spec) => {
    const field = spec.field;
    const url = String(spec.url || "");
    const minChars = Math.max(0, Number(spec.minChars ?? 1));
    const param = spec.param || "q";

    const wrap = document.createElement("div");
    wrap.className = "relative";
    wrap.dataset.crudRemoteField = field;

    const input = document.createElement("input");
    input.type = "text";
    input.className = "la-input h-9 w-56";
    input.placeholder = spec.placeholder || __("admin.ui.search");
    input.dataset.crudRemoteInput = field;
    input.setAttribute("autocomplete", "off");

    const panel = document.createElement("div");
    panel.className =
        "absolute z-50 mt-1 max-h-64 w-full overflow-y-auto rounded-md border border-line bg-surface p-1 shadow-card-lg hidden";
    panel.dataset.crudRemotePanel = field;

    wrap.appendChild(input);
    wrap.appendChild(panel);

    /* 选中的值（空 = 没选）—— 只有这个值才是「精确筛选」的条件。 */
    const state = { value: "" };

    const close = () => panel.classList.add("hidden");

    const render = (items) => {
        panel.innerHTML = "";
        if (!items.length) {
            panel.classList.add("hidden");
            return;
        }
        for (const it of items) {
            const row = document.createElement("div");
            row.className = "cursor-pointer rounded px-3 py-2 text-sm text-fg hover:bg-surface-2";
            /* ⚠️ 候选行的字段名按框架的远端候选约定取（id / name），同时兼容自定义的 value / label。 */
            row.textContent = it.label ?? it.name ?? "";
            row.dataset.crudRemoteValue = String(it.value ?? it.id ?? "");
            panel.appendChild(row);
        }
        panel.classList.remove("hidden");
    };

    let timer = null;
    let seq = 0;

    const query = async (term) => {
        const mine = ++seq;
        const sep = url.includes("?") ? "&" : "?";
        const res = await fetch(`${url}${sep}${encodeURIComponent(param)}=${encodeURIComponent(term)}`, {
            headers: { Accept: "application/json" },
        });
        if (!res.ok) return;
        const body = await res.json();
        /* ⚠️ 后到的旧请求不能覆盖新结果（打字很快时会有竞态）。 */
        if (mine !== seq) return;
        /* ⚠️ 框架信封 {code,message,data} —— 业务失败（code≠0）时 data 可能是失败数据，不能当候选渲染出来；裸数组 / 没有 code 键的旧形状照旧吃。 */
        if (body && typeof body.code === "number" && body.code !== 0) {
            close();
            return;
        }
        /* ⚠️ 框架信封 {code,message,data} —— data 就是候选数组（远端候选约定）；兼容 {data:{items:[…]}} 与裸数组两种旧形状。 */
        const items = Array.isArray(body?.data) ? body.data : (body?.data?.items ?? body?.items ?? []);
        render(Array.isArray(items) ? items : []);
    };

    input.addEventListener("input", () => {
        /* ⚠️ 手改了文本 = 之前的选中作废（文本与候选对不上）→ 清掉精确筛选条件。 */
        state.value = "";
        const term = input.value.trim();
        clearTimeout(timer);
        if (term.length < minChars) {
            close();
            return;
        }
        timer = setTimeout(() => {
            query(term).catch(() => close());
        }, 250);
    });

    panel.addEventListener("click", (e) => {
        /* ⚠️ 属性选择器要写连字符形态（dataset 名 camelCase ↔ DOM 属性 kebab-case）—— 写 [data-crudRemoteValue] 永远匹配不到 → 点候选毫无反应（静默）。 */
        const row = e.target.closest("[data-crud-remote-value]");
        if (!row) return;
        state.value = row.dataset.crudRemoteValue ?? "";
        input.value = row.textContent || "";
        close();
        input.dispatchEvent(new Event("crud:remote-picked", { bubbles: true }));
    });

    /* 点外面 → 收起候选面板（不取消已选中的值）。⚠️ 走 input 的 blur 而不是 document 的 click —— 后者每次重建搜索条都要挂一个监听器（越挂越多）。 */
    input.addEventListener("blur", () => setTimeout(close, 150));

    return {
        field,
        el: wrap,
        input,
        get value() {
            return state.value;
        },
        reset() {
            state.value = "";
            input.value = "";
            close();
        },
    };
};

/* 列级 searchRemote 元数据 → [{field, title, url, placeholder, minChars}] */
const inferRemoteSearches = (cfg) => {
    const out = [];
    for (const col of cfg.columns || []) {
        if (!col.field || !col.searchRemote) continue;
        const spec = typeof col.searchRemote === "string" ? { url: col.searchRemote } : col.searchRemote;
        if (!spec || !spec.url) continue;
        out.push({
            field: col.field,
            title: spec.title || col.title || col.field,
            url: String(spec.url),
            placeholder: spec.placeholder || __("admin.ui.search_text", col.title || col.field),
            minChars: spec.minChars ?? 1,
            param: spec.param || "q",
        });
    }
    return out;
};

/* ⚠️ 搜索条自动渲染（mount 模式）—— 每组 = label + 控件：只清掉上次生成的节点，不整体清空 mount（视图可以在 mount 里预置控件）；label 与控件必须成组（同一个 .la-search-item），散开就没法按组对齐 */
const renderSearchBar = (wrapEl, fields, selects, inputs, remotes = [], keywordClass = "w-56", placeholder = "") => {
    wrapEl.querySelectorAll("[data-crud-search-generated]").forEach((n) => n.remove());

    /* 生成节点统一打标记 → 下次渲染只删它们，视图预置的控件原样留着 */
    const gen = (tag, className, text) => {
        const el = document.createElement(tag);
        el.className = className;
        if (text !== undefined) el.textContent = text;
        el.dataset.crudSearchGenerated = "1";
        return el;
    };

    /* ★ 搜索条：整体左对齐、每组后面留间距（按钮组除外），放不下自然换行 —— 版式全在 admin.css 的 .la-search-grid */
    wrapEl.classList.add("la-search-grid");

    /* 一个组 = label + 控件 */
    const group = () => {
        const g = gen("div", "la-search-item");
        wrapEl.appendChild(g);
        return g;
    };

    for (const s of selects) {
        if (s.adjacent) continue;   // 紧挨关键词的，渲染在关键词组里
        const g = group();
        const lbl = gen("label", "text-sm text-fg select-none", __("admin.ui.text", s.title));
        const sel = buildSearchSelect(s.field, s.allLabel, s.options, s.default, s.search, s.allowAll, s.minWidth);
        sel.dataset.crudSearchGenerated = "1";
        g.appendChild(lbl);
        g.appendChild(sel);
    }

    /* 远程搜索控件（候选多到塞不进下拉时用）—— label + 输入框 + 候选面板 */
    const remoteEls = [];
    for (const r of remotes) {
        const g = group();
        const lbl = gen("label", "text-sm text-fg select-none", __("admin.ui.text", r.title));
        const ctl = buildRemoteSearch(r);
        ctl.el.dataset.crudSearchGenerated = "1";
        g.appendChild(lbl);
        g.appendChild(ctl.el);
        remoteEls.push(ctl);
    }

    const inputEls = []; // [{field, el, type}]
    for (const i of inputs) {
        const g = group();
        const lbl = gen("label", "text-sm text-fg select-none", __("admin.ui.text", i.title));
        const inp = gen("input", "la-input h-9 w-40");
        inp.placeholder = i.placeholder;
        inp.dataset.searchInputField = i.field;
        g.appendChild(lbl);
        g.appendChild(inp);
        inputEls.push({ field: i.field, el: inp, type: i.type });
    }

    const likeTitles = fields
        .filter((f) => f.type === "like")
        .map((f) => f.title)
        .filter(Boolean);
    const gKw = group();
    const label = gen("label", "text-sm text-fg select-none", __("admin.ui.keyword"));
    const inputEl = gen("input", "la-input h-9 " + keywordClass);
    /* ⚠️ placeholder 默认按「参与关键词搜索的列」拼；页给了 search.placeholder 就用页给的。 */
    inputEl.placeholder = placeholder || (likeTitles.length
        ? __("admin.ui.search_text_fuzzy", likeTitles.join(" / "))
        : __("admin.ui.enter_keyword"));
    gKw.appendChild(label);

    /* ★ 紧挨关键词的「自定义检索项」下拉 —— 挂进关键词组、排在输入框前面（组内 gap 8px）。⚠️ 它仍然是普通的 searchList 下拉：值走 ?<field>=<value>（精确筛选），重置 / 联动都照旧。 */
    for (const s of selects.filter((x) => x.adjacent)) {
        const sel = buildSearchSelect(s.field, s.allLabel, s.options, s.default, s.search, s.allowAll, s.minWidth);
        sel.dataset.crudSearchGenerated = "1";
        gKw.appendChild(sel);
    }

    gKw.appendChild(inputEl);

    /* 按钮也算一组 —— 否则它会孤零零挂在最后。⚠️ 左侧留一个 label 的宽度（CSS 里 .la-search-actions 加 padding）→ 按钮与其它组的控件同一条竖线。 */
    const gActions = group();
    gActions.classList.add("la-search-actions");
    const buttonEl = gen("button", "la-btn-primary h-9 px-4 text-sm", __("admin.ui.search"));
    buttonEl.type = "button";
    gActions.appendChild(buttonEl);
    const resetEl = gen("button", "la-btn-default h-9 px-3 text-sm", __("admin.ui.reset"));
    resetEl.type = "button";
    gActions.appendChild(resetEl);

    return { inputEl, buttonEl, resetEl, inputEls, remoteEls };
};

/* 范围筛选（起 / 止）⚠️ 值不走 Tabulator 的 filter 通道：不受 setFilter 全量覆盖影响，翻页 / 排序也一直带着。 */
const RANGE_DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

const readRangeGroups = () => {
    const out = [];
    document.querySelectorAll("[data-crud-range-group]").forEach((group) => {
        const fromEl = group.querySelector('[data-crud-range-input="from"]');
        const toEl = group.querySelector('[data-crud-range-input="to"]');
        if (!fromEl || !toEl) return;
        out.push({
            group,
            title: group.dataset.crudRangeTitle || __("admin.ui.time_range"),
            fromParam: group.dataset.crudRangeFrom || "from",
            toParam: group.dataset.crudRangeTo || "to",
            fromEl,
            toEl,
            /* 「改完立刻刷新」开关（默认关 = 点「搜索」才刷选） */
            auto: group.dataset.crudRangeAuto === "1",
        });
    });
    return out;
};

/* 级联筛选（省 → 市 → 区）⚠️ 与范围筛选同一套思路：值不走 Tabulator 的 filter 通道，直接从 DOM 读；⚠️ 整组算一个输入 —— 只把最深的那个已选值发给服务端（?<param>=<id>），不是把三级拆成三个参数 */
const readCascadeGroups = () => {
    const out = [];
    document.querySelectorAll("[data-crud-cascade-group]").forEach((group) => {
        const inputs = [...group.querySelectorAll("[data-crud-cascade-input]")];
        if (!inputs.length) return;
        out.push({
            group,
            param: group.dataset.crudCascadeParam || "cascade",
            inputs,
            /* 「改完立刻刷新」开关（默认关 = 点「搜索」才刷选） */
            auto: group.dataset.crudCascadeAuto === "1",
        });
    });
    return out;
};

/** 组里**最深**的那个已选值（空串 = 一级都没选）。 */
const cascadeValue = (group) => {
    let v = "";
    for (const el of group.inputs) {
        const val = String(el.value || "").trim();
        if (val !== "") v = val;
    }
    return v;
};

const bindSearch = async (table, cfg, ctx) => {
    if (cfg.search === false) return null; // 显式 opt-out

    const fields = inferSearchFields(cfg);
    const selects = await inferSearchSelects(cfg, ctx);

    /* 模式分叉：legacy（cfg.search.input/button/reset —— view 手写 DOM，老 mod 兼容）/ mount（框架自动渲染搜索条，见下） */
    let inputEl, buttonEl, resetEl, wrapEl;
    let inputEls = [];
    let remoteEls = [];
    const isLegacy =
        cfg.search &&
        typeof cfg.search === "object" &&
        !cfg.search.mount &&
        (cfg.search.input || cfg.search.button || cfg.search.reset);
    if (!isLegacy) {
        /* mount 模式:显式 selector > { mount: '...' } > 默认约定 .la-search-mount */
        const mountSel =
            typeof cfg.search === "string" ? cfg.search : cfg.search?.mount ? cfg.search.mount : DEFAULT_SEARCH_MOUNT;
        wrapEl = document.querySelector(mountSel);
        if (!wrapEl) {
            /* 没找到约定 div 也未显式配置 → 该表没搜索条,silent 跳过(不要 warn,业务可选) */
            return null;
        }
        const fieldsWithTitle = fields.map((f) => {
            const col = (cfg.columns || []).find((c) => c.field === f.field);
            return { ...f, title: col?.title || f.field };
        });
        const searchInputs = inferSearchInputs(cfg);
        const r = renderSearchBar(
            wrapEl,
            fieldsWithTitle,
            selects,
            searchInputs,
            inferRemoteSearches(cfg),
            cfg.search?.keywordClass || "w-56",
            cfg.search?.placeholder || ""
        );
        inputEl = r.inputEl;
        buttonEl = r.buttonEl;
        resetEl = r.resetEl;
        inputEls = r.inputEls;
        remoteEls = r.remoteEls;
    } else {
        const { input, button, reset } = cfg.search;
        inputEl = input ? document.querySelector(input) : null;
        if (!inputEl) return null;
        wrapEl = inputEl.parentElement;
        buttonEl = button ? document.querySelector(button) : null;
        resetEl = reset ? document.querySelector(reset) : null;
        if (selects.length && wrapEl) {
            for (const s of selects) {
                const sel = buildSearchSelect(s.field, s.allLabel, s.options, s.default, s.search, s.allowAll);
                wrapEl.insertBefore(sel, inputEl);
            }
        }
        /* 远程搜索（老 mod 也在 mount 之外手写 DOM → 这里照样插进去） */
        for (const r of inferRemoteSearches(cfg)) {
            const ctl = buildRemoteSearch(r);
            wrapEl?.insertBefore(ctl.el, inputEl);
            remoteEls.push(ctl);
        }
    }
    if (!inputEl) return;

    /* 登记「当前表格上下文」—— formatter.search 靠它拿搜索词（原先是三个没人写的 window 全局 → 永远读不到 → 静默失效）。 */
    setTableContext({
        multiUrl: cfg.multi_url || cfg._routes?.multi || null,
        keyword: () => inputEl.value.trim(),
    });

    /* 树形表上一次 apply 之后「逐行筛」是否生效 —— 撤销时要收回它带来的展开 */
    let perRowActive = false;

    /* 「命中行的祖先」id（每次 apply 重算）—— 逐行筛生效时要把它们展开 */
    const expandIdsForRun = new Set();

    /** 自上而下展开 `expandIdsForRun` 里的行（行级 treeExpand，每次会重排一次树）。 */
    const expandRows = (rows) => {
        for (const r of rows) {
            const kids = r.getTreeChildren?.() || [];
            if (!kids.length) continue;
            if (expandIdsForRun.has(String(r.getData?.()?.id))) r.treeExpand?.();
            expandRows(kids);
        }
    };

    /** 收回所有展开（行级 treeCollapse）。 */
    const collapseRows = (rows) => {
        for (const r of rows) {
            const kids = r.getTreeChildren?.() || [];
            if (kids.length) r.treeCollapse?.();
            collapseRows(kids);
        }
    };

    /* 当前检索条件 → query 参数（**服务端筛选**模式用）。空值不参与。 */
    const treeFilterParams = () => {
        const out = {};
        const kw = inputEl?.value.trim();
        if (kw) out.q = kw;
        for (const s of selects) {
            const sel = wrapEl?.querySelector(`select[data-search-list-field="${s.field}"]`);
            const v = sel?.value;
            if (v) out[s.field] = String(v);
        }
        return out;
    };

    /** 子树里有没有「命中行」（服务端在命中行上打了 `_match`）。 */
    const subtreeHasMatch = (node) => {
        if (node?._match) return true;
        return (node?._children || []).some(subtreeHasMatch);
    };

    /** ⚠️ 只展开「命中行所在的那条路径」—— 下拉条件常常命中一大片（全命中）→ 拿它展开会把整棵树摊开；只有关键词命中才标 _match（服务端打的） */
    const expandMatchedPaths = (nodes) => {
        expandIdsForRun.clear();
        const walk = (list) => {
            for (const n of list || []) {
                const kids = n?._children || [];
                if (!kids.length) continue;
                if (kids.some(subtreeHasMatch)) {
                    if (n.id != null) expandIdsForRun.add(String(n.id));
                    walk(kids);
                }
            }
        };
        walk(nodes || []);
        if (!expandIdsForRun.size) return;
        expandRows(table.instance?.getRows?.() || []);
    };

    /* ───────── 统一 apply:kw + 所有 selects + 单字段 input(AND 关系) ───────── */
    const applyAll = async () => {
        const t = table.instance;
        if (!t) return;
        const kw = inputEl.value.trim();

        /* 树形表：服务端筛选模式（tree.serverFilter）—— 条件拼进 query 重拉树，不在浏览器里递归过滤整棵树（规则一多就卡，且筛出来的还是前端算的）。 */
        if (cfg.tree && cfg.tree.serverFilter) {
            try {
                await ctx.reloadTree(treeFilterParams(), { expand: true });
            } catch (err) {
                console.error("[crudTable][tree] 拉取筛选结果失败", err);
            }
            return;
        }

        /* 树形表:客户端递归整枝匹配 —— 自身命中或任一后代命中即保留该枝(配合 dataTreeFilter:false)。 */
        if (cfg.tree) {
            const treeFields =
                cfg.tree.searchFields && cfg.tree.searchFields.length ? cfg.tree.searchFields : ["title", "name"];
            const lower = kw.toLowerCase();
            const hit = (node) =>
                treeFields.some((f) =>
                    String(node?.[f] ?? "")
                        .toLowerCase()
                        .includes(lower)
                );

            /* 下拉筛选 = **划定范围**(字段精确等于,AND 关系);关键词才是「整枝匹配」。 */
            const constraints = selects
                .map((s) => {
                    const sel = wrapEl?.querySelector(`select[data-search-list-field="${s.field}"]`);
                    const v = sel?.value;
                    return v ? { field: s.field, value: String(v), perRow: !!s.perRow } : null;
                })
                .filter(Boolean);

            /* 布尔列(status)在下拉里是 '1' / '0'，树节点上却是 true / false → 归一化后再比；字面量比较保留在前面 —— 传 'true' / 'false' 的老下拉不受影响。 */
            const eq = (node, c) => {
                const v = node?.[c.field];
                if (String(v ?? "") === c.value) return true;
                return typeof v === "boolean" && (v ? "1" : "0") === c.value;
            };

            /* 逐行筛选(column.searchListPerRow)：自身命中或任一后代命中 → 保留（祖先只作上下文）；⚠️ 只有它在生效时才逐层过滤子行(dataTreeFilter)—— 否则保持「整枝」语义 */
            const perRow = constraints.filter((c) => c.perRow);
            const scoping = constraints.filter((c) => !c.perRow);
            expandIdsForRun.clear();

            const matchTree = perRow.length
                ? (node) => {
                      if (!scoping.every((c) => eq(node, c))) return false;
                      const kidsKept = (node._children || []).some(matchTree);
                      if (kidsKept && node?.id != null) expandIdsForRun.add(String(node.id));
                      const selfOk = perRow.every((c) => eq(node, c)) && (!lower || hit(node));
                      return selfOk || kidsKept;
                  }
                : (node) => {
                      for (const c of scoping) {
                          if (!eq(node, c)) return false;
                      }
                      if (!lower) return true;
                      return hit(node) || (node._children || []).some(matchTree);
                  };

            /* ⚠️ dataTreeFilter 必须跟着切:false 时 Tabulator 只过滤顶层行(子行不独立过滤)→ 逐行筛根本不生效 */
            if (t.options) t.options.dataTreeFilter = perRow.length > 0;

            /* ⚠️ setFilter 必须传 **对象** `{ field: fn }`,不能传裸函数(findFilter() 只认对象的 .field/.type/.func) */
            t.setFilter(kw || constraints.length ? [{ field: matchTree }] : []);

            /* 逐行筛生效 → 展开「命中行的祖先」（Tabulator 6.5.3 没有 expandAll/collapseAll，只有行级 treeExpand/treeCollapse）；撤销 → 收回默认折叠态。 */
            const perRowNow = perRow.length > 0;
            if (perRowNow) {
                for (const root of ctx.treeItems || []) matchTree(root);   // 预跑一遍:祖先 id 先收齐,再自上而下展开
                expandRows(t.getRows?.() || []);
            } else if (perRowActive && !cfg.tree.startExpanded) {
                collapseRows(t.getRows?.() || []);
            }
            perRowActive = perRowNow;
            return;
        }

        const filters = [];
        if (kw) {
            const likeFields = fields.filter((f) => f.type === "like");
            for (const f of likeFields) filters.push({ ...f, value: kw });
        }
        for (const s of selects) {
            const sel = wrapEl?.querySelector(`select[data-search-list-field="${s.field}"]`);
            const v = sel?.value;
            if (v) filters.push({ field: s.field, type: "=", value: v });
        }
        for (const i of inputEls) {
            const v = i.el.value.trim();
            if (v) filters.push({ field: i.field, type: i.type, value: v });
        }
        /* 远程搜索选中的候选 —— 精确筛选（与 searchList 下拉同一条通道：?<field>=<value>） */
        for (const r of remoteEls) {
            if (r.value) filters.push({ field: r.field, type: "=", value: r.value });
        }
        // remote 模式下 setFilter 默认不重拉,必须传第二参数 true 强制重新 ajax
        if (!filters.length) t.clearFilter(true);
        else t.setFilter(filters, true);
    };

    /* ★ 远程搜索选中候选 → 立刻按该字段精确筛选（不用再点「搜索」） */
    for (const r of remoteEls) {
        r.input.addEventListener("crud:remote-picked", () => {
            applyAll();
        });
    }

    buttonEl?.addEventListener("click", applyAll);
    resetEl?.addEventListener("click", () => {
        inputEl.value = "";
        let mustReapply = false;
        wrapEl?.querySelectorAll("select[data-search-list-field]").forEach((s) => {
            /* ★ 走 select.setValue —— 直接写 s.value 只改真实值，preline 的 toggle 上仍显示旧值（preline 不监听原生 select 的 change）→ 用户看到「点了重置但下拉还显示着之前的筛选项」。 */
            const v = s.dataset.searchListDefault ?? "";
            if (v !== "") mustReapply = true;
            if (typeof select?.setValue) {
                select.setValue(s, v);
            } else {
                s.value = v;
            }
        });
        inputEls.forEach((i) => {
            i.el.value = "";
        });
        remoteEls.forEach((r) => r.reset());
        /* 范围筛选的起止控件也要清空 —— 否则「重置」后还带着旧的时间窗 */
        readRangeGroups().forEach((r) => {
            r.fromEl.value = "";
            r.toEl.value = "";
        });
        /* 级联筛选同理（preline 接管的 select 要走 select.setValue —— 直接写 value 不刷新 toggle 上的显示） */
        readCascadeGroups().forEach((c) => {
            c.inputs.forEach((el) => {
                if (typeof select?.setValue === "function") {
                    select.setValue(el, "");
                } else {
                    el.value = "";
                }
            });
        });
        /* ⚠️ 服务端筛选：数据在服务端 → 重置必须**重拉**（clearFilter 管不到它）。 */
        if (cfg.tree?.serverFilter) {
            applyAll();
            return;
        }
        /* ⚠️ 有「必须选一个」的下拉（无「全部」项）→ 重置后重新应用筛选，否则表里是全部、下拉却显示着默认那一项（两边对不上）。 */
        if (mustReapply) {
            applyAll();
            return;
        }
        // remote 模式需要 true 触发重拉;树形表是本地数据 —— clearFilter 即可
        if (cfg.tree) {
            const t = table.instance;
            if (t?.options) t.options.dataTreeFilter = false;
            t?.clearFilter();
            if (perRowActive && !cfg.tree.startExpanded) collapseRows(t?.getRows?.() || []);
            perRowActive = false;
        } else table.instance?.clearFilter(true);
    });

    let timer = null;
    inputEl.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
            e.preventDefault();
            applyAll();
        }
    });

    /* 单字段 input 同样绑回车(不自动搜) */
    inputEls.forEach((i) => {
        i.el.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                applyAll();
            }
        });
    });

    /* ⚠️ 树形表不再「下拉即筛选」—— 检索项一律点「搜索」（或回车）才刷选：原先给树形表单独绑了 select 的 change → applyAll（平铺表从来没有），两端行为不一致，且那个 apply 是前端递归整棵树算的（规则一多就卡） */

    /* ★ 按条件粒度的「改完立刻刷新」开关（searchListAutoApply / data-crud-cascade-auto / data-crud-range-auto）；⚠️ 默认一律关 —— 检索条件是组合的（AND），点一下就请求会打出一串「只带部分条件的中间态」请求；只有联动型条件才值得开 */
    for (const s of selects) {
        if (!s.autoApply) continue;
        const sel = wrapEl?.querySelector(`select[data-search-list-field="${s.field}"]`);
        sel?.addEventListener("change", () => {
            applyAll();
        });
    }
    for (const c of readCascadeGroups()) {
        if (!c.auto) continue;
        c.group.addEventListener("change", () => {
            applyAll();
        });
    }
    for (const r of readRangeGroups()) {
        if (!r.auto) continue;
        /* ⚠️ 日期控件可能连发两次 change（选完 + 归一化）→ 同一组值只刷一次（否则一次操作发两个请求）。 */
        let lastSig = null;
        const fire = () => {
            const sig = `${r.fromEl.value}|${r.toEl.value}`;
            if (sig === lastSig) return;
            lastSig = sig;
            applyAll();
        };
        r.fromEl.addEventListener("change", fire);
        r.toEl.addEventListener("change", fire);
    }

    return {
        apply: applyAll,
        /* 当前检索条件（服务端筛选模式：拼进 query 重拉树用） */
        params: treeFilterParams,
        /* 树形数据换完之后 —— 只展开「命中行所在的路径」，不展开整棵树。 */
        afterTreeLoad: (opts = {}) => {
            if (!opts.expand) return;
            expandMatchedPaths(ctx.treeItems || []);
        },
        /* 只清关键词,保留下拉范围(「刷新」按钮用) */
        clearKeyword: () => {
            if (inputEl) inputEl.value = "";
        },
    };
};


let _eventsBound = null;
const bindGlobalEvents = (table, routes) => {
    if (_eventsBound) return;
    _eventsBound = true;

    /* 没勾选行时点「批量」→ 拦下来，下拉不弹（捕获阶段，早于 preline 自己的监听）。 */
    document.addEventListener(
        "click",
        (e) => {
            const toggle = e.target instanceof Element ? e.target.closest("[data-crud-bulk-toggle]") : null;
            if (toggle && toggle.getAttribute("aria-disabled") === "true") {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        },
        true
    );
    const handlers = buildHandlers(table, routes);
    document.addEventListener("click", async (e) => {
        const btn = e.target.closest("[data-crud-action]");
        if (!btn) return;
        const action = btn.dataset.crudAction;
        const handler = handlers[action] || fallbackHandler(table);
        e.preventDefault();
        try {
            await handler({ btn, row: { id: btn.dataset.crudId } });
        } catch (err) {
            console.error("[crudTable]", action, err);
        }
    });
};


/** 一页只允许 init 一次 —— 二次 init 原本靠一整套防御机制兜（已删），现在直接报错。 */
let _inited = false;

const init = async (cfg) => {
    if (_inited) {
        throw new Error("[crudTable] init() already ran on this page");
    }
    _inited = true;
    if (!cfg.table)
        throw new Error(__("admin.ui.crudtable_api_init_opts_table_required"));
    if (!cfg.index_url && !cfg.url && !(cfg.tree && cfg.tree.url)) {
        throw new Error(
            __("admin.ui.crudtable_api_init_opts_index_url")
        );
    }

    // 路由表(给按钮 + 给 handler 共享)
    const routes = {
        add: cfg.add_url,
        edit: cfg.edit_url,
        del: cfg.del_url,
        multi: cfg.multi_url,
    };
    cfg._routes = routes; // 让 buildColumns 拿到

    /* 权限已经把没权限的批量菜单项摘掉了 → 先清掉空壳下拉，再决定要不要开行多选列。 */
    pruneEmptyBulkMenus();

    if (typeof window.Tabulator === "undefined" && tabulator?.ensureDeps) {
        await tabulator.ensureDeps();
    }

    const container = typeof cfg.table === "string" ? document.querySelector(cfg.table) : cfg.table;
    if (!container)
        throw new Error(
            __("admin.ui.crudtable_api_init_container_text", cfg.table)
        );

    // 树形表:先拉全量(嵌套 _children),再建 Tabulator;保留**原始 payload**(端点可额外返回 items 之外的东西)
    const treePayload = cfg.tree ? await loadTreePayload(cfg.tree) : { items: [], raw: null };
    const treeData = cfg.tree ? treePayload.items : null;
    /* 树形表标记 —— admin.css 的树样式（导引线 / 折叠控件）挂在这个 class 上，不依赖各页容器 id（角色页就是通用的 #la-table） */
    if (cfg.tree) container.classList.add("la-tree-table");

    /* 拖动排序手柄位置：'column'（默认）= 最前面插一列独立手柄；'actions' = 手柄在操作列里（按钮带 drag:true）；⚠️ Tabulator 6 的 rowHandle 是列级选项 —— 列上标了它，只有该列的单元格能发起拖动 */
    let handleInActions = !!(cfg.sortable?.url && cfg.sortable?.handle === "actions");
    /* 没有 update 权限 → **不插拖动手柄列**（整列都别出现）。 */
    if (cfg.sortable?.url && !handleInActions && sortableAllowed()) {
        cfg = { ...cfg, columns: [buildSortHandleColumn(cfg), ...(cfg.columns || [])] };
    }

    /* ★ 该表收集到的**导出值**（字段名 → 导出值）—— 每张表一份，导出时随表传进去 */
    const exportValues = {};
    const tableConfig = buildTabulatorConfig(cfg, treeData, exportValues);

    /* ★ 运行时上下文（模块级）—— 事件委托只绑一次，处理器要读「最新」的这一份 */
    _latestCtx = { cfg, routes: cfg._routes || {}, filters: {}, total: 0 };

    let controller;
    if (tabulator?.createTabulator) {
        controller = tabulator.createTabulator(container, tableConfig);
    } else {
        const tab = new window.Tabulator(container, tableConfig);
        controller = { instance: tab, ready: () => Promise.resolve(tab), destroy: () => tab.destroy() };
    }

    /* 搜索条 API(bindSearch 返回)—— reload 时用来重放过滤条件 */
    let searchApi = null;
    let sortableApi = null;

    /* 运行时上下文 —— 传给 searchList 解析函数 / 排序实现 */
    const ctx = {
        container,
        treePayload: treePayload.raw,
        treeItems: treePayload.items || [],
        table: null,
        reloadTree: async (params = null, opts = {}) => {
            if (!cfg.tree) return;
            /* ⚠️ 服务端筛选：参数缺省时用「当前检索条件」—— 拖动排序后要重拉树，不能把用户正在看的筛选条件丢掉（丢掉 = 整棵树回来了）。 */
            const eff = params ?? (cfg.tree.serverFilter ? searchApi?.params?.() : null);
            const next = await loadTreePayload(cfg.tree, eff);
            ctx.treePayload = next.raw;
            ctx.treeItems = next.items;
            controller.instance?.setData(next.items);
            /* ⚠️ 服务端筛选：数据已经是筛过的 → 不能在这里再 apply（apply 会再触发一次拉取 → 死循环）。改走 afterTreeLoad —— 只展开「命中行所在的路径」。 */
            if (cfg.tree.serverFilter) {
                searchApi?.afterTreeLoad?.(opts);
                return;
            }
            /* setData 之后 Tabulator 会重放已有 filter;这里再显式 apply 一次,保证排序保存后「当前筛选条件」没被冲掉 */
            searchApi?.apply?.();
        },
    };

    const publicCtl = {
        ready: () => controller.ready(),
        /* 该表收集到的导出值（字段名 → 导出值）—— 导出处理器传给 export.js */
        exportValues,
        get instance() {
            return controller.instance;
        },
        reload: async (clearFilter = false) => {
            const t = controller.instance;
            if (!t) return;

            if (cfg.tree) {
                try {
                    /* ⚠️ 服务端筛选：带着当前条件重拉（**别先拉全量再筛** —— 白白多传一份全量树）。 */
                    if (cfg.tree.serverFilter) {
                        if (clearFilter) {
                            /* 「刷新」= 清关键词,但**保留下拉范围**(如 guard=admin) */
                            searchApi?.clearKeyword?.();
                            t.clearFilter();
                        }
                        await ctx.reloadTree(searchApi?.params?.());
                        return;
                    }
                    await ctx.reloadTree();
                    if (clearFilter) {
                        /* 「刷新」= 清关键词,但**保留下拉范围**(如 guard=admin)—— 否则整表跳回全部 guard */
                        searchApi?.clearKeyword?.();
                        t.clearFilter();
                    }
                    searchApi?.apply?.();
                } catch (err) {
                    console.error("[crudTable][tree] reload failed", err);
                }
                return;
            }

            try {
                if (clearFilter) t.clearFilter(true);
            } catch (_) {
                /* noop */
            }
            try {
                t.setData();
            } catch (_) {
                /* noop */
            }
        },
        destroy: () => {
            try {
                sortableApi?.destroy?.();
            } catch (_) {
                /* noop */
            }
            controller.destroy();
        },
        getSelected: () => {
            const t = controller.instance;
            if (!t || typeof t.getSelectedRows !== "function") return [];
            return t.getSelectedRows().map((r) => r.getData());
        },
        getData: () => {
            const t = controller.instance;
            if (!t || typeof t.getData !== "function") return [];
            return typeof t.getData === "string" ? t.getData("active") : t.getData();
        },
    };
    ctx.table = publicCtl;

    // ⚠️ **先挂 _latestCtl 再绑全局委托** —— handler 一律读 getLatestCtl()，绑完到 init 结束之间还有 await（bindSearch），这段时间点按钮不能拿到 null。
    _latestCtl = publicCtl; // 暴露给 reloadLatest / getCtl

    // 全局事件委托(只挂一次,但用最新的 table + routes)
    bindGlobalEvents(publicCtl, routes);

    /* ⚠️ 导出按钮升级成「格式下拉」要扫整个 document（导出按钮在工具栏里，不在表格容器内）→ 先注入再升级 */
    injectExportButton(cfg, container);
    enhanceExportButtons(document);

    /* 「批量修改」入口（弹窗形态）—— 字段与端点由服务端给；没有可批量改的字段就不注入。 */
    injectBulkEditButton(cfg, container);

    /* 「列设置」按钮（字段勾选 + 列顺序）—— 插在导出按钮左边；⚠️ 必须等 Tabulator 实例建好（要拿列清单）→ 挂在 controller.ready() 上 */
    Promise.resolve(controller.ready?.())
        .then((t) => {
            enhanceColumnPicker(t, container);
        })
        .catch((err) => console.error("[crudTable][columns] init failed", err));

    /* ★ 宿主广播的「表格刷新」→ 重拉当前表（一页只 init 一次 → 监听也只挂一次）。 */
    {
        const reloadOnRefresh = () => getLatestCtl()?.reload();
        // ① 宿主在本页直接派发的 DOM 事件（弹窗开在本页时）
        document.addEventListener(EVT.TABLE_REFRESH, reloadOnRefresh);
        // ② 宿主是**外层壳**时，后台壳（admin/shell/tabs.js）用 postMessage 转播给本页
        if (typeof window !== "undefined") {
            onMessage((type) => {
                if (type === MSG.TABLE_REFRESH) reloadOnRefresh();
            });
        }
    }

    // ⚠️ async —— searchList 可以是「运行时才知道选项」的动态函数
    searchApi = await bindSearch(publicCtl, cfg, ctx);

    sortableApi = setupSortable(publicCtl, cfg, ctx);

    if (needRowSelect()) {
        const syncBulkUi = (n) => {
            /* 菜单项用真 disabled；「批量」下拉的触发器只能用 aria-disabled（preline 初始化时跳过 disabled 的触发器）。 */
            document.querySelectorAll('[data-crud-action^="bulk-"]').forEach((b) => {
                b.disabled = n === 0;
            });
            document.querySelectorAll("[data-crud-bulk-toggle]").forEach((b) => {
                b.setAttribute("aria-disabled", n === 0 ? "true" : "false");
            });
            document.querySelectorAll('[id$="-bulk-count"], [data-crud-bulk-count]').forEach((el) => {
                el.textContent = n > 0 ? ` (${n})` : "";
            });
        };
        Promise.resolve(controller.ready?.())
            .then((t) => {
                const onSel = (_data, rows) => syncBulkUi(rows?.length || 0);
                t?.on?.("rowSelectionChanged", onSel);
                syncBulkUi(0);
            })
            .catch((err) => console.error("[crudTable][bulk] selection bind failed", err));
    }

    /* 列头「全选本页」框 —— 只要表里有行多选列就接管(有没有批量按钮都该能全选) */
    {
        Promise.resolve(controller.ready?.())
            .then((t) => bindSelectAll(t, container))
            .catch((err) => console.error("[crudTable][select-all] bind failed", err));
    }

    /* ⚠️ 树形表初始应用过滤必须等 Tabulator 实例建好（createTabulator 是异步的，此刻 table.instance 还是 null）→ 让下拉的默认值（如 searchListDefault:'admin'）开页就生效 */
    if (cfg.tree) {
        try {
            await controller.ready?.();
        } catch (err) {
            console.error("[crudTable][tree] ready failed", err);
        }
        try {
            const applied = treePayload?.raw?.params;
            const alreadyApplied = cfg.tree.serverFilter && sameFilterParams(applied, searchApi?.params?.());
            if (!alreadyApplied) {
                searchApi?.apply?.();
            }
        } catch (err) {
            console.error("[crudTable][tree] initial filter failed", err);
        }
    }

    return publicCtl;
};

/* 全局最新一次 init 的 publicCtl（给 row-actions / 其他 lib reload 用）—— 避免从 window.Tabulator.findTable 拿到被 destroy 过的旧 instance；每次 init() 自动覆盖。 */
let _latestCtl = null;
const reloadLatest = (clearFilter = false) => {
    if (_latestCtl) _latestCtl.reload(clearFilter);
};
const getLatestCtl = () => _latestCtl;

export const CrudTable = {
    api: {
        init,
        reload: reloadLatest, // 公开 reload —— row-actions / 跨 mod 刷新用
        getCtl: getLatestCtl, // 拿最新 publicCtl(instance / getSelected 等 API)
    },
};
export default CrudTable;
