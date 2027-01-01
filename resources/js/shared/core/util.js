/**
 * shared/core/util.js · 通用工具 + 图标（**只有 Tabler 一套**图标字体）
 * ⚠️ **字体子集**：白名单外的图标**静默空白** → 新增图标须重编子集 `php artisan system:icons-subset`。
 */

import { MSG, post } from "./protocol.js";

/**
 * 图标渲染 —— `icon('ti ti-shopping-bag')` → `<i class="ti ti-shopping-bag"></i>`（单段式也认）。
 * ⚠️ **`ti` 基础类必须与 `ti-*` 同时出现** —— 字形挂在 `ti` 上，少一个 → 静默空白。
 */
export function icon(name, cls = "h-4 w-4") {
    const glyph = tablerGlyph(name);
    if (!glyph) return "";

    const tokens = String(cls).split(/\s+/).filter(Boolean);
    const sizeTokens = tokens.filter((t) => /^[hw]-[\d.]+$/.test(t));
    const rest = tokens.filter((t) => !/^[hw]-[\d.]+$/.test(t));

    const SIZE_BY_REM = {
        // h-N（rem 单位的 Tailwind 尺寸）→ 等效字号类
        2: "text-[8px]",
        2.5: "text-[10px]",
        3: "text-xs",
        3.5: "text-sm",
        4: "text-base",
        5: "text-xl",
        6: "text-2xl",
        7: "text-3xl",
        8: "text-4xl",
    };
    let size = "text-base";
    if (sizeTokens.length) {
        size = SIZE_BY_REM[sizeTokens[0].slice(2)] || "text-base";
    }

    const extra = rest.length ? " " + rest.join(" ") : "";
    // ⚠️ 必须转义 —— 图标名来自 DB（sys_auth_rule.icon）且要进 innerHTML，不转义就是存储型 XSS。
    return `<i class="ti ${escapeHtml(glyph)} ${escapeHtml(size)}${escapeHtml(extra)}"></i>`;
}

/**
 * Tabler 字形类的**严格白名单** —— 只认 `ti-` + 小写字母/数字/连字符。
 * ⚠️ 不只是「找第一个 ti- 开头的 token」：那样 `ti-x"onmouseover=alert(1)` 之类的注入会被当成合法字形类。
 */
const GLYPH_RE = /^ti-[a-z0-9]+(?:-[a-z0-9]+)*$/;

export function tablerGlyph(name) {
    const parts = String(name || "")
        .trim()
        .split(/\s+/)
        .filter(Boolean);
    const found = parts.find((p) => p.startsWith("ti-"));
    return found && GLYPH_RE.test(found) ? found : "";
}

export function escapeHtml(str) {
    return String(str ?? "").replace(
        /[&<>"']/g,
        (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]
    );
}

/**
 * 工具栏按钮「只留图标」—— 去掉按钮里的文字节点，并摘掉图标上的左右外边距。
 * ⚠️ 按钮自身用弹性布局 + 间距属性（.la-btn-*）→ 图标间距由按钮负责，图标再带外边距就是双份间距；去掉文字后必须补 title / aria-label。
 *
 * @param {HTMLElement} btn
 * @param {string} [label] 无障碍名（title + aria-label）
 */
export function iconOnlyButton(btn, label) {
    if (!btn) return;
    for (const node of Array.from(btn.childNodes)) {
        if (node.nodeType === 3 && node.textContent.trim()) node.remove();
    }
    btn.querySelectorAll("svg, i").forEach((el) => {
        for (const cls of Array.from(el.classList)) {
            if (/^m[rl]-\d/.test(cls)) el.classList.remove(cls);
        }
    });
    if (label) {
        btn.setAttribute("title", label);
        btn.setAttribute("aria-label", label);
    }
}

export function normalizeHref(href) {
    if (!href) return "";
    let h = String(href);
    try {
        if (/^https?:\/\//.test(h)) {
            const u = new URL(h);
            h = u.pathname + u.search;
        }
    } catch (e) {
        /* 保留原样 */
    }
    return h.replace(/\/+$/, "") || "/";
}

export function uid(prefix = "") {
    return prefix + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
}

/**
 * 「当前页是不是弹窗 iframe」—— 弹窗宿主（shared/overlay/modal.js）给 iframe 打了 data-modal-frame="1"，子页靠 window.frameElement 读它。
 * ⚠️ 不能只用 window.parent !== window 判断 —— 后台壳的 Tab 页也是 iframe，但刷新自己才对。
 * @returns {boolean}
 */
export function isInLaModal() {
    try {
        return window.frameElement?.dataset?.modalFrame === "1";
    } catch (e) {
        return false; // 跨源访问抛错 → 不是同源弹窗
    }
}

/**
 * 子页 → 弹窗宿主：「我保存成功了，请关弹窗（并刷父表格）」。
 * ⚠️ refresh 与 reload 是两个维度：refresh = 重拉父表格，reload = 整页刷新父窗口；两者都做 = 两次请求 → 宿主侧按「reload 优先」处理。
 *
 * @param {boolean} refresh 是否要刷新父表格
 * @param {any} data      业务返回数据
 * @param {string} message 成功提示文案（宿主弹 —— 子页的 toast 会随 iframe 一起销毁）
 * @param {boolean} reload 是否要整页刷新父窗口
 */
export function notifyModalClosed(refresh = true, data = null, message = "", reload = false) {
    if (window.parent === window) {
        // 不在 iframe 内（popup as page 而非 modal）→ 自己带 _t 破缓存重载
        if (refresh) {
            const u = new URL(location.href);
            u.searchParams.set("_t", Date.now());
            location.href = u.toString();
        }
        return false;
    }
    try {
        post(window.parent, MSG.MODAL_CLOSE, { refresh, data, result: "success", message, reload });
        return true;
    } catch (e) {
        return false;
    }
}
