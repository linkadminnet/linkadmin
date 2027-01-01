/*!
 * column-picker.js — 后台列表页的「列设置」：字段勾选（显示 / 隐藏）+ 列顺序调整；⚠️ 自己实现是因为 vendored 的 tabulator-6.5.3.min.js 没编译 columnManager 模块 → Tabulator 自带的「列」下拉用不了。
 * ★ 状态存 localStorage（键 = 当前 URL）；导出自动跟随（内置 downloader 按「当前列顺序 + 当前可见列」生成清单）；⚠️ 面板挂 body（fixed）—— 工具栏在 .la-panel 里且 overflow:hidden，就地 absolute 会被裁掉（见 admin/crud/floating.js）。
 */

import { __ } from "../../shared/core/i18n.js";
import { escapeHtml } from "../../shared/core/util.js";
import { attachFloating } from "./floating.js";

const STORAGE_PREFIX = "la:columns:";
const STATE_VERSION = 1;

/* 图标：列（两栏）/ 下拉箭头 / 上移 / 下移 */
const ICON_COLUMNS =
    '<svg class="size-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4h6v16H4zM14 4h6v16h-6z" /></svg>';
const ICON_CHEVRON =
    '<svg class="size-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/></svg>';
const ICON_UP =
    '<svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18 15-6-6-6 6" /></svg>';
const ICON_DOWN =
    '<svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6" /></svg>';

const ACTIVE_CLS = "la-btn-active";

/* ─────────── 状态（localStorage · 键 = 当前 URL） ─────────── */

const stateKey = () =>
    STORAGE_PREFIX +
    (typeof window === "undefined" ? "" : window.location.pathname + window.location.search);

function readState() {
    try {
        const raw = window.localStorage.getItem(stateKey());
        if (!raw) return null;
        const s = JSON.parse(raw);
        if (!s || s.v !== STATE_VERSION || !Array.isArray(s.order)) return null;
        return { v: STATE_VERSION, order: s.order, hidden: Array.isArray(s.hidden) ? s.hidden : [] };
    } catch (e) {
        return null;
    }
}

function writeState(state) {
    try {
        window.localStorage.setItem(stateKey(), JSON.stringify(state));
    } catch (e) {
        /* localStorage 不可用（隐私模式 / 配额满）→ 只丢「记住」，不影响本次操作 */
    }
}

function clearState() {
    try {
        window.localStorage.removeItem(stateKey());
    } catch (e) {
        /* ignore */
    }
}

/* ─────────── 列的取用 ─────────── */

/** 参与「列设置」的列 —— 有真实 field、非冻结列、非合成字段（`_` 前缀）；⚠️ 冻结列不参与（多选列 / 操作列被 Tabulator 钉在两端 → 排不了序，也不给勾选）。 */
function pickable(table) {
    const cols = typeof table?.getColumns === "function" ? table.getColumns() : [];
    return cols.filter((c) => {
        const field = typeof c.getField === "function" ? c.getField() : "";
        if (!field || field.startsWith("_")) return false;
        const def = typeof c.getDefinition === "function" ? c.getDefinition() : {};
        if (def.frozen) return false;
        return true;
    });
}

/** 列标题（拿不到就用字段名）。 */
function columnTitle(col) {
    const def = typeof col.getDefinition === "function" ? col.getDefinition() : {};
    const t = def.title;
    return typeof t === "string" && t.trim() ? t : col.getField();
}

/** ⚠️ 不能只挪一列：Tabulator 的 moveColumn 是「相对某一列」定位的，单列挪动会算错插入点（挪到后面一格时落点偏一格）。 */
function applyOrder(table, target) {
    const fields = pickable(table).map((c) => c.getField());
    const want = target.filter((f) => fields.includes(f));
    /* 表里新增的列（不在存档里）按当前相对顺序补在末尾 */
    const full = want.concat(fields.filter((f) => !want.includes(f)));
    const cur = fields.slice();
    for (let i = 0; i < full.length; i++) {
        const f = full[i];
        const at = cur.indexOf(f);
        if (at < 0 || at === i) continue;
        table.moveColumn(f, cur[i]); /* 把 f 挪到 cur[i] 之前 */
        cur.splice(at, 1);
        cur.splice(i, 0, f);
    }
}

/** 抓当前状态。 */
function captureState(table) {
    const cols = pickable(table);
    return {
        v: STATE_VERSION,
        order: cols.map((c) => c.getField()),
        hidden: cols.filter((c) => !c.isVisible()).map((c) => c.getField()),
    };
}

/** 与默认状态相比有没有被改过（勾选或顺序）。 */
function isCustomized(base, cur) {
    if (!base || !cur) return false;
    if (cur.hidden.length) return true;
    const a = base.order || [];
    const b = cur.order || [];
    if (a.length !== b.length) return true;
    return a.some((f, i) => f !== b[i]);
}

/* ─────────── 面板 ─────────── */

/** 当前打开的面板（全局只允许一个）。 */
let _openPanel = null;

function closePanel() {
    if (!_openPanel) return;
    _openPanel.panel.classList.add("hidden");
    _openPanel.btn.setAttribute("aria-expanded", "false");
    _openPanel.floating?.detach?.();
    _openPanel = null;
}

/** 按钮 + 面板的骨架（面板随后会被挪到 body 下）。 */
function buildWrap() {
    const wrap = document.createElement("div");
    wrap.className = "relative";
    wrap.dataset.laColumnsWrap = "1";

    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "la-btn-default h-9 px-2 text-sm";
    btn.dataset.laColumnsTrigger = "1";
    btn.setAttribute("aria-haspopup", "true");
    btn.setAttribute("aria-expanded", "false");
    btn.innerHTML = ICON_COLUMNS + ICON_CHEVRON;
    wrap.appendChild(btn);

    const panel = document.createElement("div");
    /* ⚠️ 挂 body + fixed（见 admin/crud/floating.js）→ 不能带 absolute / right-0 / top-full */
    panel.className = "hidden fixed z-50 w-52 rounded-md border border-line bg-surface p-1 shadow-card-lg";
    panel.dataset.laColumnsPanel = "1";
    panel.innerHTML =
        `<div class="flex items-center justify-between gap-2 border-b border-line px-2 py-1.5">` +
        `<span class="text-sm font-semibold text-fg">${escapeHtml(__("admin.ui.column_settings"))}</span>` +
        `<button type="button" class="text-xs text-primary hover:underline" data-la-columns-reset>${escapeHtml(
            __("admin.addon.restore_defaults")
        )}</button>` +
        `</div>` +
        `<div class="max-h-64 overflow-y-auto p-1" data-la-columns-list></div>` +
        `<p class="border-t border-line px-2 py-1.5 text-xs text-faint">${escapeHtml(
            __("admin.ui.column_visibility_order_saved_page_only")
        )}</p>`;
    wrap.appendChild(panel);

    return wrap;
}

/* 每个 wrap 一份上下文（表实例 + 默认状态 + 元素引用）。 */
const _ctxs = new WeakMap();

/** ⚠️ 工具栏行的判据是「这一行里有 crud 动作按钮」：没有工具栏的页面（如只放了一张表）不能把按钮挂到面板体上 → 会跑到表格下面去。 */
function findToolbar(container) {
    let el = container?.previousElementSibling || null;
    /* 搜索条挂载点可能夹在工具栏与表格之间 → 跳过它继续往上找 */
    if (el?.classList?.contains("la-search-mount")) el = el.previousElementSibling;
    if (!el) return null;
    return el.querySelector?.("[data-crud-action]") ? el : null;
}

/* 导出按钮的注入也要用同一套「工具栏在哪」的判据 → 导出给 crud-table 用 */
export { findToolbar };

function ensureWrap(container) {
    const exist = document.querySelector("[data-la-columns-wrap]");
    if (exist) return exist;

    const toolbar = findToolbar(container);

    /* ① 有导出按钮 → 插在导出左边；右对齐的 margin 也从导出挪到列设置；⚠️ 只认本表工具栏里的导出按钮 —— 拿全文档的会插到别的表的工具栏上 */
    const exportWrap = toolbar?.querySelector("[data-crud-export-wrap]");
    if (exportWrap && exportWrap.parentNode) {
        const wrap = buildWrap();
        exportWrap.parentNode.insertBefore(wrap, exportWrap);
        /* ⚠️ 右对齐的 margin 要从导出按钮挪到列设置按钮上 —— 两个都留 ml-auto：第二个的 auto margin 会把两者撑开（中间出现空档）。 */
        exportWrap.classList.remove("ml-auto");
        wrap.classList.add("ml-auto");
        return wrap;
    }

    /* ② 没有导出按钮 → 挂工具栏末尾，并**右对齐**（列设置永远在工具栏右侧） */
    if (toolbar) {
        const wrap = buildWrap();
        toolbar.appendChild(wrap);
        wrap.classList.add("ml-auto");
        return wrap;
    }

    /* ③ 连工具栏都没有（页面只放了一张表）→ 现造一行，保证「所有列表都有字段选择」 */
    if (container?.parentNode) {
        const row = document.createElement("div");
        row.className = "flex flex-wrap items-center gap-2 py-2 border-b border-line";
        const wrap = buildWrap();
        wrap.classList.add("ml-auto");
        row.appendChild(wrap);
        container.parentNode.insertBefore(row, container);
        return wrap;
    }
    return null;
}

/** 造一行（勾选框 + 字段名 + 上移 / 下移）。 */
function buildRow(col, idx, total) {
    const field = col.getField();
    const title = columnTitle(col);
    const row = document.createElement("div");
    row.className = "flex items-center gap-1 rounded px-1.5 py-1 hover:bg-surface-2";
    row.dataset.laColumnsRow = "1";
    row.dataset.laColumnsField = field;
    const upCls = idx === 0 ? "pointer-events-none opacity-40" : "hover:bg-surface-2 hover:text-fg";
    const downCls = idx === total - 1 ? "pointer-events-none opacity-40" : "hover:bg-surface-2 hover:text-fg";
    row.innerHTML =
        `<label class="flex min-w-0 flex-1 cursor-pointer items-center gap-1.5">` +
        `<input type="checkbox" class="shrink-0" data-la-columns-check ${col.isVisible() ? "checked" : ""}>` +
        `<span class="truncate text-sm text-fg">${escapeHtml(title)}</span>` +
        `</label>` +
        `<span class="flex shrink-0 items-center">` +
        `<button type="button" class="rounded p-0.5 text-muted ${upCls}" data-la-columns-up title="${escapeHtml(
            __("admin.ui.move_up")
        )}" aria-label="${escapeHtml(__("admin.ui.move_up"))}">${ICON_UP}</button>` +
        `<button type="button" class="rounded p-0.5 text-muted ${downCls}" data-la-columns-down title="${escapeHtml(
            __("admin.ui.move_down")
        )}" aria-label="${escapeHtml(__("admin.ui.move_down"))}">${ICON_DOWN}</button>` +
        `</span>`;
    return row;
}

function renderPanel(ctx) {
    const list = ctx.list;
    if (!list || !ctx.table) return;
    const cols = pickable(ctx.table);
    list.innerHTML = "";
    cols.forEach((col, i) => list.appendChild(buildRow(col, i, cols.length)));
}

/** ⚠️ 不能重建 DOM：重建会把刚点的那个按钮从 DOM 里摘掉 → 点击事件的 target 变成游离节点 → document 的「点外面收起」判成「点在外面」→ 下拉被关掉。 */
function syncRows(ctx) {
    const list = ctx.list;
    if (!list || !ctx.table) return;
    const rows = new Map(
        [...list.querySelectorAll("[data-la-columns-row]")].map((r) => [r.dataset.laColumnsField, r])
    );
    const cols = pickable(ctx.table);
    cols.forEach((col, i) => {
        const row = rows.get(col.getField());
        if (!row) return;
        list.appendChild(row); /* appendChild 会移动既有节点 → 顺序自然对齐 */
        const up = row.querySelector("[data-la-columns-up]");
        const down = row.querySelector("[data-la-columns-down]");
        if (up) up.classList.toggle("pointer-events-none", i === 0);
        if (down) down.classList.toggle("pointer-events-none", i === cols.length - 1);
    });
}

/** 按钮的「自定义过」高亮。 */
function syncActive(ctx) {
    const btn = ctx.btn;
    if (!btn) return;
    const customized = isCustomized(ctx.base, captureState(ctx.table));
    if (customized) {
        btn.classList.add(ACTIVE_CLS);
        btn.setAttribute("data-la-active", "1");
        btn.setAttribute("title", __("admin.ui.column_settings_customized"));
        btn.setAttribute("aria-label", __("admin.ui.column_settings_customized"));
    } else {
        btn.classList.remove(ACTIVE_CLS);
        btn.removeAttribute("data-la-active");
        btn.setAttribute("title", __("admin.ui.column_settings"));
        btn.setAttribute("aria-label", __("admin.ui.column_settings"));
    }
}

/** 落盘（或在回到默认时把存档清掉 —— 默认就该跟页面走）。 */
function persist(ctx) {
    const st = captureState(ctx.table);
    if (isCustomized(ctx.base, st)) writeState(st);
    else clearState();
    syncActive(ctx);
}

function moveBy(ctx, field, delta) {
    const table = ctx.table;
    if (!table) return;
    const fields = pickable(table).map((c) => c.getField());
    const at = fields.indexOf(field);
    if (at < 0) return;
    const to = at + delta;
    if (to < 0 || to >= fields.length) return;
    const next = fields.slice();
    next.splice(at, 1);
    next.splice(to, 0, field);
    applyOrder(table, next);
    syncRows(ctx); /* 只挪行，不重建 */
    persist(ctx);
}

function setVisible(ctx, field, visible) {
    const col = pickable(ctx.table).find((c) => c.getField() === field);
    if (!col) return;
    if (visible) col.show();
    else col.hide();
}

function restoreDefaults(ctx) {
    const table = ctx.table;
    if (!table) return;
    for (const col of pickable(table)) {
        if (!col.isVisible()) col.show();
    }
    applyOrder(table, ctx.base?.order || []);
    clearState();
    syncActive(ctx);
}

/** 应用存档（顺序 + 隐藏）。 */
function applySaved(table) {
    const saved = readState();
    if (!saved) return;
    if (saved.order.length) applyOrder(table, saved.order);
    for (const f of saved.hidden) {
        const col = pickable(table).find((c) => c.getField() === f);
        if (col) col.hide();
    }
}

function bindPanel(ctx) {
    if (ctx.bound) return;
    ctx.bound = true;

    const { btn, panel } = ctx;

    btn.addEventListener("click", () => {
        /* ⚠️ 不能 stopPropagation —— 会挡住别的浮层（导出菜单）的「点外面收起」document 监听 → 两个浮层同时开着 */
        const willOpen = panel.classList.contains("hidden");
        closePanel();
        if (willOpen) {
            renderPanel(ctx);
            panel.classList.remove("hidden");
            btn.setAttribute("aria-expanded", "true");
            ctx.floating?.place?.();
            _openPanel = { panel, btn, wrap: ctx.wrap, floating: ctx.floating };
        }
    });

    panel.addEventListener("click", (e) => {
        if (e.target.closest("[data-la-columns-reset]")) {
            restoreDefaults(ctx);
            syncRows(ctx);
            return;
        }
        const row = e.target.closest("[data-la-columns-row]");
        if (!row) return;
        const field = row.dataset.laColumnsField;
        if (e.target.closest("[data-la-columns-up]")) {
            moveBy(ctx, field, -1);
        } else if (e.target.closest("[data-la-columns-down]")) {
            moveBy(ctx, field, 1);
        }
    });

    panel.addEventListener("change", (e) => {
        const cb = e.target.closest("[data-la-columns-check]");
        if (!cb) return;
        const row = cb.closest("[data-la-columns-row]");
        if (!row) return;
        setVisible(ctx, row.dataset.laColumnsField, cb.checked);
        persist(ctx);
    });
}

/* 点空白处 / Esc 收起（模块只求值一次 → 监听只挂一次）。
 * ⚠️ 判「点在浮层外」要用 composedPath —— 浮层挂在 body 下，contains(e.target) 在 DOM 被改过（行被挪走）后会误判 → 下拉被无辜关掉。 */
if (typeof document !== "undefined") {
    document.addEventListener("click", (e) => {
        if (!_openPanel) return;
        const path = e.composedPath ? e.composedPath() : [e.target];
        if (path.includes(_openPanel.panel) || path.includes(_openPanel.btn)) return;
        closePanel();
    });
    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape") closePanel();
    });
}

/**
 * 装配「列设置」按钮 + 面板（**插在导出按钮左边**）。
 * @param {object} table   Tabulator 实例
 * @param {Element} [container] 表格容器（没有导出按钮时用它找工具栏）
 */
export function enhanceColumnPicker(table, container) {
    if (!table) return null;

    /* ⚠️ 列是异步注册的 —— new Tabulator() 返回时 getColumns() 还是空的 → 此刻装配只会拿到一份空清单（默认顺序被当成空、存档也应用不上）→ 列还没就位时等「columnsLoaded」事件再装配一次 */
    if (!(table.getColumns?.() || []).length) {
        table.on?.("columnsLoaded", () => enhanceColumnPicker(table, container));
        return null;
    }

    const wrap = ensureWrap(container);
    if (!wrap) return null;

    let ctx = _ctxs.get(wrap);
    if (!ctx) {
        const panel = wrap.querySelector("[data-la-columns-panel]");
        ctx = {
            wrap,
            panel,
            list: panel?.querySelector("[data-la-columns-list]"),
            btn: wrap.querySelector("[data-la-columns-trigger]"),
            base: null,
        };
        /* ⚠️ 面板挪到 body 下（fixed）→ 逃开 .la-panel 的 overflow:hidden 裁切 */
        ctx.floating = attachFloating(ctx.panel, ctx.btn, { align: "right" });
        _ctxs.set(wrap, ctx);
        bindPanel(ctx);
    }

    /* ⚠️ 默认状态必须在应用存档之前抓（抓晚了就成了「用户排过的顺序」）；换了表实例也要重抓（沿用旧表的默认顺序 = 拿「上一张表的状态」当默认值） */
    if (ctx.table !== table) {
        ctx.table = table;
        ctx.base = captureState(table);
    }
    applySaved(table);
    renderPanel(ctx);
    syncActive(ctx);

    return ctx;
}

export default {
    enhanceColumnPicker,
};
