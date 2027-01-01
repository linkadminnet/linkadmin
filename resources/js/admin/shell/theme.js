/**
 * admin/shell/theme.js · Admin.theme —— 色板 / 暗色 / 布局开关 + 设置面板
 * 持久化：localStorage 'pat:theme'；色板 → <html data-theme=...>；暗色 → <html class="dark">
 */
import { store } from "../../shared/core/store.js";
import { EVT } from "../../shared/core/protocol.js";
import { icon, escapeHtml } from "../../shared/core/util.js";
import { __ } from "../../shared/core/i18n.js";

const KEY = "theme";
/* tabStyle: 'rect' 经典方形（**默认**） | 'card' 圆形标签（外观面板切换） */
/* sidebarStyle: 'dark' 深色侧栏（**默认**） | 'light' 浅色侧栏 */
/* mode: 'light' | 'dark' | 'auto' 跟随系统（prefers-color-scheme，实时监听） */

let config = { defaultColor: "blue", defaultDark: false, allowCustom: true, colors: [] };
let onChange = () => {};

function systemDark() {
    return !!window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches;
}

/* mode=auto 时 dark 由系统实时决定，其余值原样透出（dark 一并解析，供广播/子页直接用） */
function resolve(pref) {
    return pref.mode === "auto" ? { ...pref, dark: systemDark() } : pref;
}

function defaults() {
    return {
        color: config.defaultColor || "blue",
        mode: "light",
        dark: !!config.defaultDark,
        sidebarCollapsed: false,
        sidebarStyle: "dark",
        tabStyle: "rect",
    };
}

export function init(themeConfig = {}, onChangeFn = () => {}) {
    config = { ...config, ...themeConfig };
    onChange = onChangeFn;
    const stored = store.local.get(KEY);
    apply(stored ? { ...defaults(), ...stored } : defaults());
}

function apply(pref) {
    const p = resolve(pref);
    store.local.set(KEY, p);
    document.documentElement.dataset.theme = p.color;
    document.documentElement.classList.toggle("dark", !!p.dark);
    document.documentElement.dataset.sidebarStyle = p.sidebarStyle;
    document.documentElement.dataset.tabStyle = p.tabStyle;
    if (p.sidebarCollapsed !== undefined) {
        document.getElementById("la-sidebar")?.setAttribute("data-sidebar-collapsed", p.sidebarCollapsed ? "1" : "0");
    }
    onChange(p);
    emit(p);
}

/* 跟随系统：mode=auto 时系统切换亮暗立即重应用（含广播子页） */
if (window.matchMedia) {
    window.matchMedia("(prefers-color-scheme: dark)").addEventListener("change", () => {
        const p = get();
        p.mode === "auto" && apply(p);
    });
}

function emit(pref) {
    // 广播存活 iframe 同步换肤（子页只改属性不落盘）
    try {
        window.dispatchEvent(new CustomEvent(EVT.THEME_LOCAL, { detail: pref }));
    } catch (e) {
        /* noop */
    }
}

export function get() {
    return store.local.get(KEY) || defaults();
}

export function set(partial) {
    apply({ ...get(), ...partial });
}

export function reset() {
    store.local.remove(KEY);
    apply(defaults());
}

export function colors() {
    return config.colors || [];
}


/** 打开外观设置面板（Admin.modal Drawer —— HSOverlay 自定义变体类在 Tailwind v4 下不生成，drawer 的 transform 同步已在 shared/overlay/modal.js 解决）。
 */
export function openPanel() {
    if (!config.allowCustom) return;
    const A = window.Admin;
    if (!A?.modal) return;

    const pref = () => get();
    const colorDots = colors()
        .map(
            (
                c
            ) => `<button type="button" data-color="${c.id}" title="${escapeHtml(__(c.label || c.id))}"
      class="h-8 w-8 rounded-full border-2 border-transparent transition hover:scale-110"
      style="background:${c.primary}"></button>`
        )
        .join("");

    A.modal.open({
        title: __("admin.addon.appearance_settings"),
        drawer: { placement: "right" },
        html: `
      <div class="space-y-5">
        <div>
          <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-faint">${__("admin.addon.theme_color")}</p>
          <div data-colors class="flex flex-wrap gap-2">${colorDots}</div>
        </div>
        <div>
          <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-faint">${__("admin.addon.mode")}</p>
          <div class="grid grid-cols-3 gap-2" data-mode>
            <button type="button" data-mode-set="light" class="la-btn-default flex-col gap-1.5 py-3! text-xs">${icon("ti-sun")}${__("admin.addon.light")}</button>
            <button type="button" data-mode-set="dark" class="la-btn-default flex-col gap-1.5 py-3! text-xs">${icon("ti-moon")}${__("admin.addon.dark")}</button>
            <button type="button" data-mode-set="auto" class="la-btn-default flex-col gap-1.5 py-3! text-xs">${icon("ti-device-desktop")}${__("admin.addon.auto")}</button>
          </div>
        </div>
        <div class="space-y-2">
          <p class="text-xs font-semibold uppercase tracking-wider text-faint">${__("admin.addon.sidebar")}</p>
          <label class="flex cursor-pointer items-center justify-between rounded border border-line px-3 py-2.5 text-xs text-fg">
            ${__("admin.addon.light_sidebar")}
            <input type="checkbox" data-sidebar-style value="1" class="h-4 w-4 rounded border-line text-primary">
          </label>
          <label class="flex cursor-pointer items-center justify-between rounded border border-line px-3 py-2.5 text-xs text-fg">
            ${__("admin.addon.collapsed_sidebar")}
            <input type="checkbox" data-sidebar-collapsed value="1" class="h-4 w-4 rounded border-line text-primary">
          </label>
        </div>
        <div class="space-y-2">
          <p class="text-xs font-semibold uppercase tracking-wider text-faint">${__("admin.addon.tab_bar")}</p>
          <label class="flex cursor-pointer items-center justify-between rounded border border-line px-3 py-2.5 text-xs text-fg">
            ${__("admin.addon.rounded_tabs")}
            <input type="checkbox" data-tab-style value="1" class="h-4 w-4 rounded border-line text-primary">
          </label>
        </div>
        <button type="button" data-theme-reset class="la-btn-default w-full">${__("admin.addon.restore_defaults")}</button>
      </div>`,
        onLoaded(el) {
            const root = el;

            root.querySelector("[data-colors]").addEventListener("click", (e) => {
                const id = e.target.closest("[data-color]")?.dataset.color;
                id && set({ color: id });
                sync();
            });
            root.querySelector("[data-mode]").addEventListener("click", (e) => {
                const mode = e.target.closest("[data-mode-set]")?.dataset.modeSet;
                if (!mode) return;
                // auto 的 dark 值由 resolve() 按系统实时决定，这里不需带
                set(mode === "auto" ? { mode } : { mode, dark: mode === "dark" });
                sync();
            });
            root.querySelector("[data-sidebar-style]").addEventListener("change", (e) => {
                set({ sidebarStyle: e.target.checked ? "light" : "dark" });
            });
            root.querySelector("[data-sidebar-collapsed]").addEventListener("change", (e) => {
                set({ sidebarCollapsed: e.target.checked });
            });
            root.querySelector("[data-tab-style]").addEventListener("change", (e) => {
                set({ tabStyle: e.target.checked ? "card" : "rect" });
            });
            root.querySelector("[data-theme-reset]").addEventListener("click", () => {
                reset();
                sync();
            });

            function sync() {
                const p = pref();
                root.querySelectorAll("[data-color]").forEach((b) => {
                    const on = b.dataset.color === p.color;
                    b.classList.toggle("ring-2", on);
                    b.classList.toggle("ring-fg/30", on);
                    b.classList.toggle("border-transparent", !on);
                });
                /* 模式按钮 active 态：跟随当前 mode（旧数据无 mode 字段时按 dark 推导） */
                root.querySelectorAll("[data-mode-set]").forEach((b) => {
                    const cur = p.mode || (p.dark ? "dark" : "light");
                    const on = b.dataset.modeSet === cur;
                    b.classList.toggle("border-primary/30", on);
                    b.classList.toggle("bg-primary-soft", on);
                    b.classList.toggle("text-primary", on);
                });
                root.querySelector("[data-sidebar-style]").checked = p.sidebarStyle === "light";
                root.querySelector("[data-sidebar-collapsed]").checked = !!p.sidebarCollapsed;
                root.querySelector("[data-tab-style]").checked = p.tabStyle === "card";
            }
            sync();
        },
    });
}
