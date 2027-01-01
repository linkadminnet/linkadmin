/**
 * admin/shell/tabs.js · Admin.tabs —— 多 iframe 池 keep-alive（每 Tab 一个常驻 iframe，切换不销毁 → 表单/滚动状态保留）
 */
import { escapeHtml, icon, normalizeHref, uid } from "../../shared/core/util.js";
import { store } from "../../shared/core/store.js";
import { MSG, EVT, onMessage, post } from "../../shared/core/protocol.js";
import { __ } from "../../shared/core/i18n.js";

const SESSION_KEY = "tab-page-data-v2"; // v2：旧工作区 URL 已失效，换 key 使旧会话不恢复
const ACTIVE_KEY = "tab-active-v2";

let config = { session: true, max: 30, frameMax: 12, index: null, denied: [] };
let tabs = []; // [{id, href, title, icon, pinned, disableClose, lastActiveAt}]
let activeId = null;
let host = null; // { tabBar, framesEl }
let emit = () => {};
let historyReady = false;


export function init(options = {}, hosts = {}, emitFn = () => {}) {
    config = { ...config, ...options };
    host = hosts;
    emit = emitFn;

    bindTabBarEvents();
    bindContextMenu();
    bindFixedClose();
    bindMessageBus();

    // 外观面板切换 tabStyle 时即时重渲染（theme.apply 会派发 pat:theme-local）
    window.addEventListener(EVT.THEME_LOCAL, () => renderTabs());

    const restored = config.session ? restore() : false;
    if (!restored) {
        const idx = config.index;
        if (idx)
            open({ href: idx.href, title: idx.title, id: idx.id, pinned: true, disableClose: true }, { silent: true });
        if (idx?.href && location.hash && location.hash !== `#/t=${idx.id}`) {
            activateFromHash(true);
        }
    } else {
        // ⚠️ 恢复出来的标签里可能**没有首页** —— 上次那个首页菜单现在看不到了（被 restore 按权限丢掉），
        //    而只要还剩别的标签 restore() 就返回 true → 这里必须补上，否则固定首页会永久消失。
        ensureHomeTab();
        activateFromHash(true);
    }

    if (!historyReady) {
        window.addEventListener("popstate", () => activateFromHash(false));
        historyReady = true;
    }
    save();
    emit("tabs:ready");
}

/** 首页标签（`config.index`）= 首个标签：不可关、不显示固定标识、右键只有「刷新 / 关闭其它」 */
function isHome(tab) {
    const idx = config.index;
    if (!tab || !idx?.href) return false;
    return tab.id === idx.id || tab.href === normalizeHref(idx.href);
}

/** 可关闭 = 没固定且没被标记不可关（固定标签取消固定后恢复可关） */
function canClose(tab) {
    return !!tab && !tab.pinned && !tab.disableClose;
}

/** 首页标签必须存在、恒为**首个**且不可关 —— 已有同地址的普通标签时把它提为首页。 */
function ensureHomeTab() {
    const idx = config.index;
    if (!idx?.href) return;
    // ⚠️ **不能激活**（activate: false）—— 激活会顺带 pushState 把 URL hash 改成首页的
    //    → 后面 activateFromHash() 读到的是首页的 hash → 刷新后永远停在首个标签。
    const tab = open(
        { href: idx.href, title: idx.title, id: idx.id, pinned: true, disableClose: true },
        { silent: true, activate: false }
    );
    if (!tab) return;
    // 上个会话遗留的首页（菜单变了 / 权限被收回）现在只是普通标签 → 放开关闭
    tabs.forEach((t) => {
        if (t !== tab && t.disableClose) t.disableClose = false;
    });
    tab.pinned = true;
    tab.disableClose = true;
    const at = tabs.indexOf(tab);
    if (at > 0) {
        tabs.splice(at, 1);
        tabs.unshift(tab);
    }
    renderTabs();
}


/** 打开/激活 Tab（幂等：同 href 或同 id 只激活） */
export function open({ href, title, id, icon: ic, pinned = false, disableClose = false }, opts = {}) {
    href = normalizeHref(href);
    if (!href) return null;
    // 只接受站内路径：normalizeHref 只剥 http(s) 绝对地址，javascript: / data: / 协议相对 // 会原样留着
    // → 塞进 iframe.src 就是在后台域里执行脚本
    if (!href.startsWith("/") || href.startsWith("//")) return null;

    let tab = tabs.find((t) => t.href === href || (id && t.id === id));
    if (!tab) {
        // tab.max LRU：超限关最旧未 pin
        if (tabs.length >= config.max) {
            const evictable = tabs.filter(canClose).sort((a, b) => a.lastActiveAt - b.lastActiveAt)[0];
            if (evictable) close(evictable.id);
        }
        tab = {
            id: id || uid("t_"),
            href,
            title: title || href,
            icon: ic || "",
            pinned,
            disableClose,
            lastActiveAt: Date.now(),
        };
        tabs.push(tab);
    } else {
        Object.assign(tab, { title: title || tab.title, lastActiveAt: Date.now() });
    }

    renderTabs();
    // ⚠️ opts.activate === false → 只把标签放进列表，**不激活**（不换 activeId、不改 URL hash）
    if (opts.activate !== false) activate(tab.id, { silent: opts.silent });
    if (!opts.silent) emit("tab:opened", tab);
    save();
    return tab;
}

export function activate(idOrHref, opts = {}) {
    const tab = find(idOrHref);
    if (!tab) return;
    activeId = tab.id;
    tab.lastActiveAt = Date.now();

    // iframe 池：没有 DOM 就补建
    ensureFrame(tab);

    // display 切换（keep-alive 核心：不销毁不重载）
    host.framesEl.querySelectorAll("[data-tab-frame]").forEach((f) => {
        f.classList.toggle("hidden", f.dataset.tabFrame !== tab.id);
    });

    // frameMax LRU：销毁最久未激活的 iframe DOM
    pruneFrames();

    renderTabs();
    scrollActiveIntoView();

    // 菜单联动 + 面包屑
    emit("tab:activated", tab);

    // hash 路由 —— ⚠️ URL 已经指向该标签时**不重复 push**（否则每次刷新都多压一条同址历史）
    const hash = `#/t=${tab.id}`;
    if (!opts.fromPopstate && location.hash !== hash) {
        history.pushState({ laTab: tab.id }, "", hash);
    }
    save();
}

export function close(id, { force = false } = {}) {
    const idx = tabs.findIndex((t) => t.id === id);
    if (idx === -1) return;
    const tab = tabs[idx];
    if (!force && !canClose(tab)) return;

    destroyFrame(tab);
    tabs.splice(idx, 1);
    emit("tab:closed", tab);

    if (activeId === id) {
        const next = tabs[Math.min(idx, tabs.length - 1)];
        // ⚠️ activate() / open() 内部已经各自 renderTabs() + save() —— 一次关闭只重建一次标签栏。
        if (next) {
            activate(next.id);
            return;
        }
        activeId = null;
        const idxTab = config.index;
        if (idxTab) {
            open({ href: idxTab.href, title: idxTab.title, id: idxTab.id, pinned: true, disableClose: true }, { silent: true });
            return;
        }
    }
    renderTabs();
    save();
}

export function refresh(idOrHref) {
    const tab = idOrHref ? find(idOrHref) : find(activeId);
    if (!tab) return;
    const frame = getFrame(tab.id);
    if (!frame) {
        ensureFrame(tab);
        return;
    }
    try {
        // 同源优先软刷新（保留 shell 注入的全局）
        frame.contentWindow.location.reload();
    } catch (e) {
        frame.src = tab.href; // 跨域降级
    }
}

export function pin(id, state = true) {
    const tab = find(id);
    if (!tab || tab.disableClose || isHome(tab)) return; // 首页不可取消固定
    tab.pinned = state;
    renderTabs();
    save();
}

export function closeOthers(id) {
    tabs.slice().forEach((t) => {
        if (t.id !== id && canClose(t)) close(t.id);
    });
}

export function closeAll() {
    tabs.slice().forEach((t) => {
        if (canClose(t)) close(t.id);
    });
}

export function current() {
    return find(activeId);
}
export function find(idOrHref) {
    if (!idOrHref) return null;
    return tabs.find((t) => t.id === idOrHref) || tabs.find((t) => t.href === normalizeHref(idOrHref)) || null;
}


function ensureFrame(tab) {
    let frame = getFrame(tab.id);
    if (frame) return frame;
    frame = document.createElement("iframe");
    frame.src = tab.href;
    frame.title = tab.title;
    frame.dataset.tabFrame = tab.id;
    // ★ 标签地址快照 —— 壳页自检用：壳页自己被塞进 iframe 时（登录后跳控制台），
    //    靠它跳回「本标签对应的页面」，而不是在里面再套一整个后台。
    frame.dataset.tabHref = tab.href;
    frame.className = "absolute inset-0 h-full w-full border-0 bg-surface";
    host.framesEl.appendChild(frame);
    return frame;
}

function getFrame(id) {
    return host.framesEl.querySelector(`[data-tab-frame="${id}"]`);
}

function destroyFrame(tab) {
    const frame = getFrame(tab.id);
    if (!frame) return;
    try {
        frame.src = "about:blank";
    } catch (e) {
        /* noop */
    }
    frame.remove();
}

/** frameMax 裁剪：销毁最久未激活、未 pin、非激活的 iframe DOM（Tab 保留，下次激活时重建） */
function pruneFrames() {
    const frames = host.framesEl.querySelectorAll("[data-tab-frame]");
    if (frames.length <= config.frameMax) return;
    const victims = tabs
        .filter((t) => canClose(t) && t.id !== activeId && getFrame(t.id))
        .sort((a, b) => a.lastActiveAt - b.lastActiveAt)
        .slice(0, frames.length - config.frameMax);
    victims.forEach((t) => {
        destroyFrame(t);
    });
    emit("tabs:overflow", victims);
}


/** tab 栏右端固定动作区：溢出"更多"下拉 + 关闭标签钮（当前 / 其他 / 全部） */
function bindFixedClose() {
    const btn = document.getElementById("la-tabbar-more");
    const menu = document.getElementById("la-tabbar-menu");
    if (!btn || !menu) return;
    btn.addEventListener("click", (e) => {
        e.stopPropagation();
        // 当前标签不可关（首页 / 已固定）→ 不显示「关闭当前」
        menu.querySelector('[data-tab-act="close-current"]')?.classList.toggle("hidden", !canClose(current()));
        menu.classList.toggle("hidden");
    });
    document.addEventListener("click", (e) => {
        if (!menu.classList.contains("hidden") && !menu.contains(e.target) && e.target !== btn) {
            menu.classList.add("hidden");
        }
    });
    menu.addEventListener("click", (e) => {
        const act = e.target.closest("[data-tab-act]")?.dataset.tabAct;
        if (!act) return;
        menu.classList.add("hidden");
        const cur = current();
        if (act === "close-current" && cur && !cur.disableClose) close(cur.id);
        if (act === "close-others" && cur) closeOthers(cur.id);
        if (act === "close-all") closeAll();
    });

    // 溢出"更多"下拉：tab 挤不下时出现，只列出被滚出可视区的标签
    const moreBtn = document.getElementById("la-tabbar-overflow");
    const moreMenu = document.getElementById("la-tabbar-overflow-menu");
    if (!moreBtn || !moreMenu) return;

    // ⚠️ 读 scrollWidth / clientWidth 会强制同步布局 → 每次标签栏重建（MO）与 resize 都触发一次；
    //    用 rAF 合并成一帧一次（MO 一次重建可能连着触发多条记录）。
    let overflowRaf = 0;
    const checkOverflow = () => {
        if (overflowRaf) return;
        overflowRaf = requestAnimationFrame(() => {
            overflowRaf = 0;
            const over = host.tabBar.scrollWidth > host.tabBar.clientWidth + 1;
            moreBtn.classList.toggle("hidden", !over);
            moreBtn.classList.toggle("flex", over);
            if (!over) moreMenu.classList.add("hidden");
        });
    };
    new MutationObserver(checkOverflow).observe(host.tabBar, { childList: true });
    // 滚动只在「更多」下拉开着时重算，且同样按帧合并（原来每个 scroll 事件都重建一次菜单）
    let moreRaf = 0;
    host.tabBar.addEventListener(
        "scroll",
        () => {
            if (moreMenu.classList.contains("hidden") || moreRaf) return;
            moreRaf = requestAnimationFrame(() => {
                moreRaf = 0;
                buildMoreMenu();
            });
        },
        { passive: true }
    );
    window.addEventListener("resize", checkOverflow);

    /** 当前被滚出可视区的标签（按滚动位置实时计算）—— 一次 querySelectorAll + 单次遍历 */
    const hiddenTabs = () => {
        const navRect = host.tabBar.getBoundingClientRect();
        const rects = new Map();
        host.tabBar.querySelectorAll("[data-tab]").forEach((el) => rects.set(el.dataset.tab, el.getBoundingClientRect()));
        return tabs.filter((t) => {
            const r = rects.get(t.id);
            return !!r && (r.left < navRect.left - 1 || r.right > navRect.right + 1);
        });
    };

    const buildMoreMenu = () => {
        const cur = current();
        const hidden = hiddenTabs();
        moreMenu.innerHTML = hidden.length
            ? hidden
                  .map(
                      (t) => `
          <div class="group flex items-center gap-1 px-1.5 py-0.5">
            <button type="button" data-more-open="${escapeHtml(t.id)}" class="flex-1 truncate rounded px-2 py-1.5 text-left text-xs ${t.id === cur?.id ? "bg-primary-soft font-medium text-primary" : "text-muted transition hover:bg-surface-2 hover:text-fg"}">${escapeHtml(t.title)}</button>
            ${canClose(t) ? `<button type="button" data-more-close="${escapeHtml(t.id)}" class="rounded p-1 text-faint/60 transition hover:bg-line hover:text-fg" title="${__("common.addon.close")}">${icon("ti-x", "h-2.5 w-2.5")}</button>` : ""}
          </div>`
                  )
                  .join("")
            : `<p class="px-3 py-2 text-xs text-faint">${__("admin.addon.no_hidden_tabs")}</p>`;
    };

    moreBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        if (moreMenu.classList.contains("hidden")) buildMoreMenu();
        moreMenu.classList.toggle("hidden");
    });
    document.addEventListener("click", (e) => {
        if (!moreMenu.classList.contains("hidden") && !moreMenu.contains(e.target) && e.target !== moreBtn) {
            moreMenu.classList.add("hidden");
        }
    });
    moreMenu.addEventListener("click", (e) => {
        const open = e.target.closest("[data-more-open]");
        if (open) {
            moreMenu.classList.add("hidden");
            activate(open.dataset.moreOpen);
            return;
        }
        const del = e.target.closest("[data-more-close]");
        if (del) {
            close(del.dataset.moreClose);
            moreMenu.classList.add("hidden");
        }
    });
}

function renderTabs() {
    const bar = host.tabBar;
    // 双样式：rect 经典方形（**默认**，html[data-tab-style="rect"]）/ card 圆角卡片（外观面板勾「圆形标签」切换）
    // ⚠️ 这里的 class 是运行时拼出来的 → 新增类名后必须 `npm run build` 并提交产物 admin-<hash>.css；icon() 字形来自字体**子集**，不在子集里 → 静默空白
    const rect = document.documentElement.dataset.tabStyle === "rect";
    bar.innerHTML = tabs
        .map((t) => {
            const active = t.id === activeId;
            const base = rect
                ? "group flex h-full shrink-0 items-center gap-1.5 border-r border-line px-4 text-sm transition cursor-pointer select-none"
                : "group flex h-8 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm transition cursor-pointer select-none";
            const cls = rect
                ? active
                    ? `${base} bg-surface font-medium text-fg shadow-[inset_0_2px_0_var(--la-primary)]`
                    : `${base} bg-transparent text-muted hover:bg-surface hover:text-fg`
                : active
                  ? `${base} border-primary/30 bg-primary-soft font-medium text-primary`
                  : `${base} border-line bg-surface text-muted hover:bg-surface-2 hover:text-fg`;
            // 固定标签（含首页）不显示关闭钮 —— 取消固定后再显示；首页连固定标识也不显示
            // ⚠️ `t.id` **必须转义**（2026-12-26 安全审计 P2-3）—— 这段整块进 `innerHTML`，
            //   id 里带一个 `"` 就能截断属性 → 注入 `onmouseover=…`（DOM XSS）。
            //   当前 id 的来源都是安全字符（`item-<数字>` / `group-<数字>` / `uid("t_")`），
            //   但这属于「碰巧安全」—— 一旦 id 来源变字符串就是即时漏洞。
            const tid = escapeHtml(t.id);
            const closeBtn = canClose(t)
                ? `<span data-tab-close="${tid}" role="button" class="rounded p-0.5 ${active ? "text-primary/50 hover:bg-primary/10 hover:text-primary" : "text-faint/60 hover:bg-line hover:text-fg"}" title="${__("common.addon.close")}">
            ${icon("ti-x", "h-2.5 w-2.5")}</span>`
                : "";
            const pinIcon = t.pinned && !isHome(t) ? icon("ti-pin", "h-3 w-3 text-primary") : "";
            return `<a href="#/t=${tid}" data-tab="${tid}" class="${cls}" title="${escapeHtml(t.title)}">
        ${pinIcon}${escapeHtml(t.title)}${closeBtn}
      </a>`;
        })
        .join("");
}

function scrollActiveIntoView() {
    const el = host.tabBar.querySelector(`[data-tab="${activeId}"]`);
    el?.scrollIntoView({ behavior: "smooth", inline: "nearest", block: "nearest" });
}

function activateFromHash(initial) {
    const m = location.hash.match(/^#\/t=(.+)$/);
    if (m && find(m[1])) activate(m[1], { fromPopstate: !initial, initial });
    else if (activeId) activate(activeId, { fromPopstate: !initial, initial });
}


function bindTabBarEvents() {
    const bar = host.tabBar;

    bar.addEventListener("click", (e) => {
        const closeBtn = e.target.closest("[data-tab-close]");
        if (closeBtn) {
            e.preventDefault();
            e.stopPropagation();
            close(closeBtn.dataset.tabClose);
            return;
        }
        const tabEl = e.target.closest("[data-tab]");
        if (tabEl) {
            e.preventDefault();
            activate(tabEl.dataset.tab);
        }
    });

    // 中键关闭（⚠️ 判据是 e.button === 1；e.buttons 是按位掩码，中键 = 4，写 !== 1 会让中键永远提前 return）
    bar.addEventListener("mousedown", (e) => {
        if (e.button !== 1) return;
        const tabEl = e.target.closest("[data-tab]");
        if (tabEl) {
            e.preventDefault();
            close(tabEl.dataset.tab);
        }
    });
    // 中键点 <a href="#/t=…"> 默认会被浏览器当成「新标签页打开」→ 把整个壳再开一份，必须拦掉
    bar.addEventListener("auxclick", (e) => {
        if (e.button === 1 && e.target.closest("[data-tab]")) e.preventDefault();
    });

    // 双击刷新
    bar.addEventListener("dblclick", (e) => {
        const tabEl = e.target.closest("[data-tab]");
        if (tabEl) refresh(tabEl.dataset.tab);
    });

    // 滚轮横滚
    bar.addEventListener(
        "wheel",
        (e) => {
            if (Math.abs(e.deltaY) > Math.abs(e.deltaX)) {
                e.preventDefault();
                bar.scrollLeft += e.deltaY;
            }
        },
        { passive: false }
    );
}

function bindContextMenu() {
    // 动态创建一次右键菜单 DOM
    let menuEl = document.getElementById("la-tab-contextmenu");
    if (!menuEl) {
        menuEl = document.createElement("div");
        menuEl.id = "la-tab-contextmenu";
        menuEl.className = "fixed z-[70] hidden w-40 rounded-lg border border-line bg-surface py-1 shadow-card-lg";
        const items = [
            ["refresh", "ti-refresh", __("admin.addon.refresh")],
            ["pin", "ti-pin", __("admin.addon.pin")], // 文案随目标标签的固定状态改写（见 contextmenu 监听里那段）
            ["close", "ti-x", __("admin.addon.close_current")],
            ["close-others", "ti-filter", __("admin.addon.close_others")],
            ["close-all", "ti-trash", __("admin.addon.close_all")],
        ];
        menuEl.innerHTML = items
            .map(
                ([act, ic, label]) =>
                    `<button type="button" data-ctx="${act}" class="flex w-full items-center gap-2 px-3 py-2 text-xs text-fg transition hover:bg-surface-2">${icon(ic)}<span data-ctx-label="${act}">${label}</span></button>`
            )
            .join("");
        document.body.appendChild(menuEl);

        menuEl.addEventListener("click", (e) => {
            const act = e.target.closest("[data-ctx]")?.dataset.ctx;
            const tabId = menuEl.dataset.laTarget;
            menuEl.classList.add("hidden");
            if (!act || !tabId) return;
            if (act === "refresh") refresh(tabId);
            if (act === "pin") {
                const t = find(tabId);
                pin(tabId, !t?.pinned);
            }
            if (act === "close") close(tabId);
            if (act === "close-others") closeOthers(tabId);
            if (act === "close-all") closeAll();
        });
        document.addEventListener("click", () => menuEl.classList.add("hidden"));
    }

    host.tabBar.addEventListener("contextmenu", (e) => {
        const tabEl = e.target.closest("[data-tab]");
        if (!tabEl) return;
        e.preventDefault();
        const tabId = tabEl.dataset.tab;
        menuEl.dataset.laTarget = tabId;
        const tab = find(tabId);
        // 固定动作的文案跟着目标标签的状态走：没固定 → 「固定」，已固定 → 「取消固定」
        const pinLabel = menuEl.querySelector('[data-ctx-label="pin"]');
        if (pinLabel) pinLabel.textContent = tab?.pinned ? __("admin.addon.unpin") : __("admin.addon.pin");
        // 首页只有「刷新 / 关闭其它」；已固定的标签不显示「关闭」（取消固定后再显示）
        menuEl.querySelectorAll("[data-ctx]").forEach((item) => {
            const act = item.dataset.ctx;
            const show = isHome(tab) ? act === "refresh" || act === "close-others" : act !== "close" || canClose(tab);
            item.classList.toggle("hidden", !show);
        });
        menuEl.classList.remove("hidden");
        const x = Math.min(e.clientX, window.innerWidth - 170);
        const y = Math.min(e.clientY, window.innerHeight - 200);
        menuEl.style.left = `${x}px`;
        menuEl.style.top = `${y}px`;
    });
}


function bindMessageBus() {
    onMessage((type, payload, event) => {
        const msg = event.data;
        const tab = tabs.find((t) => t.href === normalizeHref(msg.from)) || find(activeId);

        switch (type) {
            case MSG.TABLE_REFRESH:
                // 弹窗里保存成功 → 宿主派发 → 转播给当前 tab 的表格（crud-table 监听同名消息重拉）
                if (tab) {
                    post(getFrame(tab.id)?.contentWindow, MSG.TABLE_REFRESH);
                }
                break;
            case MSG.REFRESH:
                // payload.mode === 'table' → 只广播表格刷新（不重载 iframe）；默认整页刷新
                if (payload?.mode === "table" && tab) {
                    post(getFrame(tab.id)?.contentWindow, MSG.TABLE_REFRESH);
                } else {
                    refresh(tab?.id);
                }
                break;
            case MSG.CLOSE:
                tab && close(tab.id, { force: true });
                break;
            case MSG.HIGHLIGHT:
                emit("menu:highlight", payload?.href);
                break;
            // 启停插件 → 菜单变 → 子页通知外壳重拉（侧栏 + 顶部 Ctrl+K 菜单搜索）
            case MSG.MENU_REFRESH:
                emit("menu:refresh", payload);
                break;
            case MSG.OPEN:
                open(payload || {});
                break;
            case MSG.THEME:
                emit("theme:apply", payload);
                break;
            default:
                break;
        }
    });
}

/** 向指定/全部存活 iframe 广播 */
export function broadcast(type, payload) {
    // ⚠️ init() 之前 host 是 null —— 壳的启动顺序是「先还原主题（会立刻广播一次
    //    pat:theme）→ 再 init tab 系统」→ 不加这个守卫会炸（Cannot read properties of null）。
    if (!host || !host.framesEl) return;
    host.framesEl.querySelectorAll("[data-tab-frame]").forEach((frame) => {
        post(frame.contentWindow, type, payload);
    });
}


function save() {
    if (!config.session) return;
    store.session.set(
        SESSION_KEY,
        tabs.map((t) => ({
            id: t.id,
            href: t.href,
            title: t.title,
            icon: t.icon,
            pinned: t.pinned,
            disableClose: t.disableClose,
        }))
    );
    store.session.set(ACTIVE_KEY, activeId);
}

function restore() {
    const saved = store.session.get(SESSION_KEY, []);
    const savedActive = store.session.get(ACTIVE_KEY);
    if (!Array.isArray(saved) || !saved.length) return false;
    // ⚠️ 标签存在 sessionStorage 里，跨账号 / 跨权限变更都还在 → 按当前账号**看不到的菜单**过滤，
    //    否则上一个账号（或权限被收回前）留下的「控制台」标签会被原样恢复（服务端 /admin/config 的 tab.denied）。
    const denied = new Set((config.denied || []).map((h) => normalizeHref(h)));
    const kept = saved.filter((t) => !denied.has(normalizeHref(t.href)));
    if (!kept.length) return false; // 一个都不剩 → 当作没恢复，走「打开首页标签」
    tabs = kept.map((t) => ({ ...t, lastActiveAt: Date.now() }));
    // ⚠️ 下面 target 一定存在（kept 非空）→ 那里的 renderTabs() 已经覆盖整条标签栏，这里不必先重建一次。
    const target = find(savedActive) || tabs[0];
    if (target) {
        ensureFrame(target);
        activeId = target.id;
        target.lastActiveAt = Date.now();
        host.framesEl.querySelectorAll("[data-tab-frame]").forEach((f) => {
            f.classList.toggle("hidden", f.dataset.tabFrame !== target.id);
        });
        renderTabs();
        emit("tab:activated", target);
        emit("tab:restored");
    }
    return true;
}

const tabsApi = {
    init,
    open,
    activate,
    close,
    refresh,
    pin,
    closeOthers,
    closeAll,
    current,
    find,
    broadcast,
};
export default tabsApi;
