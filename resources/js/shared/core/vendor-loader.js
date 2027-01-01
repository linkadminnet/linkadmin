/*!
 * vendor-loader.js — 第三方 vendor 的 <script> / <link> 懒加载注入器（全仓共用一份）
 * ⚠️ 动态插入的 <script defer> 不保证执行顺序 → 有依赖关系的 vendor 必须串行加载，否则后一个拿不到前一个的全局。
 */

import { assetUrl } from "./url.js";

/**
 * 跨 loader 实例共享的脚本加载表：绝对 URL → Promise。
 * ⚠️ 同一份文件被两个 loader 用不同写法引用时，按原字符串去重会漏 → jQuery 执行两次 → jQuery.fn.* 插件全消失（不报错）；故统一按解析后的绝对 URL 记账。
 */
const scriptRegistry = new Map();

/** 相对/绝对 URL → 解析后的绝对 URL（去重键）。 */
function absoluteUrl(href) {
    try {
        return new URL(href, document.baseURI).href;
    } catch {
        return href;
    }
}

/**
 * 建一个 vendor 注入器（实例间不共享状态，但脚本加载表共享）。
 * @param label 报错前缀 @param loadState 加载状态表
 */
export function createVendorLoader(label, loadState = {}) {
    const state = loadState;

    /**
     * 注入 <script defer>，返回加载完成的 Promise。
     * @param globalKey 全局名（如 'jQuery'）—— **已存在则立即 resolve**；传 null 表示「不知道全局名，只要文件到位」
     * @param src       文件地址（相对路径或绝对 URL）
     */
    function ensureScript(globalKey, src) {
        if (typeof window !== "undefined" && globalKey && window[globalKey]) return Promise.resolve();

        const href = assetUrl(src);
        const key = absoluteUrl(href);

        // ⚠️ 共享表命中 → 直接复用（别的 loader 正在加载同一个文件）
        if (scriptRegistry.has(key)) return scriptRegistry.get(key);
        if (globalKey && state[globalKey]) return state[globalKey];

        const p = new Promise((resolve, reject) => {
            if (typeof document === "undefined") {
                reject(new Error(`${label}: document 不可用（SSR？）`));
                return;
            }
            const s = document.createElement("script");
            s.src = href;
            s.defer = true;
            s.onload = () => resolve();
            s.onerror = () => {
                scriptRegistry.delete(key);
                if (globalKey) state[globalKey] = null;
                reject(new Error(`${label}: 加载 ${src} 失败`));
            };
            document.head.appendChild(s);
        });

        scriptRegistry.set(key, p);
        if (globalKey) state[globalKey] = p;

        return p;
    }

    /**
     * 注入 <link rel="stylesheet">，返回 Promise。@param href 样式表路径 @param markerAttr 去重标记属性
     * @param [resetKey] 加载失败时要清空的状态键（可选）
     */
    function ensureCss(href, markerAttr, resetKey) {
        const existing = document.querySelector(`link[${markerAttr}][href="${CSS.escape(href)}"]`);
        if (existing) return Promise.resolve(existing);

        // 用户可能已在 layout 里加载了同一份样式表 → 不重复注入
        const anyExisting = Array.from(document.querySelectorAll('link[rel="stylesheet"]')).some(
            (l) => l.href === href || l.href.endsWith(href)
        );
        if (anyExisting) return Promise.resolve(null);

        return new Promise((resolve, reject) => {
            const link = document.createElement("link");
            link.rel = "stylesheet";
            link.href = assetUrl(href);
            link.setAttribute(markerAttr, "1");
            link.onload = () => resolve(link);
            link.onerror = () => {
                if (resetKey) state[resetKey] = null;
                reject(new Error(`${label}: 加载 CSS ${href} 失败`));
            };
            document.head.appendChild(link);
        });
    }

    return { ensureScript, ensureCss };
}
