/**
 * admin/crud/formatter.js · 表格列格式化器集（Tabulator 列 formatter 封装）
 * 用法：{ field: 'status', title: '状态', formatter: Admin.formatter.status('status', {normal:['正常','success']}) }
 */
import { currentSearchKeyword } from "./table-context.js";
import { escapeHtml } from "../../shared/core/util.js";

/** 徽章色 → 类（语义 token，随主题/暗色） */
const COLOR_CLS = {
    success: "bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10",
    danger: "bg-red-50 text-red-500 dark:bg-red-500/10",
    warning: "bg-amber-50 text-amber-500 dark:bg-amber-500/10",
    primary: "bg-primary-soft text-primary",
    gray: "bg-surface-2 text-muted",
};
const badge = (text, color) =>
    `<span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs ${COLOR_CLS[color] || COLOR_CLS.gray}">${escapeHtml(text)}</span>`;

/**
 * 单元格取值（支持 'a.b' 路径）。
 * ⚠️ 空值（null / undefined / ''）统一归一成 null → 各 formatter 渲染成空白（不画占位符）；想要占位符的列自己写 formatter。
 */
function fieldValue(cell, field) {
    const row = cell.getData();
    const v = (field || cell.getField()).split(".").reduce((o, k) => (o == null ? o : o[k]), row);
    return v == null || v === "" ? null : v;
}

export function normal(field, { defaultValue = "" } = {}) {
    return (cell) => {
        const v = fieldValue(cell, field);
        return escapeHtml(v ?? defaultValue);
    };
}

/** status / label：值 → [文案, 颜色] 映射徽章（normal→success 等） */
export function status(field, map = {}) {
    const fn = (cell) => {
        const v = fieldValue(cell, field);
        if (v === null) return "";
        const entry = map[String(v)] || map[Number(v)] || null;
        if (!entry) return escapeHtml(String(v));
        const [text, color] = Array.isArray(entry) ? entry : [entry, "gray"];
        return badge(text, color);
    };
    /*
     * 导出值：界面上显示的是映射后的文案，导出也要是它（不是 1 / 2）。
     * 挂在 formatter 函数自己身上 → 导出时 export.js 直接从列的 formatter 上取；⚠️ 别挂到列定义上（Tabulator 会把不认识的列选项当错误打印）。
     */
    fn.exportValue = (row, value) => {
        const entry = map[String(value)] || map[Number(value)] || null;
        if (!entry) return value;
        return Array.isArray(entry) ? entry[0] : entry;
    };
    return fn;
}
export const label = status; // {1:['推荐','success'],…}

/** image：缩略图（多值逗号取第一张） */
export function image(field, { width = 40, height = 40, prefix = "" } = {}) {
    return (cell) => {
        const raw = fieldValue(cell, field);
        if (!raw) return "";
        const url = prefix + String(raw).split(",")[0];
        return `<img src="${escapeHtml(url)}" alt="" class="inline-block rounded-md border border-line object-cover" style="width:${width}px;height:${height}px">`;
    };
}

/** url：链接（多值逗号取第一个） */
export function url(field, { prefix = "", target = "_blank", text } = {}) {
    return (cell) => {
        const raw = fieldValue(cell, field);
        if (!raw) return "";
        const href = prefix + String(raw).split(",")[0];
        return `<a href="${escapeHtml(href)}" target="${escapeHtml(target)}" class="text-primary hover:underline">${escapeHtml(text || href)}</a>`;
    };
}

/** flag：多值徽章（值逗号分隔 → 多枚） */
export function flag(field, map = {}) {
    return (cell) => {
        const v = fieldValue(cell, field);
        if (!v) return "";
        return String(v)
            .split(",")
            .map((item) => {
                const entry = map[item.trim()] || map[Number(item)] || null;
                return entry ? badge(entry[0] ?? entry, entry[1] ?? "gray") : escapeHtml(item.trim());
            })
            .join(" ");
    };
}

/** datetime / date：时间格式化（支持秒级时间戳 / 'YYYY-MM-DD HH:mm:ss' 字符串） */
function formatDate(v, fmt) {
    let d;
    if (/^\d{10}$/.test(String(v))) d = new Date(Number(v) * 1000);
    else if (/^\d{13}$/.test(String(v))) d = new Date(Number(v));
    else d = new Date(String(v).replace(/-/g, "/"));
    if (Number.isNaN(d.getTime())) return escapeHtml(String(v));
    const p = (n) => String(n).padStart(2, "0");
    const tokens = {
        YYYY: d.getFullYear(),
        MM: p(d.getMonth() + 1),
        DD: p(d.getDate()),
        HH: p(d.getHours()),
        mm: p(d.getMinutes()),
        ss: p(d.getSeconds()),
    };
    return escapeHtml(fmt.replace(/YYYY|MM|DD|HH|mm|ss/g, (t) => tokens[t]));
}
export function datetime(field, { format = "YYYY-MM-DD HH:mm:ss" } = {}) {
    const fn = (cell) => {
        const v = fieldValue(cell, field);
        return v === null ? "" : formatDate(v, format);
    };
    /* ★ 导出值：格式化后的时间串（不是原始串 / 时间戳）
       ⚠️ 空值 → **空串**（否则 formatDate 会把 null 变成字符串 "null" 写进导出文件） */
    fn.exportValue = (row, value) =>
        value === null || value === undefined || value === "" ? "" : formatDate(value, format);
    return fn;
}
export const date = (field, opts = {}) => datetime(field, { format: "YYYY-MM-DD", ...opts });

/** content：摘要截断（title 提示全文） */
export function content(field, { length = 20, suffix = "…" } = {}) {
    return (cell) => {
        const v = fieldValue(cell, field);
        if (v === null) return "";
        const s = String(v).replace(/<[^>]+>/g, "");
        return `<span title="${escapeHtml(s)}">${escapeHtml(s.length > length ? s.slice(0, length) + suffix : s)}</span>`;
    };
}

/** search：关键词高亮（配合外部传 kw） */
export function search(field, { keyword = currentSearchKeyword } = {}) {
    return (cell) => {
        const v = fieldValue(cell, field);
        if (v === null) return "";
        const kw = String(keyword() || "");
        const s = escapeHtml(String(v));
        if (!kw) return s;
        return s.replace(
            new RegExp(`(${kw.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")})`, "gi"),
            '<mark class="rounded bg-primary-soft px-0.5 text-primary">$1</mark>'
        );
    };
}

/** phone:值 → <a href="tel:">(strip 空格/横线便于拨号);display 可改显示文本 */
export function phone(field, { className = "text-primary hover:underline", display } = {}) {
    return (cell) => {
        const v = fieldValue(cell, field);
        if (!v) return "";
        const raw = String(v).trim();
        const tel = raw.replace(/[\s\-()]/g, "");
        const text = display || raw;
        return `<a href="tel:${escapeHtml(tel)}" class="${escapeHtml(className)}">${escapeHtml(text)}</a>`;
    };
}

export const formatter = {
    normal,
    status,
    label,
    image,
    url,
    flag,
    datetime,
    date,
    content,
    search,
    phone,
};
export default formatter;
