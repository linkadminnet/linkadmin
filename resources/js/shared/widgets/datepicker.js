/*!
 * datepicker.js — linkadmin 统一日期选择库（preline 5 HSDatepicker + VanillaCalendarPro 懒加载）
 * ⚠️ preline 5 HSDatepicker 在构造函数里检查 window._ / window.VanillaCalendarPro（不在模块顶层）
 */

import { createVendorLoader } from "../core/vendor-loader.js";
import { __ } from "../core/i18n.js";
import { escapeHtml } from "../core/util.js";

const DEFAULT_ASSETS = {
    lodash: "/static/ext/lodash/lodash.min.js",
    vanillaCalendarProJs: "/static/ext/vanilla-calendar-pro/vanilla-calendar-pro-3.3.2.min.js",
    vanillaCalendarProCss: "/static/ext/vanilla-calendar-pro/vanilla-calendar-pro-3.3.2.min.css",
};

const LOAD_STATE = {
    lodash: null,
    vanillaCalendarProJs: null,
    vanillaCalendarProCss: null,
};

const loader = createVendorLoader("datepicker.js", LOAD_STATE);


/**
 * 把 preline 选完日期后的 input.value 写入，桥接成冒泡的 input + change 事件。⚠️ 只包实例、不动原型 → 不影响别的 input。
 */
function bridgeValueChanges(el) {
    if (!el || el.dataset.laValueBridge === "1") return;
    const desc = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el) || {}, "value");
    if (!desc || typeof desc.set !== "function" || typeof desc.get !== "function") return;

    el.dataset.laValueBridge = "1";
    Object.defineProperty(el, "value", {
        configurable: true,
        enumerable: desc.enumerable,
        get() {
            return desc.get.call(this);
        },
        set(v) {
            const old = desc.get.call(this);
            // ⚠️ datetime：preline 写回的值里的「时分」是**时区产物**，不是用户选的时间 → 先纠正
            const next = correctValueTime(el, v);
            desc.set.call(this, next);
            if (old === next) return;
            el.dispatchEvent(new Event("input", { bubbles: true }));
            el.dispatchEvent(new Event("change", { bubbles: true }));
        },
    });
}

/**
 * 从日历实例读出「用户选中的时间」文本。⚠️ 一律按 24 小时制输出（'HH:mm'）—— preline 的格式里只有 'HH'（= getHours()，24 小时制）。
 * @param {object} cal vanilla 实例
 * @returns {string|null} 例如 '14:30'；没有时间就返回 null
 */
function selectedTimeText(cal) {
    try {
        if (!cal || !cal.context || !cal.selectionTimeMode) return null;
        const ctx = cal.context;
        const hours = ctx.selectedHours;
        const minutes = ctx.selectedMinutes;
        if (hours == null || minutes == null) return null;
        const pad = (n) => String(n).padStart(2, "0");
        return pad(Number(hours)) + ":" + pad(Number(minutes));
    } catch (e) {
        return null;
    }
}

/**
 * 把日历里选中的「时分」纠正进输入框的值。⚠️ preline 的 formatDate() 是 new Date('2026-11-05') 造 Date 再取本地 getHours()/getMinutes()。
 * @param {HTMLInputElement} input
 * @param {string} value preline 刚写进去的值
 * @returns {string} 纠正后的值（没有可纠正的就原样返回）
 */
function correctValueTime(input, value) {
    try {
        if (typeof value !== "string" || !value || !input) return value;
        const raw = input.getAttribute("data-hs-datepicker");
        let dateFormat = "";
        try {
            dateFormat = (raw ? JSON.parse(raw) : {}).dateFormat || "";
        } catch (_) {
            dateFormat = "";
        }
        // 格式里没有「时:分」→ 值里也不该有时分 → 不动
        if (!/[Hh]/.test(dateFormat) || dateFormat.indexOf(":") === -1) return value;

        const entry = findDatepickerEntry(input);
        const inst = entry && (entry.element || entry);
        const cal = inst && inst.vanillaCalendar;
        const t = selectedTimeText(cal);
        if (!t) return value;

        // 值里的「时:分」就是 preline 用时区算出来的那份 → 换成用户真选的
        return value.replace(/\d{1,2}:\d{2}(\s*[APap][Mm])?/g, t);
    } catch (e) {
        return value;
    }
}

/**
 * 挂上「时间变了」的钩子：preline 只在选日期时写输入框的值 → 改时间不会更新值。
 * ⇒ 在 vanilla 的 onChangeTime 之后把当前值里的时分重新纠正一次（走桥接 setter → 派发 change）。
 */
function hookTimeChange(cal, input) {
    try {
        if (!cal || cal.__laTimeHooked === "1") return;
        const el = input || cal.context?.inputElement;
        if (!el) return;
        cal.__laTimeHooked = "1";
        const orig = cal.onChangeTime;
        cal.onChangeTime = function (self, ...args) {
            const r = typeof orig === "function" ? orig.apply(this, [self, ...args]) : undefined;
            try {
                const cur = el.value;
                const next = correctValueTime(el, cur);
                if (next !== cur) el.value = next; // 走桥接 setter → 派发 input/change
            } catch (_) {
                /* ignore */
            }
            return r;
        };
    } catch (e) {
        /* ignore */
    }
}


/**
 * preline 的 dateLocale 只管输入框里日期文本的格式化与「今天」文案；弹窗里的月份标题 / 星期表头来自 vanilla-calendar-pro 自己的 locale 选项（默认 'en'）。
 */
function normalizeLocale(cfg) {
    if (!cfg || typeof cfg !== "object" || Array.isArray(cfg)) return cfg;
    if (cfg.locale) return cfg; // 调用方自己指定 → 不覆盖
    const tag = typeof cfg.dateLocale === "string" ? cfg.dateLocale.trim() : "";
    if (!tag || !isSupportedLocale(tag)) return cfg; // 非法 tag 不传（否则 Intl 抛 → 整个日历起不来）
    return { ...cfg, locale: tag };
}

/** Intl 是否认这个 locale tag（非法 tag 会让 DateTimeFormat 抛 RangeError）。 */
function isSupportedLocale(tag) {
    try {
        new Intl.DateTimeFormat(tag);
        return true;
    } catch {
        return false;
    }
}


/**
 * 日历浮层的配色跟着站点主题走（暗色站点 = 暗色日历）。
 * ⚠️ 不能靠 vanilla 的自动探测（themeAttrDetect 读 html[data-theme]）：本项目该值是色板名（blue / green…）不是 light / dark → 探测不到。
 */
function normalizeTheme(cfg) {
    if (!cfg || typeof cfg !== "object" || Array.isArray(cfg)) return cfg;
    if (cfg.selectedTheme) return cfg; // 调用方自己指定 → 不覆盖
    const dark = typeof document !== "undefined" && document.documentElement.classList.contains("dark");
    return { ...cfg, selectedTheme: dark ? "dark" : "light" };
}

/** locale + 主题 一起归一（两条都只补缺省，不覆盖调用方显式给的值）。 */
function normalizeConfig(cfg) {
    return normalizeTheme(normalizeLocale(cfg));
}

/** 把归一后的 locale / 主题写回声明式元素的 data-hs-datepicker 属性（preline autoInit 之前必须改完）。 */
function applyConfigToAttr(el) {
    const raw = el.getAttribute("data-hs-datepicker");
    if (!raw) return;
    let cfg;
    try {
        cfg = JSON.parse(raw);
    } catch {
        return; // JSON 坏了不猜，交给 preline 自己报错
    }
    const next = normalizeConfig(cfg);
    if (next !== cfg) el.setAttribute("data-hs-datepicker", JSON.stringify(next));
}


/**
 * 给日历浮层补上「时间选择」控件。⚠️ 别指望 preline 的 mode: 'custom-select' —— 这里直接往 vanilla 的 layouts 里补 ControlTime 组件。
 * @param {object} cal vanilla 实例
 * @returns {boolean} 是否真的补过（补过 = 触发了一次重绘）
 */
function ensureTimeControl(cal) {
    try {
        if (!cal || !cal.layouts) return false;
        if (!cal.selectionTimeMode) return false; // 没要时间 → 不动

        // 「改时间也要更新输入框」——preline 只在选日期时写值。⚠️ 放在最前面：即便布局早就补过了，这个钩子也必须挂上。
        hookTimeChange(cal, cal.context && cal.context.inputElement);

        let changed = false;
        ["default", "multiple"].forEach((type) => {
            const layout = cal.layouts[type];
            if (typeof layout === "string" && layout && layout.indexOf("<#ControlTime />") === -1) {
                cal.layouts[type] = layout + "\n<#ControlTime />";
                changed = true;
            }
        });
        if (!changed) return false;

        // 重绘：set() 会按新布局把整个浮层重画一遍；selectedDates 原样带回 → 选中态不变。
        // ⚠️ reset 标志不能省：少了它 vanilla 会因为「日历还没展开过」而跳过这次重绘（看着像「补丁没生效」）
        const dates = (cal.context && cal.context.selectedDates) || [];
        if (typeof cal.set === "function") {
            cal.set({ selectedDates: dates }, { year: true, month: true, dates: true, time: true, locale: false });
        }
        hookTimeChange(cal, cal.context && cal.context.inputElement);
        return true;
    } catch (e) {
        return false;
    }
}

/**
 * 在 preline 的集合里找「这个 input」对应的条目（从后往前 = 取最新的那条）。
 * ⚠️ 不能直接用 HSDatepicker.getInstance(id) —— 它取的是第一条匹配项。
 */
function findDatepickerEntry(input) {
    if (!input) return null;
    const coll = (typeof window !== "undefined" && window.$hsDatepickerCollection) || [];
    let fallback = null;
    for (let i = coll.length - 1; i >= 0; i--) {
        const entry = coll[i];
        const inst = entry && entry.element;
        if (!inst || inst.el !== input) continue;
        if (!fallback) fallback = entry;
        // ⚠️ 优先要「input 还在 DOM 里」的那条 —— 同一 input 重复渲染过时，集合里会留着旧的（已从 DOM 摘掉）条目，拿到它 = 拿到一个死实例。
        if (typeof document === "undefined" || document.body.contains(inst.el)) return entry;
    }
    return fallback;
}

/** 给某个 input 对应的日历实例补时间控件（找不到实例就静默跳过）。 */
function patchTimeControlOf(input) {
    try {
        const entry = findDatepickerEntry(input);
        const inst = entry && (entry.element || entry);
        const cal = inst && inst.vanillaCalendar;
        if (!cal) return false;
        return ensureTimeControl(cal);
    } catch (e) {
        return false;
    }
}

/** 确保 lodash + VanillaCalendarPro.js + vanilla-calendar-pro.css 都可用（任一失败整体 reject）。 */
function ensureDeps(assets) {
    // ⚠️ 原先这里还有个 `window.__laDatepickerAssets` 覆盖钩子 —— **全仓没有任何写入方**（死钩子）→ 已删。
    const a = { ...DEFAULT_ASSETS, ...(assets || {}) };
    return Promise.all([
        loader.ensureScript("_", a.lodash),
        loader.ensureScript("VanillaCalendarPro", a.vanillaCalendarProJs),
        loader.ensureCss(a.vanillaCalendarProCss, "data-datepicker-css"),
    ]).then(() => a);
}


function autoScanDeclarative() {
    if (typeof document === "undefined") return;

    /**
     * scan 分两阶段：阶段 1（SYNC）只标 bound 防重复处理；阶段 2（ASYNC）ensureDeps 懒加载 vendor（保证首次点开 picker 前依赖已到位）。
     * isDynamicInsert：初始页面 = false；动态插入 = true。
     */
    function scan(root, isDynamicInsert = false) {
        const nodes = (root || document).querySelectorAll("[data-hs-datepicker]:not([data-datepicker-bound])");
        if (!nodes.length) return;

        nodes.forEach((el) => {
            el.dataset.datepickerBound = "1";
            applyConfigToAttr(el); // ⚠️ 必须在 preline autoInit 读属性**之前**改完（locale + 主题）
            bridgeValueChanges(el); // ⚠️ 让「日历改了值」派发冒泡事件（见上方说明）
        });

        // 阶段 1.5（动态插入专用）：sync autoInit 新元素
        if (isDynamicInsert && typeof HSStaticMethods !== "undefined" && HSStaticMethods.autoInit) {
            HSStaticMethods.autoInit(["datepicker"]);
        }

        // 阶段 2：async 懒加载 vendor
        ensureDeps()
            .then(() => {
                // ⚠️ vendor 是懒加载的 → preline 自己的 autoInit（DOMContentLoaded 时）可能错过这批元素 → 这里补跑一次（preline 的 autoInit 自带「集合里已有就不重复初始化」的去重）。
                if (typeof HSStaticMethods !== "undefined" && HSStaticMethods.autoInit) {
                    HSStaticMethods.autoInit(["datepicker"]);
                }
                // ⚠️ datetime 的「时间控件」必须在这之后补 —— 实例这时才有（见 ensureTimeControl）。
                nodes.forEach((el) => patchTimeControlOf(el));
            })
            .catch((err) => console.error("[datepicker.js]", err));

        // 兜底：用户先点开了日历（实例已建、但上面那次 async 还没回来）→ 聚焦时再补一次。ensureTimeControl 幂等（占位符已在就不重复补、不重复重绘）。
        nodes.forEach((el) => {
            if (el.dataset.laTimePatched === "1") return;
            el.dataset.laTimePatched = "1";
            el.addEventListener("focus", () => patchTimeControlOf(el), { once: false });
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => scan());
    } else {
        scan();
    }

    // 监听动态插入（modal / drawer 里塞进来的 datepicker）
    if (typeof MutationObserver !== "undefined") {
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches && n.matches("[data-hs-datepicker]")) {
                        scan(n.parentNode || document, true);
                    }
                    if (n.querySelectorAll) {
                        const inner = n.querySelectorAll("[data-hs-datepicker]:not([data-datepicker-bound])");
                        if (inner.length) scan(n, true);
                    }
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}


let _uid = 0;
function uniqueId() {
    _uid += 1;
    return `la-datepicker-${Date.now().toString(36)}-${_uid}`;
}

/**
 * 工厂：返回一个 datepicker 控制器实例。
 *   createDatepicker({name, value, disabled, readonly, required, extend}) → dp.render(container, {onChange}) / dp.setValue('2026-12-31') / dp.getValue() / dp.setExtend({...}) / dp.destroy()
 */
export function createDatepicker(opts = {}) {
    const cfg = {
        name: opts.name || "date",
        value: opts.value ?? null,
        disabled: opts.disabled ?? false,
        readonly: opts.readonly ?? false,
        required: opts.required ?? false,
        extend: opts.extend || {},
        assets: opts.assets || null,
    };

    let rootEl = null;
    let hsInstance = null; // preline 集合里的**条目**（{ id, element }），真正的实例在 .element 上
    let pendingValue; // 实例还没就绪时先记下的值（见 setValue）

    /**
     * 取 preline 的日期选择器实例。⚠️ HSDatepicker.getInstance(el, true) 返回的是集合条目（{ id, element }），真正的插件实例在 entry.element 上 —— 拿条目当实例用，instance.destroy / instance.vanillaCalendar 全是 undefined（静默失效）。
     */
    function datepickerInstance() {
        if (!hsInstance) return null;
        return hsInstance.element || hsInstance;
    }

    /** 构造 data-hs-datepicker JSON（透传 extend + 合并控件状态）。 */
    function buildHsConfig() {
        const merged = {
            ...cfg.extend,
            // disabled 走 HTML attr，不进 JSON（HSDatepicker 读 attr）
        };
        // ⚠️ preline 默认 dateMin = 今天 → 过去的日期选不了。声明式组件与这里同口径（否则同一个字段，声明式能选过去、命令式不能）。调用方自己写了就不动。
        if (!merged.dateMin) merged.dateMin = "1970-01-01";
        return normalizeConfig(merged); // locale + 主题一起归一
    }

    /** 程序化生成 datepicker markup（input.hs-datepicker + 日历图标）。 */
    function buildMarkup() {
        const wrap = document.createElement("div");
        wrap.innerHTML = `
<div class="relative">
    <input
        id="f-${escapeHtml(cfg.name)}"
        name="${escapeHtml(cfg.name)}"
        type="text"
        placeholder="${__("common.ui.select_date")}"
        readonly
        ${cfg.disabled ? "disabled" : ""}
        ${cfg.readonly ? "readonly" : ""}
        ${cfg.required ? "required" : ""}
        value="${escapeHtml(cfg.value ?? "")}"
        data-hs-datepicker='${escapeHtml(JSON.stringify(buildHsConfig()))}'
        data-fc-upload-name="${escapeHtml(cfg.name)}"
        class="hs-datepicker py-3 px-4 pl-9 block w-full leading-none border border-line rounded text-sm focus:border-primary focus:ring-primary/20 disabled:opacity-50 disabled:pointer-events-none" />
    <svg class="absolute left-2 top-1/2 -translate-y-1/2 size-4 text-faint pointer-events-none shrink-0"
         fill="none" stroke="currentColor" stroke-width="2"
         viewBox="0 0 24 24" stroke-linecap="round" stroke-linejoin="round"
         aria-hidden="true">
        <path d="M8 7V3m8 4V3M3 11h18M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z"></path>
    </svg>
</div>`;
        return wrap.firstElementChild;
    }

    /** 渲染完整 UI 到指定容器，返回 init Promise。 */
    async function render(container, callers = {}) {
        // ⚠️ 幂等：同一个实例被 render 两次时，第二次不能再多塞一个 input —— 两个 input 抢同一个 id → 框架按 id 找 preline 实例就找不到了（实例句柄变 null → setValue / setExtend / destroy 全部静默失效）。重复渲染时先把上一个拆掉再重建。
        if (rootEl) {
            const old = datepickerInstance();
            if (old && typeof old.destroy === "function") {
                try {
                    old.destroy();
                } catch (_) {
                    /* ignore */
                }
            }
            if (rootEl.parentNode) rootEl.parentNode.removeChild(rootEl);
            rootEl = null;
            hsInstance = null;
        }

        rootEl = buildMarkup();
        rootEl.id = rootEl.id || uniqueId();
        container.appendChild(rootEl);

        // ⚠️ 同样要桥接「值变了」—— 否则下面的 onChange 回调永远不触发（preline 不派发 change）
        const bridgedInput = rootEl.querySelector("input.hs-datepicker");
        if (bridgedInput) bridgeValueChanges(bridgedInput);

        await ensureDeps(cfg.assets);

        if (typeof HSStaticMethods !== "undefined" && HSStaticMethods.autoInit) {
            HSStaticMethods.autoInit(["datepicker"]);
        }
        // ⚠️ 按 input 的 id 找实例（包裹它的 div 不是 preline 管的元素）；⚠️ 且多半还找不到 —— preline 的 autoInit 挂在 window 的 'load' 上，命令式渲染在页面加载完成前跑 → 集合还是空的 ⇒ 找不到就自己建一个，少了这一步 setValue / setExtend / destroy 全部静默失效
        if (typeof HSDatepicker !== "undefined" && bridgedInput) {
            hsInstance = ensureDatepickerInstance(bridgedInput);
        }

        // ⚠️ datetime 的「时间控件」：preline 的模板里没有 <#ControlTime /> 占位符 → 时间区根本不渲染（只能选日期、选不了时间）→ 这里补上并重绘一次。
        patchTimeControlOf(bridgedInput);

        // ⚠️ setValue 可能在 render 完成之前被调用（配置还没加载完）→ 那时实例还没就绪 → 值先记下来，实例就绪后补上（否则「输入框有值、日历没选中」）。
        if (pendingValue !== undefined) {
            const v = pendingValue;
            pendingValue = undefined;
            applyValue(v);
        }

        if (hsInstance && callers.onChange) {
            // preline HSDatepicker 在 value 变化时派发 change 事件
            const input = rootEl.querySelector("input.hs-datepicker");
            if (input) {
                input.addEventListener("change", () => {
                    callers.onChange(getValue());
                });
            }
        }

        return hsInstance;
    }

    /**
     * 设置当前值（字符串格式由 extend.dateFormat 决定）。
     * ⚠️ 只写 input.value 的话，日历自己不知道 —— vanilla 的选中态存在实例里，不在 input 上 → 打开弹窗还是旧的那天（看着像「setValue 没生效」）→ 同步写回日历的 selectedDates（区间传数组即可）。
     */
    function setValue(val) {
        if (!rootEl) {
            pendingValue = val;
            return;
        } // 还没 render → 先记下
        applyValue(val);
    }

    /**
     * 拿到「这个 input」对应的 preline 实例（拿不到就自己建一个）。
     * ⚠️ 不能只靠闭包里的 hsInstance —— 它是 render() 时记下的，页面若被重复渲染 / 实例被换掉，它就指向一个死实例 → 每次都按 input 现查；查不到就地建一个（HSDatepicker 构造即初始化）。
     */
    function ensureDatepickerInstance(input) {
        let entry = hsInstance && hsInstance.element && hsInstance.element.el === input ? hsInstance : null;
        entry = entry || findDatepickerEntry(input);
        if (entry) return entry;
        if (typeof HSDatepicker !== "undefined" && input) {
            try {
                new HSDatepicker(input); // eslint-disable-line no-new
            } catch (_) {
                /* ignore */
            }
            entry = findDatepickerEntry(input);
        }
        return entry;
    }

    /**
     * 把值写进输入框 + 同步到日历（真正干活的那一步）。
     * ⚠️ 日历实例可能还没就绪（render 还在等 vendor 加载）→ 这时只写输入框，日历那份记在 pendingValue 里，实例就绪后由 render() 补上（否则「输入框有值、日历没选中」—— 看着像 setValue 没生效）。
     */
    function applyValue(val) {
        cfg.value = val;
        const input = rootEl && rootEl.querySelector("input.hs-datepicker");
        if (input) {
            // 数组 = 一段区间 → 用 ', ' 拼（跟 preline 的 itemsSeparator 一致）
            input.value = Array.isArray(val) ? val.join(", ") : (val ?? "");
            input.dispatchEvent(new Event("change", { bubbles: true }));
        }
        const inst = ensureDatepickerInstance(input);
        const cal = inst && inst.element && inst.element.vanillaCalendar;
        if (cal && typeof cal.set === "function") {
            pendingValue = undefined;
            const dates = Array.isArray(val) ? val : val ? [val] : [];
            try {
                // ⚠️ 第二个参数（reset 标志）不能省 —— 少了它 vanilla 会因为「日历还没展开过（fullLayout 为假）」而跳过这次重绘 → 看着像「setValue 没生效」（值写进去了，格子却没高亮）。
                cal.set({ selectedDates: dates }, { year: true, month: true, dates: true, time: true, locale: false });
            } catch (_) {
                /* ignore */
            }
            ensureTimeControl(cal); // datetime：布局里补时间控件的占位符（幂等）
        } else {
            pendingValue = val; // 日历还没就绪 → 记下
        }
    }

    /** 读取当前值（字符串或 null）。 */
    function getValue() {
        if (!rootEl) return null;
        const input = rootEl.querySelector("input.hs-datepicker");
        return input ? input.value || null : null;
    }

    /**
     * 动态合并 extend 配置（dateMin / dateMax / selectionDatesMode …）。
     * ⚠️ 光改 data-hs-datepicker 属性没用 —— 日历实例早把 options 存下来了，不会重读；而且属性还得写在 input 上（写在包裹它的 div 上完全无效）⇒ 两条路一起走：① 属性写回 input（下次重建 destroy → autoInit 时用的是它）；② 让 vanilla 自己重算（calendar.set(options) 会重算可选范围并重绘）—— 比「销毁重建」温和得多：不会把 input 换掉，监听器与值桥接都不丢。
     */
    function setExtend(newExtend) {
        cfg.extend = { ...cfg.extend, ...newExtend };
        if (!rootEl) return;

        const input = rootEl.querySelector("input.hs-datepicker");
        if (input) {
            input.setAttribute("data-hs-datepicker", JSON.stringify(buildHsConfig()));
        }

        const inst = datepickerInstance();
        const cal = inst && inst.vanillaCalendar;
        if (cal && typeof cal.set === "function") {
            try {
                // ⚠️ 同 setValue：第二个参数（reset 标志）不能省，否则日历没展开过时会跳过重绘。
                cal.set(normalizeConfig({ ...cfg.extend }), {
                    year: true,
                    month: true,
                    dates: true,
                    time: true,
                    locale: true,
                });
            } catch (_) {
                /* ignore */
            }
            // ⚠️ 动态加上「要时间」（selectionTimeMode）时 → 布局里得补上时间控件的占位符。
            ensureTimeControl(cal);
            return;
        }

        // 还没有日历实例（尚未初始化）→ 退回「销毁重建」：preline 的 autoInit 会跳过已初始化的元素，必须先 destroy 再 autoInit。
        if (inst && typeof inst.destroy === "function") {
            try {
                inst.destroy();
            } catch (_) {
                /* ignore */
            }
        }
        const fresh = rootEl.querySelector("input.hs-datepicker");
        if (fresh) {
            fresh.setAttribute("data-hs-datepicker", JSON.stringify(buildHsConfig()));
        }
        if (typeof HSStaticMethods !== "undefined" && HSStaticMethods.autoInit) {
            HSStaticMethods.autoInit(["datepicker"]);
        }
        hsInstance = typeof HSDatepicker !== "undefined" && fresh ? findDatepickerEntry(fresh) : null;
        patchTimeControlOf(fresh); // 重建后补时间控件（datetime）
    }

    /** 销毁（移除 DOM + 释放 preline 实例 + 移除挂在 body 上的日历浮层）。 */
    function destroy() {
        const inst = datepickerInstance();
        if (inst && typeof inst.destroy === "function") {
            // ⚠️ 必须用真正的实例（集合条目的 .element）—— 日历浮层是 vanilla 挂在 body 上的，不销毁它就留在页面上（泄漏）。
            try {
                inst.destroy();
            } catch (_) {
                /* ignore */
            }
        }
        if (rootEl && rootEl.parentNode) {
            rootEl.parentNode.removeChild(rootEl);
        }
        rootEl = null;
        hsInstance = null;
    }

    return {
        config: cfg,
        render,
        setValue,
        getValue,
        setExtend,
        destroy,
        ensureDeps: () => ensureDeps(cfg.assets),
    };
}

// 入口：import 时自 scan（声明式 auto-init）

autoScanDeclarative();

/**
 * 组件 API（默认导出）—— 组件不挂 window：mod JS 由框架用 import(绝对URL) 动态加载，处于另一套模块图，import 不到框架的 lib ⇒ 组件统一由框架注入（Admin.libs.* / Web.libs.*），不让 mod 自己去 import。
 */
export const datepicker = {
    createDatepicker,
};

export default datepicker;
