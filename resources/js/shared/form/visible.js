/**
 * shared/form/visible.js · data-visible 条件显隐 DSL（语法：= == != > >= < <= · regex:/…/i · 逗号列表 · && ||，&& 优先）
 * ⚠️ 隐藏 → 元素内控件 disabled → 不参与必填校验、不提交（服务端保留现值）。
 */

/** 顶层分割（尊重括号）。 */
function splitTop(str, sep) {
    const parts = [];
    let depth = 0;
    let cur = "";
    for (let i = 0; i < str.length; i++) {
        const ch = str[i];
        if (ch === "(") depth++;
        else if (ch === ")") depth--;
        if (depth === 0 && str.startsWith(sep, i)) {
            parts.push(cur);
            cur = "";
            i += sep.length - 1;
            continue;
        }
        cur += ch;
    }
    parts.push(cur);
    return parts;
}

/** 剥掉整体外层括号（`(a=1&&b=2)` → `a=1&&b=2`）。 */
function stripOuterParens(str) {
    const s = String(str || "").trim();
    if (!s.startsWith("(") || !s.endsWith(")")) return s;
    let depth = 0;
    for (let i = 0; i < s.length; i++) {
        if (s[i] === "(") depth++;
        else if (s[i] === ")") {
            depth--;
            if (depth === 0 && i < s.length - 1) return s;
        }
    }
    return depth === 0 ? s.slice(1, -1).trim() : s;
}

/** 值解析：`regex:/…/flags` / 逗号列表 / 标量。 */
function parseValue(raw) {
    const s = String(raw || "").trim();
    if (s.startsWith("regex:")) {
        const body = s.slice(6).trim();
        const m = body.match(/^\/([\s\S]*)\/([gimsuy]*)$/);
        return m ? { kind: "regex", pattern: m[1], flags: m[2] } : { kind: "regex", pattern: body, flags: "" };
    }
    if (s.includes(",")) return { kind: "list", list: s.split(",").map((v) => v.trim()) };
    return { kind: "scalar", value: s };
}

/** 字符串相等（两边都像数字时按数值比 —— `'1'` 与 `1` 视为相等）。 */
function eq(a, b) {
    if (a === b) return true;
    if (a === "" || b === "") return false;
    const na = Number(a);
    const nb = Number(b);
    return !Number.isNaN(na) && !Number.isNaN(nb) && na === nb;
}

const COND_RE = /^([A-Za-z0-9_]+)\s*(==|!=|>=|<=|>|<|=)\s*(.+)$/;

/** 单个条件求值；⚠️ 解析不了的条件**放行（可见）** —— 宁可多显示，不要静默藏内容。 */
function evalCondition(cond, values) {
    const s = String(cond || "").trim();

    // 条件里还带顶层 `||` / `&&`（括号分组）→ 当子表达式再求一次
    if (splitTop(s, "||").length > 1 || splitTop(s, "&&").length > 1) {
        return evaluate(s, values);
    }

    const m = s.match(COND_RE);
    if (!m) return true;

    const field = m[1];
    const op = m[2];
    const raw = m[3].trim();

    if (!(field in values)) return false;   // 字段不存在 → 不显示
    const actual = (Array.isArray(values[field]) ? values[field] : [values[field]]).map((v) => String(v));

    // 列表只对 = / != 有意义（其余操作符按标量比）
    const parsed = op === "=" || op === "==" || op === "!=" ? parseValue(raw) : { kind: "scalar", value: raw };

    if (parsed.kind === "regex") {
        let re;
        try {
            re = new RegExp(parsed.pattern, parsed.flags);
        } catch (e) {
            return true;
        }
        return actual.some((v) => re.test(v));
    }

    if (parsed.kind === "list") {
        const hit = parsed.list.some((item) => actual.some((v) => eq(v, item)));
        return op === "!=" ? !hit : hit;
    }

    switch (op) {
        case "=":
        case "==":
            return actual.some((v) => eq(v, parsed.value));
        case "!=":
            return !actual.some((v) => eq(v, parsed.value));
        case ">":
        case ">=":
        case "<":
        case "<=": {
            const y = parseFloat(parsed.value);
            if (Number.isNaN(y)) return false;
            return actual.some((v) => {
                const x = parseFloat(v);
                if (Number.isNaN(x)) return false;
                if (op === ">") return x > y;
                if (op === ">=") return x >= y;
                if (op === "<") return x < y;
                return x <= y;
            });
        }
    }
    return true;
}

/** 表达式求值：先按 `||` 拆段（段内 `&&` 拆条件）—— `&&` 优先级高于 `||`。 */
export function evaluate(expr, values) {
    const s = String(expr || "").trim();
    if (!s) return true;
    return splitTop(s, "||").some((segment) => {
        const seg = stripOuterParens(segment);
        if (!seg) return false;
        return splitTop(seg, "&&").every((cond) => {
            const c = stripOuterParens(cond);
            return !c ? true : evalCondition(c, values);
        });
    });
}

/** name → 可被表达式引用的键：`values[x]` → `x` · `row[x]` → `x` · `a[b][c]` → `b.c`。 */
function nameKeys(name) {
    const keys = [name];
    const m = name.match(/^[^[\]]*\[(.+)\]$/);
    if (m) keys.push(m[1].replace(/\]\[/g, "."));
    return keys;
}

/**
 * 采集表单当前值 → `{ 字段名: [值…] }`。
 * ⚠️ radio 取选中项；checkbox 取勾选项，一个都没勾时回落到同名的 hidden 兜底值（开关组件的 0）。
 */
export function collectValues(scope) {
    const groups = new Map();
    scope.querySelectorAll("input, select, textarea").forEach((el) => {
        const name = el.getAttribute("name");
        if (!name) return;
        if (!groups.has(name)) groups.set(name, []);
        groups.get(name).push(el);
    });

    const values = {};
    groups.forEach((els, name) => {
        const radios = els.filter((el) => el.type === "radio");
        const boxes = els.filter((el) => el.type === "checkbox");
        const hiddens = els.filter((el) => el.type === "hidden");

        let list;
        if (radios.length) {
            const on = radios.find((el) => el.checked);
            list = [on ? on.value : ""];
        } else if (boxes.length) {
            const on = boxes.filter((el) => el.checked).map((el) => el.value);
            list = on.length ? on : hiddens.map((el) => el.value);
        } else {
            const sel = els.find((el) => el.tagName === "SELECT");
            list = sel && sel.multiple
                ? Array.from(sel.selectedOptions).map((o) => o.value)
                : [els.length ? els[els.length - 1].value : ""];
        }

        nameKeys(name).forEach((k) => {
            if (!(k in values)) values[k] = list;
        });
    });

    return values;
}

/** 找出让该控件「该被禁用」的隐藏祖先（跳过 data-form-keep-enabled 子树 —— 那是「隐藏仍要提交」的约定）。 */
function hiddenOwner(ctrl, targets, visible) {
    for (const el of targets) {
        if (el === ctrl || !el.contains(ctrl)) continue;
        if (visible.get(el)) continue;
        let skip = false;
        el.querySelectorAll("[data-form-keep-enabled]").forEach((keep) => {
            if (keep.contains(ctrl)) skip = true;
        });
        if (skip) continue;
        return el;
    }
    return null;
}

/** 按当前值重算显隐，并同步控件的 disabled（隐藏 → 不校验、不提交）。 */
export function applyVisibility(scope) {
    const targets = Array.from(scope.querySelectorAll("[data-visible]"));
    if (!targets.length) return;

    const values = collectValues(scope);
    const visible = new Map();
    targets.forEach((el) => visible.set(el, evaluate(el.getAttribute("data-visible"), values)));

    targets.forEach((el) => {
        const on = visible.get(el);
        el.classList.toggle("hidden", !on);
        el.setAttribute("data-visible-state", on ? "1" : "0");
    });

    scope.querySelectorAll("input, select, textarea").forEach((ctrl) => {
        const owner = hiddenOwner(ctrl, targets, visible);
        const marked = ctrl.dataset.visibleOff === "1";
        if (owner) {
            if (!marked) {
                ctrl.dataset.visibleOff = "1";
                ctrl.dataset.visibleWasDisabled = ctrl.disabled ? "1" : "0";
                ctrl.disabled = true;
            }
            if (ctrl.dataset.visibleParsley !== "1") {
                ctrl.dataset.visibleParsley = "1";
                ctrl.setAttribute("data-parsley-excluded", "true");
            }
        } else {
            if (marked) {
                ctrl.disabled = ctrl.dataset.visibleWasDisabled === "1";
                delete ctrl.dataset.visibleOff;
                delete ctrl.dataset.visibleWasDisabled;
            }
            if (ctrl.dataset.visibleParsley === "1") {
                delete ctrl.dataset.visibleParsley;
                ctrl.removeAttribute("data-parsley-excluded");
            }
        }
    });
}

const boundScopes = new WeakSet();

/** 挂载：按目标所在的 form 分组绑定（无 form → document），并立即算一次。 */
export function mountAll(root = document) {
    if (!root || typeof root.querySelectorAll !== "function") return;
    const targets = Array.from(root.querySelectorAll("[data-visible]"));
    if (!targets.length) return;

    const scopes = new Set(targets.map((el) => el.closest("form") || root));
    scopes.forEach((sc) => {
        if (!boundScopes.has(sc)) {
            boundScopes.add(sc);
            const rerun = () => applyVisibility(sc);
            sc.addEventListener("change", rerun);
            sc.addEventListener("input", rerun);
        }
        applyVisibility(sc);
    });
}

/** 入口：import 时自启（DOMContentLoaded 后扫一遍全页）。 */
if (typeof document !== "undefined") {
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => mountAll(document));
    } else {
        mountAll(document);
    }
}

export const visible = { mountAll, applyVisibility, evaluate, collectValues };
export default visible;
