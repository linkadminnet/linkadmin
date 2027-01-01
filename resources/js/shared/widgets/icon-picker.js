/*!
 * shared/widgets/icon-picker.js —— 图标字段控件（x-form.icon）
 * ⚠️ 两段式：字形挂在 ti 基础类上（font-family），ti-xxx 只给字形码点 —— 漏了 ti → 既没字体也没字形 → 静默空白。
 */

import { tablerGlyph, escapeHtml } from "../core/util.js";
import { debounce } from "../core/time.js";

/**
 * 渲染预览（字形图标）。
 * @param {HTMLElement} box  预览容器
 * @param {string} value      当前值
 */
function renderPreview(box, value) {
    box.innerHTML = "";

    const glyph = tablerGlyph(value);
    if (!glyph) return;

    const i = document.createElement("i");
    i.className = `ti ${glyph} text-lg`;
    box.appendChild(i);
}

/**
 * 页面级图标清单（x-form.icon 用 @once 整页只输出一个 script#la-icon-list）。
 * ⚠️ 模块级缓存：那个 script 挂在第一个图标字段里 —— 那个字段被动态删掉后，之后才绑定的字段仍要拿得到清单。
 */
let pageIconNames = null;

/**
 * 读图标清单：实例自带 `data-icon-list`（显式传了 `icons`）> 页面级那份 > 老的 `data-la-icon-list`。
 * @param {HTMLElement} rootEl  [data-icon-field]
 */
function readIconNames(rootEl) {
    try {
        // ⚠️ 属性名要与 Blade 组件一致（x-form.icon 渲染的是 data-icon-list）—— 这里原先读 dataset.laIconList（= data-la-icon-list）→ 组件从没渲染过那个属性 → 清单恒空 → 图标网格空白、选不了图标（静默失败，不报错）；老的 laIconList 留着兼容外部自定义字段
        const own = rootEl.dataset.iconList || rootEl.dataset.laIconList;
        if (own) return JSON.parse(own);

        if (pageIconNames === null) {
            const doc = rootEl.ownerDocument || document;
            const pageList = doc.getElementById("la-icon-list");
            pageIconNames = JSON.parse((pageList && pageList.textContent) || "[]");
        }
        return pageIconNames.slice();
    } catch (e) {
        return [];
    }
}

/**
 * 给一个图标字段容器绑定行为。
 * @param {HTMLElement} rootEl  [data-icon-field]
 */
function bindIconField(rootEl) {
    if (rootEl.dataset.iconBound) return;
    rootEl.dataset.iconBound = "1";

    const input = rootEl.querySelector("[data-icon-input]");
    const preview = rootEl.querySelector("[data-icon-preview]");
    const chooseBtn = rootEl.querySelector("[data-icon-choose]");
    const clearBtn = rootEl.querySelector("[data-icon-clear]");
    const modal = rootEl.querySelector("[data-icon-modal]");
    const grid = rootEl.querySelector("[data-icon-grid]");
    const emptyEl = rootEl.querySelector("[data-icon-empty]");
    const searchEl = rootEl.querySelector("[data-icon-search]");

    if (!input) return;

    const iconNames = readIconNames(rootEl);
    // 预建小写名数组 —— 过滤时不再对每个名字各做一次 String(n).toLowerCase()
    const iconNamesLower = iconNames.map((n) => String(n).toLowerCase());

    // ── 预览随输入实时更新 ──
    const syncPreview = () => {
        if (preview) renderPreview(preview, input.value);
    };
    input.addEventListener("input", syncPreview);
    syncPreview();

    // ── 清空 ──
    clearBtn?.addEventListener("click", () => {
        input.value = "";
        syncPreview();
        input.dispatchEvent(new Event("change", { bubbles: true }));
    });

    // ── 字形图标网格浮层 ──
    if (modal && grid) {
        const openModal = () => {
            modal.classList.remove("hidden");
            modal.classList.add("flex");
            renderGrid("");
            searchEl?.focus();
        };
        const closeModal = () => {
            modal.classList.add("hidden");
            modal.classList.remove("flex");
        };

        const renderGrid = (q) => {
            const kw = String(q || "")
                .trim()
                .toLowerCase();
            const list = kw ? iconNames.filter((_, i) => iconNamesLower[i].includes(kw)) : iconNames;

            grid.innerHTML = "";
            if (emptyEl) emptyEl.classList.toggle("hidden", list.length > 0);

            // 一次插整批（DocumentFragment）+ 网格上一个委托 click —— 不再每个按钮一个监听
            const frag = document.createDocumentFragment();
            list.forEach((name) => {
                const cell = document.createElement("button");
                cell.type = "button";
                cell.title = name;
                cell.className =
                    "flex size-9 items-center justify-center rounded border border-line bg-surface text-muted hover:border-primary hover:text-primary";
                cell.dataset.iconName = name;
                cell.innerHTML = `<i class="ti ti-${escapeHtml(name)} text-lg"></i>`;
                frag.appendChild(cell);
            });
            grid.appendChild(frag);
        };

        grid.addEventListener("click", (e) => {
            const cell = e.target.closest?.("button[data-icon-name]");
            if (!cell || !grid.contains(cell)) return;
            input.value = "ti ti-" + cell.dataset.iconName;
            syncPreview();
            input.dispatchEvent(new Event("change", { bubbles: true }));
            closeModal();
        });

        chooseBtn?.addEventListener("click", openModal);
        rootEl.querySelectorAll("[data-icon-modal-cancel]").forEach((b) => b.addEventListener("click", closeModal));
        /* 输入即过滤（防抖 200ms）；中文输入法逐字母触发 input → composition 期间不重建 */
        let composing = false;
        const rerender = debounce(() => renderGrid(searchEl.value), 200);
        searchEl?.addEventListener("compositionstart", () => {
            composing = true;
        });
        searchEl?.addEventListener("compositionend", () => {
            composing = false;
            rerender();
        });
        searchEl?.addEventListener("input", () => {
            if (!composing) rerender();
        });
        searchEl?.addEventListener("keydown", (e) => {
            if (e.key === "Escape") closeModal();
        });
    }
}


function autoScanDeclarative() {
    if (typeof document === "undefined") return;

    const SELECTOR = "[data-icon-field]:not([data-icon-bound])";

    /** 绑一个（已绑的由 bindIconField 里的 iconBound 早退）。 */
    const init = (rootEl) => {
        try {
            bindIconField(rootEl);
        } catch (e) {
            console.error("[icon-picker.js]", e);
        }
    };

    const scan = () => {
        document.querySelectorAll(SELECTOR).forEach(init);
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", scan);
    } else {
        scan();
    }

    if (typeof MutationObserver !== "undefined") {
        /* ⚠️ 只扫新增的子树 —— 原先「任意 DOM 变更 → 全文档 querySelectorAll」会被自己的渲染 / select portal / Tabulator 建表反复触发。 */
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches?.(SELECTOR)) init(n);
                    else n.querySelectorAll?.(SELECTOR).forEach(init);
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}

autoScanDeclarative();
