/**
 * admin/shell/menu.js · Admin.menu —— 菜单 provider / 3 级渲染 / 折叠 / 搜索 / 面包屑 / 联动
 * - openType 分派：_component → tabs.open；_blank/_iframe → window.open；_layer → Admin.modal
 */
import { icon, escapeHtml, normalizeHref } from "../../shared/core/util.js";


let items = [];
let config = {};
let onSelect = null;
/** 折叠态下点分组 → 请求外壳展开侧栏（子菜单在折叠态被 CSS 收起，点不开） */
let onExpandRequest = null;
let containerEl = null;
let breadcrumbEl = null;
let collapsed = false;
/** 当前 active 的叶子（select 只清它，不全量扫） */
let activeEl = null;

/** 加载菜单数据（URL provider / 内联数组） */
export async function load(menuConfig = {}) {
    config = { ...config, ...menuConfig };
    if (Array.isArray(config.data)) {
        items = config.data;
    } else if (typeof config.data === "string" && config.data) {
        const res = await fetch(config.data, { headers: { Accept: "application/json" } });
        const json = await res.json();
        // ⚠️ 统一信封：菜单数组在 json.data 里
        items = Array.isArray(json) ? json : (Array.isArray(json?.data) ? json.data : (json?.menus || []));
    } else {
        items = [];
    }
    return items;
}

/** 渲染 3 级菜单树到容器 */
export function render(container) {
    containerEl = container;
    container.innerHTML = "";
    activeEl = null; // 整棵树重建 → 上一条 active 已随节点一起没了
    const ul = document.createElement("ul");
    ul.className = "flex flex-col gap-0.5 px-2 pb-4";
    items.forEach((item) => ul.appendChild(renderItem(item, 1)));
    container.appendChild(ul);
    syncTitles();
}

/** 折叠态只剩图标 → 补原生 title 悬停提示；展开态摘掉（文字就在眼前，tooltip 多余） */
function syncTitles() {
    if (!containerEl) return;
    containerEl.querySelectorAll("[data-menu-title]").forEach((el) => {
        if (collapsed && el.dataset.menuTitle) el.title = el.dataset.menuTitle;
        else el.removeAttribute("title");
    });
}

function renderItem(item, level) {
    const li = document.createElement("li");

    if (item.type === 0 && item.children?.length) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.dataset.menuToggle = "";
        btn.className =
            "la-menu-item flex w-full items-center gap-2.5 rounded px-3 py-3 text-sm font-medium transition";
        btn.dataset.menuTitle = item.title || "";
        btn.innerHTML = `
      ${item.menu_icon ? icon(item.menu_icon) : ""}
      <span data-menu-label class="flex-1 truncate text-left">${escapeHtml(item.title)}</span>
      <i data-menu-chevron class="ti ti-chevron-down la-menu-chevron text-sm transition-transform"></i>`;
        li.appendChild(btn);

        const panel = document.createElement("ul");
        panel.dataset.menuPanel = "";
        panel.className = `${level === 1 ? "ml-4" : "ml-3"} hidden space-y-0.5 border-l py-1 pl-2`;
        item.children.forEach((child) => panel.appendChild(renderItem(child, level + 1)));
        li.appendChild(panel);

        btn.addEventListener("click", () => togglePanel(btn, panel));
        return li;
    }

    const a = document.createElement("a");
    a.href = item.href || "#";
    a.dataset.menuId = item.id;
    if (item.href) a.dataset.menuHref = item.href;
    // ⚠️ 归一化后的 href 只算一次（select 时直接比，菜单多时不每次 new URL）
    a.dataset.menuKey = normalizeHref(item.href);
    a.className =
        "la-menu-item relative flex items-center gap-2.5 rounded px-3 py-3 text-sm transition";
    a.dataset.menuTitle = item.title || "";
    a.innerHTML = `
    <span data-page-bar class="absolute left-0 top-1/2 hidden h-5 w-0.5 -translate-y-1/2 rounded-full bg-primary"></span>
    ${item.menu_icon ? icon(item.menu_icon) : ""}
    <span data-menu-label class="flex-1 truncate">${escapeHtml(item.title)}</span>
    ${item.badge ? `<span class="rounded-full bg-red-500 px-1.5 py-0.5 text-[10px] font-semibold text-white">${escapeHtml(item.badge.text || "")}</span>` : ""}`;
    a.addEventListener("click", (e) => {
        e.preventDefault();
        dispatch(item, a);
    });
    li.appendChild(a);
    return li;
}

function togglePanel(btn, panel) {
    const chev = btn.querySelector("[data-menu-chevron]");
    // 折叠态下 [data-menu-panel] 被 admin.css 的 display:none !important 收起，切 hidden 类压不过它
    // → 先请外壳展开侧栏，并**强制展开**该分组（不能走 toggle：折叠前就开着的分组会被反而关掉）
    if (collapsed) {
        onExpandRequest?.();
        panel.classList.remove("hidden");
        chev?.classList.add("rotate-180");
        return;
    }
    const collapsedNow = panel.classList.toggle("hidden");
    chev?.classList.toggle("rotate-180", !collapsedNow);
}

/** 叶子点击分派（openType） */
function dispatch(item, el) {
    const openType = item.openType || "_component";
    if (openType === "_blank" || openType === "_iframe") {
        // 菜单地址来自规则表（管理员可编辑）→ 只放行 http(s) 与站内路径，挡住 javascript: 等伪协议
        if (/^https?:\/\//i.test(item.href) || (item.href.startsWith("/") && !item.href.startsWith("//"))) {
            window.open(item.href, "_blank");
        }
        return;
    }
    if (openType === "_layer") {
        window.Admin?.modal?.open({ url: item.href, title: item.title, size: item.modalSize || "lg" });
        return;
    }
    onSelect && onSelect(item, el);
}

/** 反向高亮：按 id 或 href 找叶子，展开祖先链 + 激活样式 + 面包屑 */
export function select(idOrHref) {
    if (!containerEl) return;
    const links = Array.from(containerEl.querySelectorAll("a[data-menu-id]"));
    // ⚠️ 两边都要 normalizeHref：菜单 href 来自后端 route() 的**绝对地址**
    //    （http://host/admin/dashboard），tab 系统存的是**路径** → 直接比较永不相等。
    //    菜单侧的归一化结果在 render() 时已缓存进 dataset.menuKey。
    const key = normalizeHref(idOrHref);
    let target = null;
    for (const a of links) {
        // ⚠️ href 比较要判非空：normalizeHref(undefined) === '' → 空 key 会误命中第一个无 href 的叶子
        if (a.dataset.menuId === idOrHref) {
            target = a;
            break;
        }
        if (key && a.dataset.menuKey === key) {
            target = a;
            break;
        }
    }
    // 兜底：按 href 前缀匹配（子路由高亮父菜单）—— ⚠️ 边界要卡 '/' / '?'，否则 /admin/users 命中 /admin/user
    if (!target && key) {
        target = links.find((a) => {
            const h = a.dataset.menuKey;
            if (!h || !key.startsWith(h)) return false;
            const rest = key.slice(h.length);
            return rest === "" || rest.startsWith("/") || rest.startsWith("?") || rest.startsWith("#");
        });
    }

    // 只清上一条 active（原先把全部叶子扫一遍摘 class）
    if (activeEl) {
        activeEl.classList.remove("is-active");
        activeEl.querySelector("[data-page-bar]")?.classList.add("hidden");
        activeEl = null;
    }

    if (!target) {
        breadcrumbEl && (breadcrumbEl.innerHTML = "");
        return;
    }

    target.classList.add("is-active");
    target.querySelector("[data-page-bar]")?.classList.remove("hidden");
    activeEl = target;

    // 展开祖先链（closest 自匹配陷阱：从 parentElement 起步）
    let node = target.parentElement;
    const path = [target.querySelector("[data-menu-label]")?.textContent?.trim() || ""];
    while (node) {
        const panel = node.closest("ul[data-menu-panel]");
        if (!panel) break;
        panel.classList.remove("hidden");
        const btn = panel.parentElement.querySelector(":scope > [data-menu-toggle]");
        if (btn) {
            btn.querySelector("[data-menu-chevron]")?.classList.add("rotate-180");
        }
        const groupLabel = btn?.querySelector("[data-menu-label]")?.textContent?.trim();
        if (groupLabel) path.unshift(groupLabel);
        node = panel.parentElement;
    }

    if (breadcrumbEl) {
        breadcrumbEl.innerHTML = path
            .map((seg) => `<span class="text-muted">${escapeHtml(seg)}</span>`)
            .join(
                '<svg class="h-3 w-3 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5"/></svg>'
            );
    }
}

/** 侧栏折叠（桌面图标态）/展开；移动端由 layout.js 处理抽屉 */
export function collapse(state) {
    collapsed = state ?? !collapsed;
    document.getElementById("la-sidebar")?.setAttribute("data-sidebar-collapsed", collapsed ? "1" : "0");
    syncTitles();
    return collapsed;
}

export function setOnExpandRequest(fn) {
    onExpandRequest = fn;
}

export function isCollapsed() {
    return collapsed;
}

/** 关键字搜索（标题平铺索引）→ 命中叶子数组 */
export function search(kw) {
    const out = [];
    const walk = (nodes, path) => {
        nodes.forEach((n) => {
            const p = [...path, n.title];
            if (n.type === 1 && (!kw || p.join(" / ").toLowerCase().includes(String(kw).toLowerCase()))) {
                out.push({
                    id: n.id,
                    title: n.title,
                    path: p.join(" / "),
                    icon: n.menu_icon,
                    href: n.href,
                    openType: n.openType,
                });
            }
            n.children?.length && walk(n.children, p);
        });
    };
    walk(items, []);
    return out;
}

export function setOnSelect(fn) {
    onSelect = fn;
}
export function setBreadcrumb(el) {
    breadcrumbEl = el;
}
export function getItems() {
    return items;
}
