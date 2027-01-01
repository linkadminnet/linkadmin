/**
 * shared/widgets/fieldlist.js · 动态字段表（对齐 LinkAdmin data-fc="fieldlist" 标记 API）
 * 用于「多行结构化数据」场景：行内字段名带 <%=name%>[<%=index%>][<col>%] 占位符，模板由 <template> 提供。
 */
import { escapeHtml } from "../core/util.js";

/** 解析 data-fc-hidden 初始 JSON（容错；map 模式的对象 → 行数组） */
function readHidden(root) {
    const el = root.querySelector("[data-fc-hidden]");
    if (!el) return [];
    try {
        const v = JSON.parse(el.value || "[]");
        if (Array.isArray(v)) return v;
        // map 模式：初值是对象 {key: value} → 还原成行数组 [{key, value}, …]
        if (root.dataset.fcMode === "map" && v && typeof v === "object") {
            return Object.keys(v).map((k) => ({ key: k, value: v[k] }));
        }
        return [];
    } catch {
        return [];
    }
}

/**
 * 序列化成「提交值」（按 data-fc-mode 决定数组 / 对象）。
 * ★ map 模式 = 上游 Form::fieldlist() 的口径：行是 name[i][key] / name[i][value] 两列 → 提交 {key: value} 映射。
 */
export function serializeToValue(root) {
    const rows = serialize(root);
    if ((root.dataset.fcMode || "rows") !== "map") return rows;

    const out = {};
    rows.forEach((r) => {
        if (r.key === undefined || r.key === null) return;
        const key = String(r.key);
        if (key === "") return;
        out[key] = r.value === undefined || r.value === null ? "" : String(r.value);
    });
    return out;
}

/** 写回 hidden（序列化所有行 form data） */
function writeHidden(root) {
    const el = root.querySelector("[data-fc-hidden]");
    if (!el) return;
    const data = serializeToValue(root);
    el.value = JSON.stringify(data);
    el.dispatchEvent(new CustomEvent("fieldlist:change", { bubbles: true, detail: { data } }));
}

/** 序列化所有行为对象数组 */
export function serialize(root) {
    // ⚠️ 行容器取 root 内**最近的 tbody** 下的 tr[data-fc-row]：只认「table 是 root 的直接子元素」的话，行被包裹层隔开就取不到 → hidden 永远是空、提交值恒为空，零报错
    const rows = [];
    const seen = new Set();
    const push = (list) =>
        list.forEach((r) => {
            if (!seen.has(r)) {
                seen.add(r);
                rows.push(r);
            }
        });

    push(root.querySelectorAll(":scope > table > tbody > tr[data-fc-row], :scope > tbody > tr[data-fc-row]"));
    const tbody = root.querySelector("tbody");
    if (tbody) push(tbody.querySelectorAll(":scope > tr[data-fc-row]"));

    const data = [];
    rows.forEach((row) => {
        const obj = {};
        row.querySelectorAll("input[name], select[name], textarea[name], [data-fc-col]").forEach((inp) => {
            // 列名优先取 data-fc-col（新组件行内 input **不带 name** → 只有隐藏字段提交，避免「同名数组 + 同名 JSON 字符串」在 PHP 里打架）；回落 name 尾部的 [][列名] 解析
            let key = inp.getAttribute("data-fc-col");
            if (!key) {
                const name = inp.getAttribute("name");
                const m = name && name.match(/\]\[([^\]]+)\]$/);
                if (!m) return;
                key = m[1];
            }
            const v = inp.value;
            // 数字字段尝试转 number
            obj[key] = /^-?\d+(\.\d+)?$/.test(v) ? Number(v) : v;
        });
        if (Object.keys(obj).length > 0 || row.dataset.fcRow === "empty") {
            data.push(obj);
        }
    });
    return data;
}

/**
 * 渲染行模板 → DocumentFragment。
 * ⚠️ 必须在 DOM 上替换占位符，不能拿 tplEl.innerHTML 拼字符串：<template> 的 innerHTML getter 会把属性值里的 < 转义成 &lt; → 占位符被毁。
 * @param {Element} tplEl  模板元素（<template>）
 * @param {object} ctx     { name, index, row }
 * @returns {DocumentFragment}
 */
function renderTemplate(tplEl, ctx) {
    const frag = tplEl.content ? tplEl.content.cloneNode(true) : tplEl.cloneNode(true);

    /** 受限求值：只认 fieldlist 的三个上下文变量（name / index / row）—— 不 eval、不拼 JS。 */
    const resolve = (expr) => {
        const e = String(expr || "").trim();
        if (e === "name") return ctx.name;
        if (e === "index") return ctx.index;
        // ⚠️ 「**字段不存在**」要返回空串、**不能**返回 undefined（undefined 会被当成「不认识这个表达式」→ 占位符原样保留 → 新增的空行里 input 的 value 直接显示占位符原文）
        let m = /^row\.([\w一-龥]+)$/.exec(e);
        if (m) return ctx.row && m[1] in ctx.row ? ctx.row[m[1]] : "";
        m = /^row\.([\w一-龥]+)\.([\w一-龥]+)$/.exec(e);
        if (m) {
            const v = ctx.row ? ctx.row[m[1]] : null;
            return v && typeof v === "object" && m[2] in v ? v[m[2]] : "";
        }
        return undefined; // 真的不认识这个表达式 → 占位符保留原样
    };

    /** 属性值：setAttribute 会自动转义 & < >，所以这里填**原始值**。 */
    const fillAttr = (s) =>
        s.replace(/<%=([\s\S]+?)%>/g, (all, expr) => {
            const v = resolve(expr);
            return v === undefined ? all : v === null ? "" : String(v);
        });

    /** 文本节点：直接写 nodeValue → 要自己转义。 */
    const fillText = (s) =>
        s.replace(/<%=([\s\S]+?)%>/g, (all, expr) => {
            const v = resolve(expr);
            return v === undefined ? all : escapeHtml(v === null ? "" : String(v));
        });

    const walk = (node) => {
        Array.from(node.childNodes).forEach((child) => {
            if (child.nodeType === 3) {
                if (child.nodeValue && child.nodeValue.includes("<%")) {
                    child.nodeValue = fillText(child.nodeValue);
                }
            } else if (child.nodeType === 1) {
                Array.from(child.attributes).forEach((attr) => {
                    if (attr.value && attr.value.includes("<%")) {
                        child.setAttribute(attr.name, fillAttr(attr.value));
                    }
                });
                walk(child);
            }
        });
    };
    walk(frag);

    return frag;
}

/** 添加一行（内部 helper） */
function addRowInternal(root, rowData = {}) {
    const tplId = root.dataset.fcTemplate;
    if (!tplId) return null;
    const tplEl = document.querySelector(tplId);
    if (!tplEl) return null;

    const name = root.dataset.fcName || "row"; // 准备模板数据上下文
    const idx = root.querySelectorAll("[data-fc-row]").length;
    const ctx = { name, index: idx, row: rowData };

    const frag = renderTemplate(tplEl, ctx);
    const newEl = frag.firstElementChild;
    if (!newEl) return null;
    newEl.dataset.fcRow = "1";

    const tbody = root.querySelector("table tbody, tbody"); // 插到「追加行」前;没有则追加到 tbody 末尾
    if (!tbody) return null;
    const addRow = tbody.querySelector(".la-fl-add-row");

    // select 的当前值 → 选中对应 option（模板里做不了条件渲染，只能落 DOM 后补）
    const rowVals = rowData || {};
    newEl.querySelectorAll("select[data-fc-col]").forEach((sel) => {
        const v = rowVals[sel.getAttribute("data-fc-col")];
        if (v === undefined || v === null) return;
        sel.value = String(v);
    });

    // ★ 日期列（HSDatepicker）：把这一行已填的日期补进配置的 `selectedDates`；⚠️ **必须在元素插入 DOM 之前补**（datepicker.js 的 MutationObserver 插入后立刻 autoInit，HSDatepicker **构造时**就读这份配置 → 补晚了日历停在「今天」）
    newEl.querySelectorAll("input[data-fc-col][data-hs-datepicker]").forEach((inp) => {
        const v = (inp.value || "").trim();
        if (!v) return;
        let cfg;
        try {
            cfg = JSON.parse(inp.getAttribute("data-hs-datepicker") || "{}");
        } catch (_) {
            return;
        }
        if (!cfg || typeof cfg !== "object") return;
        cfg.selectedDates = [v];
        inp.setAttribute("data-hs-datepicker", JSON.stringify(cfg));
    });

    if (addRow) tbody.insertBefore(newEl, addRow);
    else tbody.appendChild(newEl);
    return newEl;
}

/** 公开 API: 添加一行 */
export function addRow(root, rowData = {}) {
    const max = parseInt(root.dataset.fcMax || "20", 10);
    const cur = root.querySelectorAll("[data-fc-row]").length;
    if (cur >= max) {
        if (window.Admin?.notify) window.Admin.notify.warn(`最多 ${max} 行`);
        return null;
    }
    const el = addRowInternal(root, rowData);
    if (el) writeHidden(root);
    return el;
}

/** 公开 API: 删除一行 */
export function removeRow(root, rowEl) {
    const min = parseInt(root.dataset.fcMin || "0", 10);
    const rows = root.querySelectorAll("[data-fc-row]");
    if (rows.length <= min) {
        if (window.Admin?.notify) window.Admin.notify.warn(`至少保留 ${min} 行`);
        return false;
    }
    if (rowEl) {
        rowEl.remove();
    } else {
        rows[rows.length - 1]?.remove();
    }
    writeHidden(root);
    return true;
}

/** 公开 API: init 单个 fieldlist（幂等）—— 标记 `data-mounted`（region.js 用同名属性，但各查各的选择器） */
export function init(root) {
    if (root.dataset.mounted === "1") return;
    root.dataset.mounted = "1";

    const initial = readHidden(root); // 1. 渲染初始行
    if (initial.length > 0) {
        root.querySelectorAll("[data-fc-row]").forEach((el) => el.remove());
        initial.forEach((row) => addRowInternal(root, row));
    }

    root.addEventListener("click", (e) => {
        // 2. 追加 / 删除按钮
        const addBtn = e.target.closest("[data-fc-add]");
        if (addBtn) {
            e.preventDefault();
            addRow(root, {});
            return;
        }
        const rmBtn = e.target.closest("[data-fc-row] [data-fc-remove]");
        if (rmBtn) {
            e.preventDefault();
            const row = rmBtn.closest("[data-fc-row]");
            removeRow(root, row);
            return;
        }
    });

    root.addEventListener("input", (e) => {
        // 3. 行内 input 变化 → 重新序列化
        if (e.target.matches("[data-fc-row] input, [data-fc-row] select, [data-fc-row] textarea")) {
            writeHidden(root);
        }
    });
    root.addEventListener("change", (e) => {
        if (e.target.matches("[data-fc-row] input, [data-fc-row] select")) {
            writeHidden(root);
        }
    });

    let dragSrc = null; // 4. 拖拽排序（HTML5 DnD）
    root.addEventListener("dragstart", (e) => {
        const drag = e.target.closest("[data-fc-row] [data-fc-drag]");
        if (!drag) return;
        dragSrc = drag.closest("[data-fc-row]");
        if (dragSrc) {
            dragSrc.style.opacity = "0.4";
            e.dataTransfer.effectAllowed = "move";
            e.dataTransfer.setData("text/plain", "");
        }
    });
    root.addEventListener("dragend", (e) => {
        if (dragSrc) {
            dragSrc.style.opacity = "";
            dragSrc = null;
        }
    });
    root.addEventListener("dragover", (e) => {
        if (!dragSrc) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = "move";
    });
    root.addEventListener("drop", (e) => {
        if (!dragSrc) return;
        const targetRow = e.target.closest("[data-fc-row]");
        if (targetRow && targetRow !== dragSrc) {
            e.preventDefault();
            const tbody = targetRow.parentNode;
            const rect = targetRow.getBoundingClientRect();
            const after = e.clientY - rect.top > rect.height / 2;
            tbody.insertBefore(dragSrc, after ? targetRow.nextSibling : targetRow);
            writeHidden(root);
        }
    });

    writeHidden(root); // 5. 初始化完成写回 hidden（确保初始序列化）
}

/** 公开 API: mountAll 扫描（preline 风格 import-time 自启） */
export function mountAll(root = document) {
    root.querySelectorAll('[data-fc="fieldlist"]:not([data-mounted])').forEach(init);
}

/**
 * 动态插入自动挂载（modal / drawer / ajax 塞进来的）。
 * ⚠️ 只在 import 时扫一次的话，之后插进 DOM 的 fieldlist 永远是死的 → 用 MutationObserver 兜住。
 */
function autoScan() {
    if (typeof document === "undefined") return;

    const scan = () => mountAll(document);

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", scan);
    } else {
        scan();
    }

    if (typeof MutationObserver !== "undefined") {
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches && n.matches('[data-fc="fieldlist"]:not([data-mounted])')) init(n);
                    if (n.querySelectorAll) {
                        n.querySelectorAll('[data-fc="fieldlist"]:not([data-mounted])').forEach(init);
                    }
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}

autoScan();

const fieldlist = { init, addRow, removeRow, serialize, serializeToValue, mountAll };
export default fieldlist;
