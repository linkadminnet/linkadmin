/*!
 * select.js — linkadmin 统一 select 库（preline 5 HSSelect）· 声明式 only:<select data-hs-select> → import 自 scan → autoInit 接管。
 * ⚠️ floating-ui 按需加载：只有 dropdownScope: "window" 的 select 才需要它（见 requiresFloatingUi）。
 */

import { createVendorLoader } from "../core/vendor-loader.js";

const DEFAULT_ASSETS = {
    floatingUiCore: "/static/ext/floating-ui/floating-ui.core.umd.min.js",
    floatingUiDom: "/static/ext/floating-ui/floating-ui.dom.umd.min.js",
};

const LOAD_STATE = { floatingUiCore: null, floatingUiDom: null };

const loader = createVendorLoader("select.js", LOAD_STATE);

/**
 * 确保 floating-ui.core + floating-ui.dom 都加载完成。
 * ⚠️ 必须**串行**加载 —— floating-ui.dom 的 UMD 工厂执行时读全局 `FloatingUICore`，而动态插入的 script 不保证执行顺序 → dom 先跑 → core 是 undefined。
 */
let DEPS_PROMISE = null;
function ensureDeps(assets) {
    if (DEPS_PROMISE) return DEPS_PROMISE;
    // ⚠️ 原先这里还有个 window.__laSelectAssets 覆盖钩子 —— 全仓没有任何写入方（死钩子）→ 已删。要改资源路径请直接传 assets 参数
    const a = { ...DEFAULT_ASSETS, ...(assets || {}) };
    DEPS_PROMISE = loader
        .ensureScript("FloatingUICore", a.floatingUiCore)
        .then(() => loader.ensureScript("FloatingUIDOM", a.floatingUiDom))
        .then(() => a)
        .catch((err) => {
            DEPS_PROMISE = null;
            throw err;
        });
    return DEPS_PROMISE;
}

// ★ HS_SELECT_COMMON_CLASSES 用语义 class（la-select-*）而非内联 Tailwind 工具类 —— 本库 admin / web 共用而两端视觉语言不同 → 颜色由 select.css 的同名主题 token 决定

const HS_SELECT_COMMON_CLASSES = {
    wrapperClasses: "la-select-wrapper",
    toggleClasses: "la-select-toggle",
    dropdownClasses: "la-select-dropdown",
    optionClasses: "la-select-option",
    optgroupClasses: "la-select-optgroup",
    searchWrapperClasses: "la-select-search-wrap",
    searchClasses: "la-select-search",
    searchNoResultClasses: "la-select-empty",
    tagsItemClasses: "la-select-tag",
    // ⚠️ tags 模式的那个 input 走的是另一个配置键（tagsInputClasses）—— searchClasses 只管下拉面板里的搜索框 → 不给这个键，tags 的输入框就是浏览器原生的裸框
    tagsInputClasses: "la-select-tags-input",
};

/** 库级默认值;空值 option 必须可选中,否则选了具体项就回不到「全部」 */
const HS_SELECT_DEFAULTS = {
    optionAllowEmptyOption: true,
};

/** class 型配置的 key —— 「**追加**」不是「替换」：整体替换掉 `la-select-wrapper` → 组件基础样式没了 → 一律「库基类 + 页面追加」 */
const HS_SELECT_CLASS_KEYS = [
    "wrapperClasses",
    "toggleClasses",
    "dropdownClasses",
    "optionClasses",
    "optgroupClasses",
    "searchWrapperClasses",
    "searchClasses",
    "searchNoResultClasses",
    "tagsItemClasses",
    "tagsInputClasses",
];

/*
 * ⚠️ 不用 preline 的 `dropdownScope: "window"`（它把下拉挂到 body 用 Floating UI 定位）—— 本仓改为自己 portal + 算定位（见 portalDropdown）。
 */

/** 下拉与 toggle 的间距（px）。 */
const DROPDOWN_GAP = 6;

/** 已 portal 的实例（滚动 / 缩放时统一重新定位）。 */
const PORTALED = [];

/**
 * 点下拉 / 触发器以外的地方 → 关掉**所有**打开着的下拉（preline 本版没有这个行为）。
 * ⚠️ 一个 document 级委托，不是每实例一个监听 —— 实例随元素被摘走时监听会一起泄漏。
 */
let outsideBound = false;
function bindOutsideDelegate() {
    if (outsideBound || typeof document === "undefined") return;
    outsideBound = true;
    document.addEventListener(
        "pointerdown",
        (e) => {
            const t = e.target;
            PORTALED.forEach(({ inst }) => {
                if (!inst.isOpened?.()) return;
                const reference = inst.toggle || inst.wrapper;
                if (inst.dropdown?.contains(t) || reference?.contains(t) || inst.wrapper?.contains(t)) return;
                inst.close();
            });
        },
        true
    );
}

/** 回收已脱离文档的实例：摘监听、删 body 下的孤儿下拉、从 PORTALED 里 splice。 */
function sweepPortaled() {
    for (let i = PORTALED.length - 1; i >= 0; i--) {
        const inst = PORTALED[i].inst;
        if (inst?.el?.isConnected) continue;
        inst?.__laPortalCleanup?.();
        inst?.dropdown?.remove();
        PORTALED.splice(i, 1);
    }
}

/**
 * 把某个 select 的下拉搬到 body 并接管定位。
 * @param {object} inst preline 的 HSSelect 实例
 * @returns {object|null} 处理后的实例；拿不到（还没初始化）返回 null
 */
function portalDropdown(inst) {
    if (!inst || !inst.dropdown) return null;

    const dropdown = inst.dropdown;
    if (dropdown.dataset.laPortaled === "1") return inst;

    // tags 模式 preline **不生成 toggle** → 用 wrapper 当定位参照
    const reference = inst.toggle || inst.wrapper;
    if (!reference) return null;

    dropdown.dataset.laPortaled = "1";
    // preline 的 parent-scope 定位类（absolute + top-full）—— 位置由我们自己算
    dropdown.classList.remove("absolute", "top-full");

    /** 按参照元素的位置摆下拉（宽度对齐 toggle；下方不够就翻到上面）。 */
    const place = () => {
        const r = reference.getBoundingClientRect();
        if (!r.width) return; // 参照不可见（隐藏的字段等）→ 不动

        /* ⚠️ 必须摘掉 preline 的方位 class —— 它在「下方空间不够」时会加 bottom-full（bottom: 100%）。
   下拉已经 portal 到 body、位置由我们自己算，一旦 top（我们写的行内样式）和 bottom: 100%（class）同时存在 → 上下都定、height 为空 → 高度被压成一条 10px 的缝 → 下拉看着像「被表单挡住」。 */
        dropdown.classList.remove("top-full", "bottom-full");
        dropdown.style.bottom = "";

        const h = dropdown.offsetHeight || 0; // 关闭时为 0
        const spaceBelow = window.innerHeight - r.bottom;
        const flipUp = h > 0 && spaceBelow < h + DROPDOWN_GAP && r.top > h + DROPDOWN_GAP;

        dropdown.style.position = "absolute";
        /* ⚠️ margin 用 !important —— preline 的 recalculateDirection() 会写 marginTop/marginBottom
           （它按「上下方向」算的，我们自己管方向）→ 普通内联样式会被它顶掉。 */
        dropdown.style.setProperty("margin", "0", "important");
        /* 面板至少与「最长选项」同宽（选框被网格格子夹窄时，长选项在面板里仍能看全），但不出视口右缘 */
        const toggleW = inst.toggle ? inst.toggle.clientWidth : r.width;
        const sel = inst.el?.tagName === "SELECT" ? inst.el : inst.wrapper?.querySelector("select");
        const want = parseInt(sel?.dataset?.laSelectMinWidth || "0", 10) || 0;
        const maxW = window.innerWidth - r.left - 12;
        dropdown.style.width = Math.max(toggleW, Math.min(want, maxW)) + "px";
        dropdown.style.left = r.left + window.scrollX + "px";
        dropdown.style.top = (flipUp ? r.top - h - DROPDOWN_GAP : r.bottom + DROPDOWN_GAP) + window.scrollY + "px";
    };

    document.body.appendChild(dropdown);

    /* ⚠️ append 之后立刻摆一次（修「点 select 时页面顶部闪一下」）：面板搬到 body 的那一刻没有 left/top ⇒ position:absolute 落在文档流的位置（body 末尾 ≈ 视口顶部）⇒ 盖住顶栏闪一下；
   而 preline 的 open() 两帧之后才调 place() ⇒ 先摆一次（关闭时 offsetHeight=0 ⇒ top = 参照底边，位置就对），open 之后再摆一次算「下方不够就往上翻」。 */
    place();

    /* ⚠️ preline 的方向重算必须空转 —— 它按「上下空间」加方位 class（见 place() 的注释），而下拉已经 portal 到 body、方向由我们自己算 → 它一插手就会把下拉压成一条缝。
   preline 自己在滚动时会（防抖 150ms）调它 → 空转掉，免得滚动后又被压扁。 */
    inst.recalculateDirection = () => {};

    // 打开时定位：preline 的 open() 内部用 setTimeout 做展开动画 → 下一帧再摆
    const origOpen = inst.open.bind(inst);
    inst.open = function (...args) {
        /* 兜底：搜索框若被别的逻辑当成「隐藏字段」禁用了（见 shared/form/form.js 的 excludeHiddenInputs），这里放开 ——
           否则 preline 打开时的 search.focus() 是空操作，表现为「搜索没反应」。 */
        const searchEl = dropdown.querySelector("input");
        if (searchEl?.disabled) {
            searchEl.disabled = false;
            searchEl.removeAttribute("data-parsley-excluded");
        }
        const ret = origOpen(...args);
        requestAnimationFrame(() => requestAnimationFrame(place));
        return ret;
    };

    /*
 * ⚠️ 下拉搬出 wrapper 之后，preline 挂在 wrapper 上的键盘处理够不到搜索框（焦点在 body 下的下拉里）：方向键 / 回车 / ESC 全部失灵，preline 本版也没有「点外部关闭」→ 表现为「搜索完选不了 / 下拉关不掉」；这里按 preline 的同一套 class（hs-select-option-highlighted）补齐。
 */
    const optionEls = () =>
        Array.from(dropdown.querySelectorAll("[data-value]")).filter(
            (el) =>
                !el.classList.contains("hidden") &&
                !el.classList.contains("disabled") &&
                el.getAttribute("data-value") !== ""
        );

    const highlight = (el) => {
        dropdown
            .querySelector(".hs-select-option-highlighted")
            ?.classList.remove("hs-select-option-highlighted");
        if (!el) return;
        el.classList.add("hs-select-option-highlighted");
        el.scrollIntoView({ block: "nearest" });
    };

    const onKeydown = (e) => {
        if (!inst.isOpened()) return;
        const opts = optionEls();

        if (e.key === "Escape") {
            e.preventDefault();
            e.stopPropagation();
            inst.close(true);
            return;
        }

        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
            e.preventDefault();
            e.stopPropagation();
            if (!opts.length) return;
            const cur = dropdown.querySelector(".hs-select-option-highlighted");
            const idx = cur ? opts.indexOf(cur) : -1;
            const next = e.key === "ArrowDown" ? (idx + 1) % opts.length : (idx - 1 + opts.length) % opts.length;
            /* 焦点留在搜索框里 —— 还能接着打字；只挪高亮。 */
            highlight(opts[next]);
            return;
        }

        if (e.key === "Enter") {
            e.preventDefault();
            e.stopPropagation();
            /* 没高亮就选第一条可见项 → 「打字 → 回车」直接选中。 */
            const target = dropdown.querySelector(".hs-select-option-highlighted") || opts[0];
            if (target) target.click();
        }
    };
    dropdown.addEventListener("keydown", onKeydown);

    /* 点外部关闭走 document 级委托（bindOutsideDelegate）—— 不再每实例挂一个捕获期监听。 */
    bindOutsideDelegate();

    /* 搜索过滤会改下拉高度 → 重新摆一次（否则上翻的下拉筛完会悬在半空）。 */
    const onSearch = () => requestAnimationFrame(place);
    dropdown.addEventListener("input", onSearch);

    inst.__laPortalCleanup = () => {
        dropdown.removeEventListener("keydown", onKeydown);
        dropdown.removeEventListener("input", onSearch);
    };

    PORTALED.push({ inst, place });
    return inst;
}

/**
 * 把「wrapper 最小宽」落到 preline 生成的 wrapper 上（声明方写在 select 的 data-la-select-wrapper-width）—— ⚠️ 必须落 wrapper：.la-select-inline 的 CSS 写死 min-width: 8rem，只改隐藏的原生 select 不起作用（可见的触发器宽度由 wrapper 决定）。
 * @param {object} inst preline 的 HSSelect 实例
 */
function applyWrapperWidth(inst) {
    const sel = inst?.el;
    const wrapper = inst?.wrapper;
    if (!sel || !wrapper) return;
    const w = parseInt(sel.dataset?.laSelectWrapperWidth || "0", 10) || 0;
    if (w > 0) wrapper.style.minWidth = w + "px";
}

/** 把页面上已初始化的 select 全部 portal 化（幂等）。 */
function portalizeAll() {
    sweepPortaled();
    const collection = window.$hsSelectCollection || [];
    collection.forEach((c) => {
        const inst = c?.element;
        if (!inst || !inst.el || !inst.el.isConnected) return;
        applyWrapperWidth(inst);
        portalDropdown(inst);
    });
}

/** 页面滚动 / 缩放 → 把打开着的下拉重新摆一次（顺带回收已脱离文档的实例）。 */
function repositionOpenDropdowns() {
    sweepPortaled();
    PORTALED.forEach(({ inst, place }) => {
        if (inst.isOpened && inst.isOpened()) place();
    });
}

/**
 * 把公共类合并进每个 <select data-hs-select> 的 JSON（必须在 autoInit 之前调用）。
 * ⚠️ `data-hs-select` 的值必须是 JSON **对象** —— 空数组 `@json([])` 渲染出 "[]" → class 被挂成数组的具名属性 → stringify 时全丢。
 */
function mergeCommonClasses(root = document) {
    root.querySelectorAll("select[data-hs-select]").forEach((select) => {
        try {
            const raw = select.getAttribute("data-hs-select");
            let opts = {};
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) {
                    opts = parsed;
                }
            }
            const merged = Object.assign({}, HS_SELECT_DEFAULTS, opts);
            HS_SELECT_CLASS_KEYS.forEach((key) => {
                const base = HS_SELECT_COMMON_CLASSES[key];
                if (!base) return;
                const cur = opts[key] || "";
                /* ⚠️ 幂等 —— merge 会对已接管的 select 再跑一遍（见 scan()），不判重就会把基类拼成 "la-select-wrapper la-select-wrapper …"。
   ⚠️ 判重按整词（空格切分），不用 includes —— 否则含基类子串的自定义类会被误判成「已有」。 */
                const has = cur.split(/\s+/).includes(base);
                merged[key] = !cur ? base : has ? cur : `${base} ${cur}`;
            });
            select.setAttribute("data-hs-select", JSON.stringify(merged));

            /*
             * tags 模式标记 —— preline 在 tags 模式下**不生成 toggle**，标签和搜索框直接挂在 wrapper 上 → wrapper 自己就是那个「输入框」。
             */
            if (merged.mode === "tags") {
                select.setAttribute("data-select-mode", "tags");
            }
        } catch (_) {
            /* 忽略解析失败的 select */
        }
    });
}

/**
 * 这个 select 是不是构造期就需要 floating-ui？—— ⚠️ 只有 dropdownScope: "window" 才需要（preline 只在 window scope 下才调 buildFloatingUI()，那条路径下它把下拉挂到 body 并用 Floating UI 算位置）；mode: "tags" 不需要（tags 只是「多选标签」的输入形态，定位仍走 parent scope）；本仓默认 scope = parent 且刻意不用 window（下拉由框架自己 portal + 算位置，见 portalDropdown）。
 * ⇒ 绝大多数页面根本用不到 floating-ui ⇒ 别无条件加载（每个含 select 的文档都白拉 core + dom 两个文件；后台的 tab / 弹窗各是一个文档 → 同一文件在 Network 面板里反复出现）。
 */
function requiresFloatingUi(el) {
    try {
        const cfg = JSON.parse(el.getAttribute("data-hs-select") || "{}");
        if (!cfg || typeof cfg !== "object" || Array.isArray(cfg)) return false;
        return cfg.dropdownScope === "window";
    } catch {
        return false;
    }
}

function autoScanDeclarative() {
    if (typeof document === "undefined") return;

    /**
 * scan 分两阶段：阶段 1（SYNC）mergeCommonClasses() 必须早于 preline.autoInit()（否则渲染出无样式组件）；阶段 1.5（ASYNC）只有 dropdownScope=window 的 select 才 ensureDeps() 懒加载 floating-ui；动态插入时须显式 autoInit(['select'])。
 */
    function scan(root, isDynamicInsert = false) {
        /*
 * ⚠️ merge 必须覆盖全文档，不能只 merge 本 root —— preline 的 autoInit() 接管的是全文档里所有 select；只 merge 本 root 的话，同一批里别的 select 会带着「没 merge 过的」wrapperClasses 被接管 → wrapper 缺 la-select-wrapper → 下拉宽度/样式全歪（且零报错）
 */
        mergeCommonClasses(document);

        const nodes = (root || document).querySelectorAll("select[data-hs-select]:not([data-select-bound])");
        if (!nodes.length) return;

        nodes.forEach((el) => {
            el.dataset.selectBound = "1";
        });

        /* 阶段 1.5：需要 floating-ui 的 select（dropdownScope=window）—— preline **构造时**就要 FloatingUIDOM，拿不到就抛错 → 永不被接管。
         *   做法：先摘掉 data-hs-select 让全局 autoInit 跳过，等 floating-ui 到位后再挂回并 init。 */
        const deferred = [];
        Array.from(nodes).forEach((el) => {
            if (!requiresFloatingUi(el)) return;
            deferred.push({ el, cfg: el.getAttribute("data-hs-select") });
            el.removeAttribute("data-hs-select");
        });

        const initNow = () => {
            if (typeof HSStaticMethods !== "undefined" && HSStaticMethods.autoInit) {
                HSStaticMethods.autoInit(["select"]);
            }
            portalizeAll(); // ★ 下拉搬出裁剪容器（preline 接管之后才有实例）
        };

        if (deferred.length) {
            const restore = () => deferred.forEach(({ el, cfg }) => el.setAttribute("data-hs-select", cfg));
            ensureDeps()
                .then(() => {
                    restore();
                    initNow();
                })
                .catch((err) => {
                    console.error("[select.js]", err);
                    restore(); // 加载失败 → 照样把属性挂回去（至少让 preline 有机会接管）
                    initNow();
                });
            return;
        }

        if (isDynamicInsert) initNow();
        /* ⚠️ 不再无条件加载 floating-ui —— 只有 dropdownScope: "window" 的 select 才需要它（见 requiresFloatingUi）；原先这里无条件 ensureDeps() → 每个含 select 的文档都白拉 core + dom 两个文件，而后台的 tab / 弹窗各是独立文档 → 同一文件在 Network 面板里反复出现（用户管理页开一次弹窗 = 两遍）。 */
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => scan());
    } else {
        scan();
    }

    /* preline 自己在 window.load 时 autoInit(['select']) → 那之后才有实例可 portal。
       （首屏 scan 跑在 DOMContentLoaded，此时 preline 还没接管。） */
    if (typeof window !== "undefined") {
        if (document.readyState === "complete") {
            portalizeAll();
        } else {
            window.addEventListener("load", () => portalizeAll());
        }
        /* 缩放会改网格列数 → 格子宽度变了，下拉面板要重新摆一次 */
        window.addEventListener("resize", () => {
            repositionOpenDropdowns();
        });
        window.addEventListener("scroll", repositionOpenDropdowns, true);
    }

    if (typeof MutationObserver !== "undefined") {
        // 监听动态插入（modal / drawer 里的 select）
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches && n.matches("select[data-hs-select]")) {
                        scan(n.parentNode || document, true);
                    }
                    if (n.querySelectorAll) {
                        const inner = n.querySelectorAll("select[data-hs-select]:not([data-select-bound])");
                        if (inner.length) scan(n, true);
                    }
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}

autoScanDeclarative();

/*
 * 远端候选加载失败的提示 —— preline 只把请求结果派发成 DOM 事件，框架在这里翻译成人话；⚠️ 不加这一层 = 用户看到「搜索框能打字但永远搜不到」，零提示（403 的 HTML 错误页让 preline 的 res.json() 抛异常 → 只进 console）
 * ⚠️ 判据：p.error（fetch/解析失败）· p.data===null（信封 data 为 null = 403/未登录）· p.data.code!==0（没配 apiDataPart 时 data 是整个信封）；⚠️ 只对 HSSelect 有效 —— combobox（x-form.autocomplete）不派发这个事件。
 */
const remoteErrorHint = { lastAt: 0 };
document.addEventListener("requestCompleted.hs.select", (e) => {
    const p = e.detail?.payload || {};
    const code = p.data && typeof p.data === "object" && !Array.isArray(p.data) ? p.data.code : undefined;
    if (!p.error && p.data !== null && !(typeof code === "number" && code !== 0)) {
        return;
    }
    /* ⚠️ 打字时每个键都发一次请求 → 不限流会连弹一串 toast */
    const now = Date.now();
    if (now - remoteErrorHint.lastAt < 5000) return;
    remoteErrorHint.lastAt = now;
    const notify = window.Admin?.notify || window.Web?.notify;
    notify?.error(__("common.ui.failed_load_options"));
});

/**
 * 组件 API（默认导出）—— 组件**不挂 window**：mod 由框架 import(绝对URL) 动态加载（另一套模块图，import 不到框架 lib）⇒ 统一由 Admin.libs.* / Web.libs.* 注入。
 */
/**
 * 重建一个 select 的候选项 —— **只能换元素**，改 `<option>` 没用。
 * ⚠️ preline 的 HSSelect 在**构造时**把 `<option>` 快照进内部 selectOptions 数组。
 * @param {HTMLSelectElement} el    原生 select（被 preline 接管后它在 wrapper 里）
 * @param {Array<{value:string,label:string,selected?:boolean}>} options 新候选项
 * @returns {HTMLSelectElement|null} 新的 select 元素（旧元素连同 preline 实例一起被换掉）
 */
function rebuild(el, options = []) {
    if (!el) return null;

    const wrapper = el.parentElement; // preline 生成的 wrapper（还没接管 → 就是原来的父容器）
    const managed = !!wrapper?.classList.contains("la-select-wrapper");
    const cfg = el.getAttribute("data-hs-select") || "{}";

    /* 旧实例已 portal 的下拉挂在 body 上 —— 换掉元素前先摘掉，否则每重建一次就在 body 里留一块看不见的面板。
       （不能调 inst.destroy()：它按「下拉还在 wrapper 里」写的，portal 之后会抛错。） */
    const old = (window.$hsSelectCollection || []).find((c) => c?.element?.el === el)?.element;
    old?.__laPortalCleanup?.();
    if (old?.dropdown) old.dropdown.remove();
    for (let i = PORTALED.length - 1; i >= 0; i--) {
        if (PORTALED[i].inst === old) PORTALED.splice(i, 1);
    }

    const fresh = document.createElement("select");
    fresh.id = el.id;
    fresh.name = el.name;
    fresh.className = el.className;
    fresh.setAttribute("data-hs-select", cfg);
    // 其余属性原样带走（data-parsley-* / disabled …）
    for (const a of Array.from(el.attributes)) {
        if (["data-hs-select", "id", "name", "class"].includes(a.name)) continue;
        fresh.setAttribute(a.name, a.value);
    }
    // 标成「已绑定」→ 扫描时跳过它（:not([data-select-bound])），不会重复走 deferred / autoInit（挡不住 merge：mergeCommonClasses 本来就是全文档的）
    fresh.dataset.selectBound = "1";

    for (const o of options) {
        const opt = document.createElement("option");
        opt.value = o.value;
        opt.textContent = o.label;
        if (o.selected) opt.selected = true;
        fresh.appendChild(opt);
    }

    // ⚠️ 只有被 preline 接管时才换 wrapper —— 否则会把原来的父容器整块换掉
    (managed ? wrapper : el).replaceWith(fresh);

    /* 让 preline 接管新元素：autoInit(['select']) 会**跳过已在集合里的旧实例**，
       旧实例因元素脱离文档被过滤掉 → 只有新元素被初始化。 */
    if (window.HSStaticMethods?.autoInit) {
        window.HSStaticMethods.autoInit(["select"]);
    }
    portalizeAll(); // 新实例的下拉也要 portal（否则在 overflow-hidden 的面板里会被裁掉）

    return fresh;
}

export const select = {
    rebuild,

    /**
     * 改一个已被 preline 接管的 select 的值 —— **同时刷新 toggle 上的显示**。
     * ⚠️ preline 的 HSSelect **不监听原生 select 的 change** → 外部写 `sel.value = ''` 只改真实值，toggle 仍显示旧值 → 必须用 setValue()。
     */
    setValue: (el, val) => {
        if (!el) return;
        const inst = (window.$hsSelectCollection || []).find((c) => c?.element?.el === el)?.element;
        if (inst && typeof inst.setValue === "function") {
            inst.setValue(val);
            return;
        }
        el.value = val;
    },
};

export default select;
