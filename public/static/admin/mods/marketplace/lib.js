/*!
 * marketplace/lib.js —— 市场页几个弹窗共用的小工具（改造前是四份内联副本 → 改一处漏三处）。
 */

/** HTML 转义（走框架的 escapeHtml，缺了退回原样）。 */
export function esc(s) {
    return window.Admin?.util?.escapeHtml?.(String(s ?? '')) ?? String(s ?? '');
}

/**
 * 占位符替换 —— tpl 里的 `:name` 用 vars.name 顶上。
 * ⚠️ 用 replace 的**函数式**替换 —— 替换串里的 $& / $1 会被 JS 特殊解释。
 */
export function fill(tpl, vars) {
    return String(tpl).replace(/:(\w+)/g, function (m, key) {
        return Object.prototype.hasOwnProperty.call(vars, key) ? String(vars[key]) : m;
    });
}

/**
 * 取页面文案 —— `window.__config.strings.<ns>.<key>`（服务端翻译好的，查不到回落 key 本身）。
 * ⚠️ 文案走 `window.__config` 这条通道送过来（App\Common\Support\PageConfig::setStrings()）。
 */
export function t(ns, key) {
    const all = (window.__config && window.__config.strings) || {};
    const group = all[ns] || {};
    return group[key] !== undefined ? group[key] : key;
}
