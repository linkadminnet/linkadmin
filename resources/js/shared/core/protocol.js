/*!
 * shared/core/protocol.js —— 跨 iframe 通信协议（唯一的 'pat:' 字面量来源）
 * ⚠️ 别再手写 'pat:xxx' 字面量 —— 一律从本文件 import。
 */

// 命名空间
/** postMessage 信封的 ns 字段。 */
const NS = "pat";

/** 历史命名空间（旧子页发的）。收端认，**不再发**。 */
const NS_LEGACY = "admin";

// postMessage 协议类型（父 ↔ 子 iframe）
export const MSG = {
    /** 子页要求刷新宿主内容。payload.mode === 'table' → 只刷表格。 */
    REFRESH: "pat:refresh",
    /** 子页要求关闭宿主（关 tab / 关弹窗）。 */
    CLOSE: "pat:close",
    /** 子页要求宿主打开一个新 tab。 */
    OPEN: "pat:open",
    /** 宿主 → 子页：高亮某个菜单项。 */
    HIGHLIGHT: "pat:highlight",
    /** 宿主 → 子页：主题（暗色 / 色板）。 */
    THEME: "pat:theme",
    /** 子页 → 宿主：菜单变了（插件启停）→ 重拉侧栏。 */
    MENU_REFRESH: "pat:menu-refresh",
    /** 弹窗 → 宿主：刷新父表格。 */
    TABLE_REFRESH: "pat:table-refresh",
    /** 子页 → 弹窗宿主：我保存成功了，请关弹窗。 */
    MODAL_CLOSE: "pat:modal-close",
};

// 同文档自定义事件（window / document）
export const EVT = {
    /** 主题变更（壳 → 同文档所有监听者 + 转发给 iframe）。 */
    THEME_LOCAL: "pat:theme-local",
    /** 表格刷新（弹窗宿主 → 同文档的 crud-table）。 */
    TABLE_REFRESH: "pat:table-refresh",
};

/**
 * 协议名归一化：旧前缀 → 当前协议名。⚠️ 旧子页发的是 {ns:admin, type:admin:refresh}，收端要能认 —— 但发出去的一律是新协议。
 * @param {string} type
 * @returns {string}
 */
function normalizeType(type) {
    return String(type || "").replace(/^admin:/, "pat:");
}

/**
 * 向目标窗口发协议消息。⚠️ targetOrigin 固定为当前 origin —— 本框架的跨 iframe 通信只在同源内发生。
 * @param {Window|null} target 目标窗口（iframe.contentWindow / window.parent）
 * @param {string} type        MSG.* 之一
 * @param {any} [payload]
 */
export function post(target, type, payload) {
    if (!target) return false;
    try {
        target.postMessage({ ns: NS, type, payload }, window.location.origin);
        return true;
    } catch (e) {
        return false; // 跨源 / 目标已卸载 → 静默
    }
}

/**
 * 订阅协议消息。⚠️ 只认本框架的 ns（pat / 历史 admin）→ 其它站点的 postMessage 直接忽略。
 * @param {(type: string, payload: any, event: MessageEvent) => void} handler
 */
export function onMessage(handler) {
    if (typeof handler !== "function") return;
    window.addEventListener("message", (e) => {
        if (e.origin !== window.location.origin && e.origin !== "null") return;
        const data = e.data;
        if (!data || typeof data !== "object") return;
        if (data.ns !== NS && data.ns !== NS_LEGACY) return;
        handler(normalizeType(data.type), data.payload, e);
    });
}
