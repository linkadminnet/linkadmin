/*!
 * shared/core/i18n.js —— 前端多语言
 * ⚠️ 不再有「带兜底」的翻译函数（原 tf(key, fallback)）：调用点写死一份中文兜底等于把文案复制到两处，两边必然漂移；且那份兜底恒为中文 —— 英文站缺一个 key 就漏中文（零报错）。
 */

import { config } from "./config.js";

/** 语言包请求超时（毫秒）—— 超时即放弃，不能把整页启动卡住。 */
const TIMEOUT_MS = 5000;

const dict = new Map(); // key → 译文
let inflight = null; // 并发调用共享同一个 Promise（幂等）

/**
 * 灌入字典（覆盖式）。
 * @param {object} translations
 */
export function loadTranslations(translations) {
    dict.clear();
    for (const [k, v] of Object.entries(translations || {})) {
        dict.set(k, String(v));
    }
}

/**
 * 查原始译文（不插值）。
 * ⚠️ __() 必须用它：直接查字典再插值，「查不到 → 原样返回 key」这条语义会丢（key 里的 %d 会被吃掉）。
 */
export function raw(key) {
    return dict.get(key); // undefined = 没命中
}

/**
 * 翻译（全局 window.__ 就是它）—— 与后端 __() 语义一致：查不到 → 返回 key 本身（= 英文原文）。
 * ⚠️ 没有 fallback 参数 —— 文案只在语言包里维护一份，调用点不再各写一份中文兜底。
 */
export function __(key, ...args) {
    const s = raw(key);
    if (s === undefined) return key;
    return interpolate(s, args);
}

/** t() 是 __() 的别名（历史叫法）。 */
export const t = __;

/** 占位符替换：%s 字符串 · %d 整数 · %% 字面量。 */
function interpolate(s, args) {
    let i = 0;
    return String(s).replace(/%([sd%])/g, (_, type) => {
        if (type === "%") return "%";
        const arg = args[i++];
        if (arg === undefined) return "";
        return type === "d" ? String(parseInt(arg, 10) || 0) : String(arg);
    });
}

/**
 * ajax 拉字典（幂等：并发调用共享同一个 Promise；失败不抛 —— 静默回落成 key 本身）。
 * @param {string} [url]  默认取 `config.langUrl`
 * @returns {Promise<boolean>} 是否成功拿到字典
 */
export async function loadLang(url) {
    const target = url || config.langUrl;
    if (!target) return false;
    if (inflight) return inflight;

    inflight = (async () => {
        // ⚠️ 超时兜底：字典拉不到也不能把整页启动卡住 —— 超过 TIMEOUT_MS 就放弃，前端回落成 key 本身。
        const ctrl = typeof AbortController !== "undefined" ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), TIMEOUT_MS) : null;
        try {
            const res = await fetch(target, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                signal: ctrl ? ctrl.signal : undefined,
            });
            if (!res.ok) throw new Error("HTTP " + res.status);
            const json = await res.json();
            const data = json?.data;
            if (!data || typeof data !== "object") throw new Error("bad payload");
            loadTranslations(data);
            return true;
        } catch (e) {
            // ⚠️ 拉不到不抛 —— 前端回落成 key 本身（英文原文），页面其余功能不受影响。
            console.warn("[i18n] 语言包加载失败：", target, e && e.message);
            return false;
        } finally {
            if (timer) clearTimeout(timer);
            inflight = null;
        }
    })();

    return inflight;
}

// ── 装全局翻译函数 ──────────────────────────────────────────────────────
// ⚠️ 立即装（不等字典）—— 字典到位前 __() 返回 key 本身，内联脚本 / 第三方脚本随时能调，不会 TypeError。
if (typeof window !== "undefined") {
    window.__ = __;
}
