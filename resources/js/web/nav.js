/*!
 * web/nav.js —— web 端顶栏交互：用户菜单下拉（hover 展开 / 焦点可达 / Esc 关闭）+ 手机汉堡菜单开合
 * ⚠️ 原是 nav.blade.php 的内联脚本 → 挪进 Vite 包走构建产物（内联脚本每页重下一遍），插件自有 layout 也能复用。
 */

/** 鼠标移出后延迟关闭的毫秒数 —— 从按钮移到面板时不跨出容器 → 定时器被取消 → 面板保持展开。 */
const CLOSE_DELAY = 180;

/**
 * 绑定用户菜单下拉。
 * ⚠️ 未登录时顶栏没有用户菜单 → 元素取不到就直接返回（不报错、不绑监听）。
 */
export function bindUserMenu() {
    const root = document.getElementById("user-menu");
    const btn = document.getElementById("user-menu-button");
    const menu = document.getElementById("user-menu-dropdown");
    if (!root || !btn || !menu) return;

    // ⚠️ 标记打在元素上（不是模块变量）—— vite HMR 重新求值模块时不会重复绑监听器
    if (root.dataset.userMenuBound === "1") return;
    root.dataset.userMenuBound = "1";

    let closeTimer = null;

    function open() {
        if (closeTimer) {
            clearTimeout(closeTimer);
            closeTimer = null;
        }
        menu.classList.remove("hidden", "opacity-0");
        // 下一帧再加 opacity-100，保证 opacity-0 → opacity-100 有过渡
        requestAnimationFrame(() => menu.classList.add("opacity-100"));
        btn.setAttribute("aria-expanded", "true");
    }

    function close() {
        menu.classList.add("opacity-0");
        btn.setAttribute("aria-expanded", "false");
        menu.classList.remove("opacity-100");
        menu.classList.add("hidden");
    }

    function closeLater() {
        if (closeTimer) clearTimeout(closeTimer);
        closeTimer = setTimeout(() => {
            closeTimer = null;
            close();
        }, CLOSE_DELAY);
    }

    // 容器整体（按钮 + 面板）绑事件 —— 从按钮移到面板不跨出 root，不会触发 closeLater
    root.addEventListener("mouseenter", open);
    root.addEventListener("mouseleave", closeLater);

    // 键盘可达：focus 进容器也打开，Esc 关闭
    root.addEventListener("focusin", open);
    root.addEventListener("focusout", (e) => {
        if (!root.contains(e.relatedTarget)) close();
    });
    root.addEventListener("keydown", (e) => {
        if (e.key === "Escape") close();
    });

    // 点击页面别处仍关闭（hover 之外的兜底，例如点完登录/注册跳转前）
    document.addEventListener("click", (e) => {
        if (!root.contains(e.target)) close();
    });
}

/**
 * 绑定手机汉堡菜单（开合 + aria-expanded + 图标切换）。
 * ⚠️ 简化 header（登录 / 注册 / 找回密码页）没有这个按钮 → 元素取不到就直接返回。
 */
export function bindMobileMenu() {
    const btn = document.getElementById("mobile-menu-button");
    const menu = document.getElementById("mobile-menu");
    if (!btn || !menu) return;

    if (btn.dataset.mobileMenuBound === "1") return;
    btn.dataset.mobileMenuBound = "1";

    btn.addEventListener("click", () => {
        const open = menu.classList.toggle("hidden") === false;
        btn.setAttribute("aria-expanded", open ? "true" : "false");
        btn.querySelectorAll("[data-menu-icon]").forEach((icon) => {
            icon.classList.toggle("hidden", icon.dataset.menuIcon !== (open ? "close" : "open"));
        });
    });
}
