/*!
 * shared/widgets/region.js —— 地区选择（省 / 市 / 区 / 街道 四级）。⚠️ 数据源 = 服务端 sys_region 表（AJAX 懒加载：点哪一级拉哪一级），前端不再打包静态省市区数据；端点（admin / web 各一条，同一份数据）：?parent_id=<id> 取直接子级，?code / ?id 取到该节点的整条链；地址由服务端按端注入 window.__config.region.url（也可由元素 data-source 覆盖）。
 * ⚠️ 值的口径由 data-value-type 决定：name = 显示文本 · code = 行政区划 code · id = 行 id；code / id 模式下原值放隐藏域（name 归它），可见输入框只显示文本。用法：<input class="la-input" data-toggle="region" name="row[city]" type="text">
 */
import { escapeHtml } from "../core/util.js";
import { __ } from "../core/i18n.js";
import { config } from "../core/config.js";

/** 四级 —— 顺序即树深度。 */
const LEVELS = ["province", "city", "district", "street"];

/** 子级缓存 —— key = `${url}|p:${parentId}`。 */
const childCache = new Map();

/** 整条链缓存 —— key = `${url}|v:${valueType}:${value}`。 */
const chainCache = new Map();

let panel = null;

/** 打开令牌 —— 异步拉数据期间用户可能又点了别的 → 令牌过期就丢弃这次结果。 */
let openToken = 0;

function sourceUrl() {
    const r = config.region;

    return (r && r.url) || "/admin/region/tree";
}

function optsOf(el) {
    return {
        // ⚠️ 用 getAttribute 而不是 dataset —— `data-level` 在 dataset 里是 `level`，不是 `regionLevel`。
        level: el.getAttribute("data-level") || "district",
        simple: el.getAttribute("data-simple") === "true",
        valueType: el.getAttribute("data-value-type") || "code",
        url: el.getAttribute("data-source") || sourceUrl(),
    };
}

/** 允许选到第几级（0 = 只到省）。 */
function maxDepth(o) {
    const idx = LEVELS.indexOf(o.level);

    return idx < 0 ? 2 : idx;
}

/** 隐藏域（承载原值）—— 组件把它渲染在可见输入框的**前一个兄弟节点**。 */
function hiddenOf(el) {
    const prev = el.previousElementSibling;

    return prev && prev.matches('input[type="hidden"][data-region-value]') ? prev : null;
}

/**
 * simple 模式要剥掉的行政后缀（按顺序匹配，长的在前）。
 * ⚠️ 不剥「区 / 县」（区县名的一部分）· 不剥「族」（民族名的一部分）；与 PHP 侧 App\Common\Models\Region::PLAIN_SUFFIXES 是同一份规则的两处实现 → 改一处要同步另一处。
 */
const SUFFIXES = ["特别行政区", "自治区", "自治州", "自治县", "自治旗", "地区", "盟", "省", "市"];

/** 去掉「省 / 市 / 自治区 / 自治州 …」后缀（simple 模式）。 */
function stripSuffix(p) {
    for (const s of SUFFIXES) {
        if (p.endsWith(s)) return p.slice(0, -s.length);
    }

    return p;
}

/** 选中链 → 显示文本。 */
function textOf(sel, simple) {
    const parts = LEVELS.map((l) => sel[l]?.name || "").filter(Boolean);

    return parts.map((p) => (simple ? stripSuffix(p) : p)).join(" / ");
}

/** 选中链 → 事件 detail（旧口径的 province/city/district 保留为**名称**）。 */
function detailOf(sel, o, text) {
    const names = {};
    const codes = {};
    const ids = {};

    LEVELS.forEach((l) => {
        names[l] = sel[l]?.name || "";
        codes[l] = sel[l]?.code || "";
        ids[l] = sel[l]?.id || "";
    });

    const last = [...LEVELS].reverse().find((l) => sel[l]);

    return {
        province: names.province,
        city: names.city,
        district: names.district,
        street: names.street,
        names,
        codes,
        ids,
        text,
        value: o.valueType === "name" ? text : o.valueType === "id" ? ids[last] : codes[last],
        level: last || "",
    };
}

// 数据源

function withParam(url, params) {
    const u = new URL(url, window.location.origin);
    Object.entries(params).forEach(([k, v]) => u.searchParams.set(k, v));

    return u.toString();
}

async function fetchJson(url) {
    const r = await fetch(url, { headers: { Accept: "application/json" } });
    const j = await r.json();

    // ⚠️ 框架信封 `{code, message, data}` —— code=0 成功；HTTP 恒 200，成败只看 code。
    if (!j || (typeof j.code !== "undefined" && j.code !== 0)) {
        throw new Error((j && j.message) || "region request failed");
    }

    return Array.isArray(j.data) ? j.data : [];
}

/** 某节点的直接子级（带缓存 —— 一页里反复开同一个选择器不重复请求）。 */
async function fetchChildren(o, parentId) {
    const key = `${o.url}|p:${parentId}`;
    if (childCache.has(key)) {
        return childCache.get(key);
    }

    const items = await fetchJson(withParam(o.url, { parent_id: parentId }));
    childCache.set(key, items);

    return items;
}

/** 到某节点的整条链（code / id → 省→市→区→街道）。 */
async function fetchChain(o, value, valueType) {
    const key = `${o.url}|v:${valueType}:${value}`;
    if (chainCache.has(key)) {
        return chainCache.get(key);
    }

    const params = valueType === "id" ? { id: value } : { code: value };
    const items = await fetchJson(withParam(o.url, params));
    chainCache.set(key, items);

    return items;
}

/**
 * 某一级的候选项 —— 上一级没选 → 空列表（不给「退回顶级」的错位数据）。
 * ⚠️ 拉取失败返 null（不是 []）—— 两件事不能混：[] = 这一级真的没有子项（选到头了，可提交）；null = 网络 / 服务端出错 → 混成 [] 会把一次失败当成「选到头了」而误提交半截值。
 */
async function itemsFor(o, sel, depth) {
    try {
        if (depth > 0) {
            const parent = sel[LEVELS[depth - 1]];
            if (!parent) {
                return [];
            }

            return await fetchChildren(o, parent.id);
        }

        return await fetchChildren(o, 0);
    } catch (e) {
        console.warn("[region] 子级拉取失败", e);

        return null;
    }
}

/** 整条链 → 选中状态（按库里记的 level 归位；认不出就按位置兜底）。 */
function chainToSel(chain) {
    const sel = {};

    chain.forEach((item, i) => {
        const lv = LEVELS.includes(item.level) ? item.level : LEVELS[Math.min(i, LEVELS.length - 1)];
        sel[lv] = item;
    });

    return sel;
}

/**
 * 还原控件当前的选中链。
 * ⚠️ name 口径 = 文本 → 逐级按名字匹配（每级一次请求）；code / id 口径 → 一次请求拿整条链（服务端按 code/id 反查祖先）。
 */
async function resolveInitial(el, o) {
    const hidden = hiddenOf(el);
    const value = String((hidden ? hidden.value : el.value) || "").trim();
    if (!value) {
        return {};
    }

    if (o.valueType === "name") {
        const parts = value.split("/").map((s) => s.trim()).filter(Boolean);
        const sel = {};

        for (let d = 0; d < parts.length && d < LEVELS.length; d++) {
            const items = await itemsFor(o, sel, d);
            if (items === null) {
                break; // 拉取失败 → 认不出当前值（不猜）
            }
            // ⚠️ simple 模式下存的是去掉后缀的文本 → 比对时两边都去后缀
            const hit = items.find((it) => it.name === parts[d]) || items.find((it) => stripSuffix(it.name) === stripSuffix(parts[d]));
            if (!hit) {
                break;
            }
            sel[LEVELS[d]] = hit;
        }

        return sel;
    }

    return chainToSel(await fetchChain(o, value, o.valueType));
}

// 面板

function ensurePanel() {
    if (panel) return panel;

    panel = document.createElement("div");
    panel.setAttribute("data-region-panel", "");
    panel.className = "fixed z-[9999] hidden w-72 rounded-md border border-line bg-surface p-2 shadow-card-lg";
    document.body.appendChild(panel);
    document.addEventListener("click", (e) => {
        // 用 composedPath（dispatch 时刻快照）判定：面板内点击会先重渲染 innerHTML，target 被 detach 后 closest 不再匹配 → 误判为外部点击 → 面板闪隐
        const path = e.composedPath();
        if (path.includes(panel) || e.target.closest('[data-toggle="region"]')) return;
        if (panel) panel.classList.add("hidden");
    });

    return panel;
}

function renderLoading(dd) {
    dd.innerHTML = `<p class="px-2 py-3 text-center text-xs text-faint">${escapeHtml(__("common.ui.loading"))}</p>`;
}

/** 拉取失败 —— 明确告诉用户「没加载出来」，不要静默当成「这一级没有数据」。 */
function renderError(dd) {
    dd.innerHTML = `<p class="px-2 py-3 text-center text-xs text-red-600">${escapeHtml(__("common.ui.failed_load"))}</p>`;
}

function renderPanel(dd, el, o, sel, depth, items) {
    const max = maxDepth(o);
    const tabs = LEVELS.slice(0, max + 1);
    const tabLabel = { province: __("common.ui.province"), city: __("common.ui.city"), district: __("common.ui.district"), street: __("common.ui.street") };

    dd.innerHTML = `
    <div class="mb-1.5 flex gap-1 border-b border-line px-1 pb-1.5">
      ${tabs
          .map(
              (t, i) => `
        <button type="button" data-region-tab="${i}" class="rounded px-2 py-1 text-xs transition ${i === depth ? "bg-primary-soft font-medium text-primary" : "text-muted hover:bg-surface-2"}">
          ${sel[t]?.name ? escapeHtml(sel[t].name) : escapeHtml(tabLabel[t])}</button>`
          )
          .join("")}
    </div>
    <div class="grid max-h-48 grid-cols-2 gap-0.5 overflow-y-auto sm:grid-cols-3">
      ${
          items.length
              ? items
                    .map(
                        (it, i) => `
        <button type="button" data-region-pick="${i}"
          class="flex items-center justify-between gap-1 rounded px-2 py-1.5 text-left text-xs text-fg transition hover:bg-surface-2 ${sel[tabs[depth]]?.id === it.id ? "bg-primary-soft font-medium text-primary" : ""}">
          <span class="min-w-0 truncate">${escapeHtml(it.name)}</span>
          ${sel[tabs[depth]]?.id === it.id ? '<svg class="h-3 w-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="current-color" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>' : ""}
        </button>`
                    )
                    .join("")
              : '<p class="col-span-3 px-2 py-3 text-center text-xs text-faint">' + escapeHtml(__("common.ui.no_data")) + "</p>"
      }
    </div>`;

    dd._state = { el, o, sel, depth, items };
}

function commit(el, o, sel) {
    const text = textOf(sel, o.simple);

    el.value = text;

    // ⚠️ 各级的 code 只走 `cp:updated` 的 detail.codes（读侧唯一来源）
    const detail = detailOf(sel, o, text);

    // 隐藏域的原值 = detail.value（与事件载荷同源，避免两处各算一遍「最深一级」）
    const hidden = hiddenOf(el);
    if (hidden) {
        hidden.value = detail.value;
    }

    el.dispatchEvent(new Event("change", { bubbles: true }));
    el.dispatchEvent(new CustomEvent("cp:updated", { bubbles: true, detail }));
}

/** 打开面板 —— 先还原当前选中链，再渲染第一级。 */
async function openPanel(el) {
    const token = ++openToken;
    const o = optsOf(el);
    const dd = ensurePanel();

    const rect = el.getBoundingClientRect();
    dd.style.left = `${rect.left}px`;
    dd.style.top = `${rect.bottom + 2}px`;
    dd.classList.remove("hidden");

    renderLoading(dd);

    let sel = {};
    try {
        sel = await resolveInitial(el, o);
    } catch (e) {
        console.warn("[region] 初始值解析失败", e);
    }
    if (token !== openToken) return;

    const items = await itemsFor(o, sel, 0);
    if (token !== openToken) return;

    if (items === null) {
        renderError(dd);

        return;
    }

    renderPanel(dd, el, o, sel, 0, items);
}

/** 绑定单个输入框（幂等）—— 标记 `data-mounted`（fieldlist.js 用同名属性，但各查各的选择器）。 */
export function bind(el) {
    if (el.dataset.mounted === "1") return;
    el.dataset.mounted = "1";
    el.setAttribute("readonly", ""); // 点击选值，不手输
    el.setAttribute("autocomplete", "off");

    el.addEventListener("click", () => {
        openPanel(el);
    });
}

// 面板交互（document 级委托一次）
document.addEventListener("click", async (e) => {
    if (!panel || !panel._state || panel.classList.contains("hidden")) return;
    const { el, o, sel, depth } = panel._state;

    const tab = e.target.closest("[data-region-tab]");
    if (tab) {
        const d = Number(tab.getAttribute("data-region-tab"));
        const items = await itemsFor(o, sel, d);
        const st = panel._state;
        // ⚠️ await 期间面板可能已被重开（换了控件 / 换了选中链）→ 用**当前**状态重绘，别用闭包里的旧值。
        if (!st || st.el !== el) return;
        if (items === null) {
            renderError(panel);

            return;
        }
        renderPanel(panel, st.el, st.o, st.sel, d, items);

        return;
    }

    const pick = e.target.closest("[data-region-pick]");
    if (!pick) return;

    const item = panel._state.items[Number(pick.getAttribute("data-region-pick"))];
    if (!item) return;

    const next = { ...sel };
    const level = LEVELS[depth];
    next[level] = item;
    LEVELS.slice(depth + 1).forEach((l) => delete next[l]);

    const max = maxDepth(o);
    if (depth >= max) {
        commit(el, o, next);
        panel.classList.add("hidden");

        return;
    }

    // 下一级有子项 → 继续往下；没有 → 本级即终点（那个市下面没有区，就停在市）
    const children = await itemsFor(o, next, depth + 1);
    // ⚠️ await 期间面板可能已被重开（用户点了别的控件）→ 别把旧控件的状态画到新面板上。
    if (!panel._state || panel._state.el !== el) return;

    if (children === null) {
        // 拉取失败 ≠ 「这一级没有子项」→ **不提交**（提交了就成半截值了）
        renderError(panel);

        return;
    }

    if (!children.length) {
        commit(el, o, next);
        panel.classList.add("hidden");

        return;
    }

    renderPanel(panel, el, o, next, depth + 1, children);
});

export function mountAll(root = document) {
    root.querySelectorAll('[data-toggle="region"]:not([data-mounted])').forEach(bind);
}

export const region = { bind, mountAll };
export default region;
