/**
 * shared/overlay/modal.js · Admin.modal —— 基于二开 preline HSOverlay（iframe-modal extension）
 * ⚠️ iframe 高度**默认固定不自动测高** —— fork 的 autoHeight 量的是 iframe **视口**高度，而 embed 布局让 inner 文档高 = 视口高 → 高度虚高/抖动。
 */
import { escapeHtml, icon, uid } from "../core/util.js";
import { MSG, EVT, post, onMessage } from "../core/protocol.js";
import { __ } from "../core/i18n.js";

const SIZE_MAX_WIDTH = {
    sm: "24rem",
    md: "32rem",
    lg: "48rem",
    xl: "64rem",
    "2xl": "72rem",
    full: "100%",
};

/** 弹窗 iframe 默认高度（fork 只认 px|%，'%' 换算成 vh → '70%' = 70vh;⚠️ 直写 vh 会被当 null → 退回 400px） */
const DEFAULT_IFRAME_HEIGHT = "70%";

/** 打开栈（后进先出；ESC/遮罩关栈顶由 preline 无障碍层处理） */
const stack = [];

function ensureCollection() {
    if (!window.$hsOverlayCollection) window.$hsOverlayCollection = [];
}

/** loading 层（iframe body / 片段 body 通用） */
function showLoading(container, text = __("common.ui.loading_2")) {
    hideLoading(container);
    container.classList.add("min-h-32");
    const el = document.createElement("div");
    el.setAttribute("data-modal-loading", "");
    el.className =
        "absolute inset-0 z-10 flex items-center justify-center bg-surface/80 transition-opacity duration-150";
    el.innerHTML = `
    <div class="flex flex-col items-center gap-2.5">
      <div class="h-7 w-7 animate-spin rounded-full border-2 border-line border-t-primary"></div>
      <p class="text-xs text-faint">${escapeHtml(text)}</p>
    </div>`;
    container.appendChild(el);
    return el;
}

/** loading 层淡出移除 */
function hideLoading(container) {
    const el = container.querySelector("[data-modal-loading]");
    if (!el) return;
    el.classList.add("opacity-0");
    setTimeout(() => el.remove(), 150);
}

/** 错误态（替换 loading）：可重试可关闭 */
function showError(container, { title = __("common.ui.failed_load"), message = "", onRetry } = {}) {
    hideLoading(container);
    container.querySelector("[data-modal-load-error]")?.remove();
    const el = document.createElement("div");
    el.setAttribute("data-modal-load-error", "");
    el.className = "absolute inset-0 z-10 flex items-center justify-center bg-surface/80";
    el.innerHTML = `
    <div class="flex flex-col items-center gap-2.5 px-6 text-center">
      <span class="flex h-10 w-10 items-center justify-center rounded-full bg-red-50 text-red-500 dark:bg-red-500/10">
        ${icon("ti-alert-triangle", "h-5 w-5")}
      </span>
      <p class="text-sm font-bold text-fg">${escapeHtml(title)}</p>
      ${message ? `<p class="max-w-xs text-xs leading-relaxed break-words text-muted">${escapeHtml(message)}</p>` : ""}
      <div class="mt-1 flex gap-2">
        ${onRetry ? `<button type="button" data-modal-retry class="la-btn-primary px-3 py-1.5 text-xs">${__("common.ui.retry")}</button>` : ""}
        <button type="button" data-modal-error-close class="la-btn-default px-3 py-1.5 text-xs">${__("common.addon.close")}</button>
      </div>
    </div>`;
    container.appendChild(el);
    el.querySelector("[data-modal-retry]")?.addEventListener("click", onRetry);
    el.querySelector("[data-modal-error-close]")?.addEventListener("click", () => close(container.closest(".hs-overlay")));
}

/**
 * 最大化/还原（layer 式）：用 inline style 绕开 Tailwind 4 扫不到 [data-maximized] + `:has()` 的问题。
 * ⚠️ 卡片全屏要同时清掉 overlay 的 padding（否则四周留 1rem 空隙）；还原时用缓存的原始值精确复原，不靠清空 inline style。
 */
function setMaximized(card, on) {
    if (!card || on === card.hasAttribute("data-maximized")) return;
    const overlay = card.closest(".hs-overlay");
    const body = card.querySelector("[data-modal-body], [data-hs-iframe-body]");
    const iframe = body?.querySelector("iframe");

    // 缓存原始值(还原时精确复原,而非依赖空字符串消除 inline style)
    if (!card._patOrigStyle) {
        card._patOrigStyle = {
            maxWidth: card.style.maxWidth || "",
            maxHeight: card.style.maxHeight || "",
            width: card.style.width || "",
            height: card.style.height || "",
            margin: card.style.margin || "",
            borderRadius: card.style.borderRadius || "",
        };
        if (overlay) overlay._patOrigPadding = overlay.style.padding || "";
        if (body)
            body._patOrigStyle = {
                height: body.style.height || "",
                maxHeight: body.style.maxHeight || "",
                flex: body.style.flex || "",
            };
        if (iframe)
            iframe._patOrigStyle = {
                height: iframe.style.height || "",
                minHeight: iframe.style.minHeight || "",
            };
    }

    // 切换瞬间挂过渡（fork 的 cardOpacityObserver 占用 inline transition，结束后还原其 opacity 过渡）
    card.style.transition = "all .2s ease";

    if (on) {
        card.setAttribute("data-maximized", "");
        // 卡片撑满 viewport(覆盖 buildSkeleton 时的 max-width: 32rem + margin: 1.5rem auto)
        card.style.maxWidth = "100vw";
        card.style.maxHeight = "100vh";
        card.style.width = "100vw";
        card.style.height = "100vh";
        card.style.margin = "0 auto";
        card.style.borderRadius = "0";

        // ★ 关键:清掉 overlay 的 p-4 padding,否则四周留 1rem 空隙 → 「没真全屏」bug
        if (overlay) {
            overlay.style.setProperty("padding", "0", "important");
        }
        // body 撑满卡片剩余空间(header + footer 占掉的空间)
        if (body) {
            body.style.setProperty("height", "100%", "important");
            body.style.setProperty("max-height", "none", "important");
            body.style.setProperty("flex", "1 1 auto", "important");
        }
        // iframe 自身也要撑满(防止 HSOverlay fork 给 iframe 设的固定 px height 留下空白)
        if (iframe) {
            iframe.style.setProperty("height", "100%", "important");
            iframe.style.setProperty("min-height", "0", "important");
        }
    } else {
        card.removeAttribute("data-maximized");
        // 还原 buildSkeleton 默认尺寸(精确复原原始 inline style)
        Object.assign(card.style, card._patOrigStyle);
        if (overlay && "_patOrigPadding" in overlay) {
            overlay.style.padding = overlay._patOrigPadding;
        }
        if (body && body._patOrigStyle) {
            Object.assign(body.style, body._patOrigStyle);
        }
        if (iframe && iframe._patOrigStyle) {
            Object.assign(iframe.style, iframe._patOrigStyle);
        }
    }
    setTimeout(() => {
        card.style.transition = "opacity 200ms ease-out";
    }, 220);
    const btn = card.querySelector("[data-modal-maximize]");
    // ⚠️ icon() 的参数**必须带 ti- 前缀** —— 少了它 tablerGlyph() 返回空串 → 按钮里啥都没有
    if (btn) btn.innerHTML = icon(on ? "ti-copy" : "ti-maximize", "h-4 w-4");
}

function toggleMaximize(target) {
    const el = typeof target === "string" ? document.querySelector(target) : target;
    const card = (el || stack[stack.length - 1]?.el)?.querySelector?.("[data-modal-card]");
    if (card) setMaximized(card, !card.hasAttribute("data-maximized"));
}

/** 最小化：宿主 overlay + 遮罩一并视觉隐藏（HSOverlay 状态不动，页面可继续操作），左下角 dock 生成 chip */
const minimized = [];
let minimizeDock = null;

function minimize(el) {
    if (minimized.some((m) => m.el === el)) return;
    const title = el.querySelector("[data-modal-header] h3")?.textContent.trim() || __("common.ui.modal");
    el.style.display = "none";
    // 遮罩一并藏掉 → 页面恢复可交互；还原时按记录放回
    el._patHiddenBackdrops = [...document.querySelectorAll(".hs-overlay-backdrop")].filter(
        (b) => getComputedStyle(b).display !== "none"
    );
    el._patHiddenBackdrops.forEach((b) => {
        b.style.display = "none";
    });
    if (!minimizeDock) {
        minimizeDock = document.createElement("div");
        minimizeDock.className = "fixed bottom-3 left-3 z-[60] flex flex-col items-start gap-1.5";
        document.body.appendChild(minimizeDock);
    }
    const chip = document.createElement("div");
    chip.setAttribute("data-modal-minimized-chip", ""); // 底色 / 字色由 admin.css 按弹窗顶栏那套（侧栏变量）给
    chip.className =
        "inline-flex items-center overflow-hidden rounded-md border border-line bg-surface text-xs shadow-card-lg";
    chip.innerHTML = `
    <button type="button" data-chip-restore class="inline-flex max-w-48 items-center gap-1.5 px-3 py-1.5 text-fg transition hover:text-primary">
      ${icon("ti-arrows-maximize", "h-3.5 w-3.5 shrink-0")}<span class="truncate">${escapeHtml(title)}</span>
    </button>
    <button type="button" data-chip-close class="p-1.5 text-faint transition hover:text-red-500" aria-label="${__("common.addon.close")}">
      <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
    </button>`;
    chip.querySelector("[data-chip-restore]").addEventListener("click", () => restore(el));
    chip.querySelector("[data-chip-close]").addEventListener("click", () => close(el));
    minimizeDock.appendChild(chip);
    minimized.push({ el, chip });
}

function restore(el) {
    const i = minimized.findIndex((m) => m.el === el);
    if (i === -1) return;
    const [m] = minimized.splice(i, 1);
    m.chip.remove();
    if (minimizeDock && !minimizeDock.childElementCount) {
        minimizeDock.remove();
        minimizeDock = null;
    }
    m.el.style.display = "";
    (m.el._patHiddenBackdrops || []).forEach((b) => {
        b.style.display = "";
    });
    delete m.el._patHiddenBackdrops;
}

/** 当前主题 payload（与壳 tabs.broadcast('pat:theme') 同构） */
function themePayload() {
    return {
        color: document.documentElement.dataset.theme,
        dark: document.documentElement.classList.contains("dark"),
    };
}

/**
 * 表单弹窗：iframe 表单页带 [data-form-actions] 按钮行时，隐藏行内按钮并把同款按钮挂到弹窗底部（[data-modal-footer]）。
 * ⚠️ 用 innerHTML 克隆（不是 textContent）—— 否则按钮里的图标 / 子元素会丢；★ iframe 被刷新后是新文档：行内按钮要重新隐藏，footer 副本要重建（旧副本转发到的是已销毁的按钮 → 点了没反应）。
 */
function mountFormFooter(card, iframe) {
    let rows = [];
    try {
        rows = [...(iframe.contentDocument?.querySelectorAll("[data-form-actions]") ?? [])];
    } catch (e) {
        return;
    }
    if (!rows.length) return;
    // 保存（submit）在前，重置 / 取消在后；其余按钮保持原相对顺序（sort 稳定）
    const sorted = (row) => [...row.querySelectorAll("button")].sort((a, b) => (b.type === "submit") - (a.type === "submit"));
    // ⚠️ 多表单（插件配置页：每个分组一个 form）→ footer 的副本要跟着「当前可见」的 form 走，否则页签切到第 3 组、点保存却提交了第 1 组
    const liveRow = () => rows.find((r) => !r.closest("form")?.classList.contains("hidden")) || rows[0];
    const actions = sorted(rows[0]);
    if (!actions.length) return;
    // 行内那排按钮永远隐藏（刷新后是新文档，不重新隐藏就会又露出来）—— 多表单时**每一排**都藏
    rows.forEach((r) => r.classList.add("hidden"));
    // footer 已在（iframe 刷新过）→ 清空重建；否则新建
    let footer = card.querySelector("[data-modal-footer]");
    if (footer) {
        footer.innerHTML = "";
    } else {
        footer = document.createElement("div");
        footer.setAttribute("data-modal-footer", "");
        footer.className = "flex justify-center gap-2 border-t border-line px-5 py-3";
        card.appendChild(footer);
    }
    actions.forEach((btn, i) => {
        const b = document.createElement("button");
        b.type = "button";
        b.className = btn.className;
        // 弹窗底部的按钮只留文案：克隆时去掉 ti-* 图标（保存 / 重置），并清掉图标留下的前导空白
        const render = (src) => {
            b.innerHTML = src.innerHTML;
            b.querySelectorAll("i.ti").forEach((el) => el.remove());
            while (b.firstChild?.nodeType === 3 && !b.firstChild.textContent.trim()) b.firstChild.remove();
        };
        render(btn);
        b.addEventListener("click", () => sorted(liveRow())[i]?.click());
        // 原按钮的文案变化（提交中的「保存中…」/ 恢复）→ 同步到 footer 副本
        const sync = () => {
            const live = sorted(liveRow())[i];
            if (live && b.innerHTML !== live.innerHTML) render(live);
        };
        try {
            // ⚠️ 每一排按钮都监听 —— 活的那排会随页签切换
            rows.forEach((row) => {
                sorted(row).forEach((x) => {
                    new MutationObserver(sync).observe(x, { childList: true, subtree: true, characterData: true });
                });
            });
        } catch (e) {
            /* ignore */
        }
        footer.appendChild(b);
    });
}

/** 同步主题到弹窗 iframe 子页（tabs.broadcast 只覆盖 Tab iframe）—— 同源直接改子页 <html> 属性,
 *  跨源退回 postMessage（子页 child 模式自行应用） */
function syncTheme(iframe) {
    const payload = themePayload();
    try {
        const root = iframe.contentDocument?.documentElement;
        if (root) {
            if (payload.color) root.dataset.theme = payload.color;
            root.classList.toggle("dark", !!payload.dark);
            return;
        }
    } catch (e) {
        /* 跨源 → postMessage 兜底 */
    }
    try {
        post(iframe.contentWindow, MSG.THEME, payload);
    } catch (e) {
        /* 跨域/未就绪静默 */
    }
}

/** 动态创建 overlay 容器骨架（每次 open 一个，用后即焚） */
function buildSkeleton({ id, drawer, title, maximizable }) {
    const el = document.createElement("div");
    el.id = id;
    el.className = "hs-overlay hidden";
    el.setAttribute("aria-labelledby", `${id}-title`);

    const winBtnCls = "rounded p-1.5 text-muted transition hover:bg-surface-2 hover:text-fg";
    const closeBtn = `
    <button type="button" data-modal-close class="${winBtnCls}" aria-label="Close">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
    </button>`;
    const maximizeBtn = maximizable
        ? `<button type="button" data-modal-minimize class="${winBtnCls}" aria-label="${__("common.ui.minimize_bottom")}">
        ${icon("ti-minimize", "h-4 w-4")}
      </button>
      <button type="button" data-modal-maximize class="${winBtnCls}" aria-label="${__("common.ui.maximize_restore")}">
        ${icon("ti-maximize", "h-4 w-4")}
      </button>`
        : "";

    if (drawer) {
        // Drawer：fixed 侧滑面板（自带 transform 动画，open 状态由 MutationObserver 同步）
        const placement = drawer.placement || "right";
        const posCls = {
            right: "right-0 top-0 h-full",
            left: "left-0 top-0 h-full",
            top: "top-0 inset-x-0",
            bottom: "bottom-0 inset-x-0",
        }[placement];
        el.classList.add("fixed", "z-[60]", ...posCls.split(" "));
        el.innerHTML = `
      <div data-modal-card class="flex h-full w-full ${placement === "left" || placement === "right" ? "max-w-md" : "max-h-md"} flex-col bg-surface border-line ${placement === "left" ? "border-r" : placement === "right" ? "border-l" : "border-b"} shadow-card-lg" style="transform: translateX(${placement === "right" ? "100%" : placement === "left" ? "-100%" : "0"}); transition: transform .25s ease;">
        <div data-modal-header class="flex items-center justify-between border-b border-line px-5 py-2.5">
          <h3 id="${id}-title" class="text-sm font-bold text-fg">${escapeHtml(title || "")}</h3>
          <div class="flex items-center gap-0.5">${closeBtn}</div>
        </div>
        <div data-modal-body class="relative flex-1 overflow-y-auto p-5"></div>
      </div>`;
        // open/close 状态 → transform 同步（规避 preline 变体类依赖）
        const card = el.querySelector("[data-modal-card]");
        new MutationObserver(() => {
            const opened = el.classList.contains("opened");
            const t = placement === "right" ? "100%" : placement === "left" ? "-100%" : "0";
            card.style.transform = opened
                ? "translateX(0)"
                : `translateX(${placement === "top" || placement === "bottom" ? "0" : t})`;
            if (placement === "top") card.style.transform = opened ? "translateY(0)" : "translateY(-100%)";
            if (placement === "bottom") card.style.transform = opened ? "translateY(0)" : "translateY(100%)";
        }).observe(el, { attributes: true, attributeFilter: ["class"] });
        return el;
    }

    // Modal：居中卡片（header 双击空白区可切换最大化，见 open()）
    el.classList.add("fixed", "inset-0", "z-[60]", "flex", "items-center", "justify-center", "p-4");
    el.innerHTML = `
    <div data-modal-card class="flex max-h-full w-full flex-col overflow-hidden rounded-md bg-surface shadow-card-lg" style="max-width: 32rem; margin: 1.5rem auto;">
      <div data-modal-header class="flex select-none items-center justify-between border-b border-line px-5 py-2.5">
        <h3 id="${id}-title" class="text-sm font-bold text-fg">${escapeHtml(title || "")}</h3>
        <div class="flex items-center gap-0.5">${maximizeBtn}${closeBtn}</div>
      </div>
      <div data-modal-body class="relative overflow-y-auto"></div>
    </div>`;
    return el;
}

/** 等待 overlay 关闭（class 摘除）→ resolve(result)
 *  ⚠️ 必须等 opened 出现过一次再监听摘除 —— preline open() 先摘隐藏类后加 opened，中间的异步间隙 'opened' 不存在，直接判断会误触发「闪现即关」 */
function onClose(overlayEl, cb) {
    let openedOnce = false;
    const ob = new MutationObserver(() => {
        if (overlayEl.classList.contains("opened")) {
            openedOnce = true;
            return;
        }
        if (openedOnce) {
            ob.disconnect();
            cb();
        }
    });
    ob.observe(overlayEl, { attributes: true, attributeFilter: ["class"] });
}

/**
 * 打开弹窗。
 * @param {object|string} opts  对象入参；或传 string = url（v2 位置参数写法 open(url, title, {...}) 自动转对象）
 *   url → iframe 模式；html → 片段模式；title / size / width / height / autoHeight / drawer{placement} / footer{confirmText,cancelText,onConfirm} / maximizable（默认 true，Drawer 恒 false）/ startMaximized / loadTimeout(20000) / minLoading(300) / silentLoading / onLoaded(el, handle) / onSuccess(data) / onClose(result, data)
 * @returns {Promise<'success'|'closed'>} resolve 关闭结果；同时附挂 v2 风格句柄 {id, el, close, toggleMaximize}
 */
export function open(optsOrUrl = {}, title, rest = {}) {
    const opts = typeof optsOrUrl === "string" ? { ...rest, url: optsOrUrl, title } : optsOrUrl;
    ensureCollection();
    const HSOverlay = window.HSOverlay;
    if (!HSOverlay)
        return Promise.reject(
            new Error(__("common.ui.preline_loaded_hsoverlay_exist"))
        );

    const id = opts.id || `la-modal-${uid()}`;
    const isIframe = !!opts.url && !opts.drawer;
    const maximizable = !opts.drawer && opts.maximizable !== false;
    const el = buildSkeleton({ id, drawer: opts.drawer, title: opts.title, maximizable });
    const card = el.querySelector("[data-modal-card]");
    const header = el.querySelector("[data-modal-header]");
    const body = el.querySelector("[data-modal-body]");
    document.body.appendChild(el);

    const handle = {
        id,
        el,
        close: (result) => close(el, result),
        toggleMaximize: () => toggleMaximize(el),
    };
    stack.push(handle);
    // 嵌套层级 → 动态 z-index（backdrop = el-1,自动压住下层弹窗;单层走骨架默认 z-[60]）
    if (stack.length > 1) el.style.zIndex = String(60 + stack.length * 10);

    let resolveWith = () => {};
    const done = new Promise((resolve) => {
        resolveWith = resolve;
    });
    Object.assign(done, handle); // v2 句柄式用法：返回的 Promise 同步携带 handle

    // 加载计时器（关闭时清理，防泄漏）
    let loadTimer = null;
    let loadingShownAt = 0;

    // 关闭监听（preline 摘除 opened 类时触发）
    onClose(el, () => {
        if (loadTimer) clearTimeout(loadTimer);
        const result = el.dataset.laResult === "success" ? "success" : "closed";
        restore(el); // 最小化中直接被关闭（如 ESC）→ 清理左下角 chip
        setTimeout(() => el.remove(), 250); // 等动画
        stack.splice(stack.indexOf(handle), 1);
        // ⚠️ 载荷（payload）作为第 2 个参数 —— 第 1 个是结果串（success / closed）；core.js 的 [data-modal] 委托靠 payload.refresh 判断「保存成功 → 刷父页」
        opts.onClose && opts.onClose(result, el.dataset.laData ? JSON.parse(el.dataset.laData) : undefined);
        resolveWith(result, el.dataset.laData ? JSON.parse(el.dataset.laData) : undefined);
    });

    el.querySelector("[data-modal-close]")?.addEventListener("click", () => close(el));

    // 最大化：按钮 + 双击标题栏空白区（layer 同款习惯）
    if (maximizable) {
        header.querySelector("[data-modal-maximize]")?.addEventListener("click", () => toggleMaximize(el));
        header.querySelector("[data-modal-minimize]")?.addEventListener("click", () => minimize(el));
        header.addEventListener("dblclick", (e) => {
            if (e.target.closest("button")) return;
            toggleMaximize(el);
        });
    }

    if (isIframe) {
        // iframe 模式：标题栏由骨架自建（pat token 随主题）→ 传空 modalTitle 让 fork 跳过默认 header 注入（其 header 是硬编码亮色内联样式,暗色下突兀）
        const overlayOpts = {
            iframeUrl: opts.url,
            modalTitle: "",
            iframeTitle: opts.title || "modal",
            // ★ 不自动测高（默认关）：embed 布局 html.h-full → 量到的是 iframe 视口高不是内容高,高度虚高且会抖
            autoHeight: opts.autoHeight === true,
            // 嵌套弹窗不关上一层（preline 默认 isClosePrev: true，栈式管理改为本文件负责）
            isClosePrev: false,
            ...(opts.size ? { size: opts.size } : {}),
            ...(opts.width ? { width: opts.width } : {}),
            ...(opts.height ? { height: opts.height } : { height: DEFAULT_IFRAME_HEIGHT }),
        };
        // 复用骨架 body 作为 fork 的 iframe 容器（fork 对已有 [data-hs-iframe-body] 只挂 iframe 不改样式）
        body.setAttribute("data-hs-iframe-body", "");
        body.classList.add("flex-1");
        card.style.maxWidth = SIZE_MAX_WIDTH[opts.size] || opts.width || "48rem";
        card.style.margin = "1.5rem auto";
        const instance = new window.HSOverlay(el, overlayOpts);
        instance.open();

        // loading / 超时错误态（fork 建好 iframe 后挂监听）
        const iframe = body.querySelector("iframe");
        if (iframe) {
            /*
             * ★ 标记「这是弹窗 iframe」—— 子页靠 `window.frameElement.dataset.laModal` 判定。
             * ⚠️ 必须同步打：iframe 的 src 刚设上，文档还在网络加载中 → 此时打标记来得及。
             */
            iframe.setAttribute("data-modal-frame", "1");
            let settled = false;
            const timeout = opts.loadTimeout ?? 20000;

            const settle = () => {
                settled = true;
                if (loadTimer) clearTimeout(loadTimer);
                setTimeout(
                    () => {
                        hideLoading(body);
                        body.querySelector("[data-modal-load-error]")?.remove();
                        // 子页就绪 → 同步宿主当前主题（子页硬编码默认主题，晚于壳换肤打开时会闪错主题）
                        syncTheme(iframe);
                        // 表单页接管：iframe 带 [data-form-actions] → 行内按钮隐藏，宿主 footer 转发
                        mountFormFooter(card, iframe);
                    },
                    Math.max(0, (opts.minLoading ?? 300) - (Date.now() - loadingShownAt))
                );
            };
            // ⚠️ iframe 初始空白文档也触发一次 load（href 已是目标地址、rs=complete 但 body 还是空的）—— 以 body 是否有元素区分，否则 loading 会被幻影 load 提前撤掉
            iframe.addEventListener("load", () => {
                let real = true;
                try {
                    const doc = iframe.contentDocument;
                    if (doc) real = doc.readyState === "complete" && (doc.body?.childElementCount ?? 0) > 0;
                } catch (e) {
                    real = true; // 跨源访问抛错 = 真实页面已加载
                }
                if (real) settle();
            });

            if (!opts.silentLoading) {
                showLoading(body);
                loadingShownAt = Date.now();
                const armTimeout = (message) => {
                    if (!(timeout > 0)) return;
                    loadTimer = setTimeout(() => {
                        if (settled) return;
                        showError(body, {
                            title: __("common.ui.load_timed_out"),
                            message,
                            onRetry: () => {
                                settled = false;
                                body.querySelector("[data-modal-load-error]")?.remove();
                                showLoading(body);
                                iframe.src = opts.url + (opts.url.includes("?") ? "&" : "?") + "_t=" + Date.now();
                                armTimeout(
                                    __("common.ui.responding_retry_again")
                                );
                            },
                        });
                    }, timeout);
                };
                armTimeout(
                    __("common.ui.page_respond_count_seconds_check_network", Math.round(timeout / 1000))
                );
            }
        }

        if (opts.startMaximized && maximizable) setMaximized(card, true);
        opts.onLoaded && opts.onLoaded(el, handle);
        return done;
    }

    // 片段/HTML 模式
    const fill = (html) => {
        if (loadTimer) clearTimeout(loadTimer);
        setTimeout(
            () => {
                hideLoading(body);
                body.classList.remove("min-h-32");
            },
            Math.max(0, (opts.minLoading ?? 300) - (Date.now() - loadingShownAt))
        );
        body.querySelector("[data-modal-load-error]")?.remove();
        body.innerHTML = html;
        // 全局初始化出口：preline autoInit + form.bind + declare（注入后必须重新 autoInit）
        window.Admin?.init && window.Admin.init(body);
        opts.onLoaded && opts.onLoaded(el, handle);
    };

    if (opts.html) {
        // html 片段模式同样支持 size/width（骨架默认 32rem）
        if (opts.size || opts.width) card.style.maxWidth = SIZE_MAX_WIDTH[opts.size] || opts.width;
        fill(opts.html);
    }

    // footer 注入
    if (opts.footer) {
        const footer = document.createElement("div");
        footer.className = "flex justify-end gap-2 border-t border-line px-5 py-3.5";
        footer.innerHTML = `
      <button type="button" data-cancel class="la-btn-default">${escapeHtml(opts.footer.cancelText || __("common.ui.cancel"))}</button>
      <button type="button" data-modal-confirm class="la-btn-primary">${escapeHtml(opts.footer.confirmText || __("common.ui.confirm"))}</button>`;
        card.appendChild(footer);
        footer.querySelector("[data-cancel]")?.addEventListener("click", () => close(el));
        footer.querySelector("[data-modal-confirm]")?.addEventListener("click", () => {
            const form = body.querySelector("form");
            const submit = window.Admin?.libs?.dataForm?.submit;
            if (form && submit) {
                /* ⚠️ data-form 的 submit 不抛异常（失败自己渲染字段红字 + toast）→ 必须按 res.ok 判成败，
                   否则校验失败也会把弹窗关掉。 */
                submit(form).then((res) => {
                    if (!res?.ok) return; // 失败 → 红字已在表单里，弹窗保持打开
                    el.dataset.laResult = "success";
                    el.dataset.laData = JSON.stringify(res?.data ?? null);
                    opts.onSuccess && opts.onSuccess(res?.data, el);
                    close(el, "success");
                });
            } else {
                opts.footer.onConfirm && opts.footer.onConfirm(el);
                el.dataset.laResult = "success";
                close(el, "success");
            }
        });
    }

    const instance = new window.HSOverlay(el, { hiddenClass: "hidden", isClosePrev: false });
    instance.open();
    if (opts.startMaximized && maximizable) setMaximized(card, true);
    return done;
}

/** 关闭栈顶或指定 overlay */
export function close(target, result = "closed") {
    const el = typeof target === "string" ? document.querySelector(target) : target;
    const overlay = el || stack[stack.length - 1]?.el;
    if (!overlay) return;
    if (result === "success") overlay.dataset.laResult = "success";
    const HSOverlay = window.HSOverlay;
    if (HSOverlay) HSOverlay.close(overlay);
    else overlay.classList.remove("opened");
}

/** 关闭全部 */
export function closeAll() {
    stack.slice().forEach((h) => close(h.el));
}

// ESC 关闭栈顶弹窗（preline 对动态创建的 overlay 不接管 Esc；最大化状态下与 layer 一致直接关）
document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    const top = stack[stack.length - 1];
    if (top && top.el.classList.contains("opened")) close(top.el);
});

// ★ 子页的 toast 在 iframe 里 → 弹窗一关就没了 → 成功提示改由宿主弹（子页把 message 传上来）；★ 同一个弹窗只处理第一条 close 消息（handle 上打标记），避免「关两次 + 刷两次表」
function handleModalClose(payload) {
    const top = stack[stack.length - 1];
    if (!top) return;
    // 去重：同一个弹窗只认第一条 close 消息
    if (top._patCloseHandled) return;
    top._patCloseHandled = true;

    top.el.dataset.laData = JSON.stringify(payload);
    // 成功提示由宿主弹（子页的 toast 会随 iframe 一起被销毁）；⚠️ duration 5000 —— 与子页原来的 toast 时长一致（默认 3000 太短，用户来不及看）
    if (payload.message) window.Admin?.notify?.success?.(payload.message, { duration: 5000 });
    // 「提交成功 → 刷新父表格」链路：宿主广播（父页的 crud-table 监听它 → 重拉数据）；⚠️ 整页刷新（reload）优先于表格刷新 —— 整页刷新会把表格重新渲染一遍，两者都做 = 表格端点被请求两次
    if (payload.refresh !== false && !payload.reload) {
        document.dispatchEvent(new CustomEvent(EVT.TABLE_REFRESH));
    }
    close(top.el, payload.result || "closed");
}

onMessage((type, payload) => {
    if (type === MSG.MODAL_CLOSE) {
        handleModalClose(payload || {});
    }
});

// 壳换肤（theme.js emit 的 pat:theme-local）→ 转发给所有弹窗 iframe
window.addEventListener(EVT.THEME_LOCAL, () => {
    stack.forEach((h) => {
        const iframe = h.el.querySelector?.("[data-hs-iframe-body] iframe");
        if (iframe) syncTheme(iframe);
    });
});
