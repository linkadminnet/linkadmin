/*!
 * shared/widgets/editor.js —— 富文本编辑器插件加载器（admin / web 两端共用）★ 编辑器的资源只有这一条加载路径：没有 .editor 元素的页面一个字节都不下载，出现匹配元素时才按 css → jsLibs → js 的顺序拉；init 失败 → 回滚 bound → 下一轮重试；未装 editor addon → 数组为空 → 全程 no-op
 * ⚠️ 逐字段参数：x-form.editor 的 preset + options → 场景预设 + 内联参数，在插件默认 options 之上覆盖（预设表由各 editor addon 在自己的 config.php 里声明）；两条跨插件契约：textarea 的 readonly / disabled → opts.readonly（adapter 翻译成编辑器的只读态）；required → 接管后摘掉原生校验（textarea 被隐藏后原生校验会卡住提交），改由提交前校验编辑器内容
 */

import { config } from "../core/config.js";
import { __ } from "../core/i18n.js";
import { createVendorLoader } from "../core/vendor-loader.js";

const cssPromises = new Map(); // css URL -> Promise（幂等 + 复用）
const adapterReady = new Map(); // editor name -> Promise<adapterFn>
const instances = new WeakMap(); // element -> adapter instance
const failBackoffMs = new Map(); // editor name -> 下次重试时间戳（避免失败后狂刷）
const FAIL_BACKOFF_DURATION_MS = 5000; // bind 失败后 5s 内不再重试

/** 与全仓 vendor loader **共享同一张脚本加载表**（vendor-loader.js 的模块级 Map）。 */
const loader = createVendorLoader("editor.js");

/**
 * 注入 <link rel="stylesheet"> —— 返回 Promise，样式表就绪后 resolve。
 * ⚠️ 幂等：同一 URL 只插一次（Map 记账），重复调用复用同一个 Promise；加载失败（404 / 断网）也 resolve —— 不让一张样式表卡死整个编辑器。
 */
function loadCss(urls) {
    return Promise.all(
        (urls ?? []).map((url) => {
            let p = cssPromises.get(url);

            if (!p) {
                p = new Promise((resolve) => {
                    const l = document.createElement("link");
                    l.rel = "stylesheet";
                    l.href = url;
                    l.setAttribute("data-editor-css-href", url);
                    l.onload = () => resolve();
                    l.onerror = () => resolve();
                    document.head.appendChild(l);
                });
                cssPromises.set(url, p);
            }

            return p;
        })
    );
}

/**
 * 顺序加载 JS：返回 Promise。
 * ⚠️ 去重走 vendor-loader 的共享加载表（按解析后的绝对 URL）—— jQuery 可能被别的 loader 先发起，共享表保证只插入 / 执行一次，后来的等前一个就绪。
 */
function loadScripts(urls) {
    return (urls ?? []).reduce((p, url) => p.then(() => loader.ensureScript(null, url)), Promise.resolve());
}

/**
 * 确保 adapter 已注册到 window.LinkAdminEditors.adapters[cfg.init || cfg.name]（没注册则先按序加载再校验）。
 * ⚠️ 顺序必须是 css → jsLibs → js（jsLibs 如 jQuery 必须先于主库）；css 与 js 并行拉但 init 前必须等 css 就绪 —— 否则样式后到会闪一下。
 */
async function ensureAdapter(cfg) {
    if (adapterReady.has(cfg.name)) return adapterReady.get(cfg.name);

    const css = loadCss(cfg.css);

    const p = Promise.all([
        css,
        loadScripts(cfg.jsLibs || []).then(() => loadScripts(cfg.js || [])), // 先 jQuery + bootstrap，再主库 + lang + adapter
    ]).then(() => {
        const fn = window.LinkAdminEditors?.adapters?.[cfg.init || cfg.name];
        if (typeof fn !== "function") {
            throw new Error(
                "Editor adapter missing: " +
                    (cfg.init || cfg.name) +
                    " " +
                    __("common.ui.addon_register_window_linkadmineditors", cfg.init || cfg.name)
            );
        }
        return fn;
    });

    adapterReady.set(cfg.name, p);
    return p;
}

/**
 * 逐元素的编辑器参数 —— 插件默认 options + 场景预设（preset）+ 内联参数（options）+ 框架契约键。
 * ★ 跨插件契约 readonly：textarea 的 readonly / disabled → 各 adapter 自己翻译成编辑器的只读态（Summernote disable / TinyMCE mode.set / CKEditor enableReadOnlyMode / UEditor readonly / Simditor 去 contenteditable）。
 */
function optionsOf(el, cfg) {
    const base = { ...(cfg.options || {}) };
    const presets = base.presets || {};
    delete base.presets;

    const preset = el.dataset.editorPreset || "";
    const inline = parseJsonAttr(el.dataset.editorOptions);
    const merged = { ...base, ...(preset && presets[preset] ? presets[preset] : {}), ...inline };

    // ⚠️ readonly 只收紧不放松：textarea 的 readonly / disabled 任一为真，或配置 / 预设 / 内联里写了 readonly: true（内联写 readonly: false 也不能把只读字段变可编辑）
        // ⚠️ 这是接管那一刻的快照 —— 之后改 textarea 的 readonly / disabled 不会同步到编辑器（要换状态就整页刷新或重绑）
    return { ...merged, readonly: el.readOnly || el.disabled || merged.readonly === true };
}

/** 富文本「空」判定 —— 去标签后没文字、且没有图片 / 表格 / 视频等媒体（`<hr>` 不算内容）。 */
function isEmptyContent(html) {
    if (!html) return true;
    if (/<(img|video|iframe|table|object|embed)\b/i.test(html)) return false;
    return (
        String(html)
            .replace(/<[^>]*>/g, "")
            // 不换行空格的三种写法 + 零宽字符（大小写不敏感）
            .replace(/&(nbsp|#160|#xa0);/gi, " ")
            .replace(/\u200B/g, "")
            .trim() === ""
    );
}

/** 把焦点交给编辑器（提交前校验失败时用）—— 编辑器 DOM 各不相同，只做「能聚焦就行」。 */
function focusEditor(el) {
    const wrap = el.parentElement || document;
    const editable = wrap.querySelector('[contenteditable="true"]');
    if (editable) {
        editable.focus();
        return;
    }
    const iframe = wrap.querySelector("iframe");
    if (iframe && iframe.contentDocument && iframe.contentDocument.body) {
        iframe.contentDocument.body.focus();
    }
}

/** 轻提示 —— 优先两端各自的 toast，没有就 alert。 */
function notifyError(message) {
    const notify = window.Admin?.notify || window.Web?.notify;
    if (notify && typeof notify.error === "function") {
        notify.error(message);
    } else {
        window.alert(message);
    }
}

/** 解析 data-editor-options（非法 JSON → 空对象，不阻断接管）。 */
function parseJsonAttr(raw) {
    if (!raw) return {};
    try {
        const v = JSON.parse(raw);
        return v && typeof v === "object" && !Array.isArray(v) ? v : {};
    } catch (e) {
        console.warn("[editor] bad data-editor-options:", raw);
        return {};
    }
}

/** 把单个元素升级为 editor。失败回滚 bound 标记（允许下一轮 scan 重试,但 5s 内不重试同 editor）。 */
async function bind(el, cfg) {
    if (el.dataset.editorBound) return;

    const nextRetryAt = failBackoffMs.get(cfg.name); // 失败 backoff：上次失败未超过 5s 就跳过
    if (nextRetryAt && Date.now() < nextRetryAt) return;

    el.dataset.editorBound = cfg.name;
    try {
        const adapter = await ensureAdapter(cfg);
        const inst = adapter(el, optionsOf(el, cfg));
        if (!inst) {
            console.warn("[editor] adapter returned null, skip", cfg.name);
            delete el.dataset.editorBound;
            failBackoffMs.set(cfg.name, Date.now() + FAIL_BACKOFF_DURATION_MS);
            return;
        }
        instances.set(el, inst);
        // ★ required：textarea 被编辑器隐藏后，浏览器原生校验会卡住提交（"invalid form control is not focusable"）→ 摘掉原生 required，改由提交前校验编辑器内容（见下面的 submit 监听）
        // ⚠️ disabled / readonly 的字段不接管校验 —— HTML 本来就把它们排除在约束校验之外（提交照常），接管后会把这种表单永久拦死
        if (el.required && !el.disabled && !el.readOnly) {
            el.required = false;
            el.dataset.editorRequired = "1";
        }
    } catch (err) {
        console.error("[editor] bind failed:", cfg.name, err);
        delete el.dataset.editorBound;
        failBackoffMs.set(cfg.name, Date.now() + FAIL_BACKOFF_DURATION_MS);
    }
}

/** 全局扫描 DOM：按 weight desc 顺序对每个 editor config 找匹配元素（root 自身也算）。 */
async function scan(root = document) {
    const configs = (config.editors || []).slice().sort((a, b) => b.weight - a.weight);

    for (const cfg of configs) {
        if (!cfg.selector) continue;

        const nextRetryAt = failBackoffMs.get(cfg.name); // editor 整体 backoff（即使没匹配元素也避免反复 fail）
        if (nextRetryAt && Date.now() < nextRetryAt) continue;

        let els;
        try {
            els = root.querySelectorAll(cfg.selector);
            // ⚠️ MutationObserver 给的是「新增的那棵子树」—— 节点自身也可能是编辑器
            if (root.matches?.(cfg.selector)) els = [root, ...els];
        } catch (e) {
            console.error("[editor] bad selector:", cfg.selector, e); // selector 非法（如 addon 配错）
            failBackoffMs.set(cfg.name, Date.now() + FAIL_BACKOFF_DURATION_MS);
            continue;
        }
        for (const el of els) {
            if (el.dataset.editorBound) continue;
            await bind(el, cfg);
        }
    }
}

/**
 * Form submit 之前 sync 所有已 bind 的 editor → textarea（capture phase 确保在原生 submit 前触发），
 * 并对标了 required 的编辑器做内容校验（空 → 拦下提交 + 提示 + 聚焦）。
 */
document.addEventListener(
    "submit",
    (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;

        let firstEmpty = null;
        form.querySelectorAll("[data-editor-bound]").forEach((el) => {
            const inst = instances.get(el);
            if (inst && typeof inst.sync === "function") {
                try {
                    inst.sync();
                } catch (err) {
                    console.error("[editor] sync failed", err);
                }
            }
            if (!firstEmpty && el.dataset.editorRequired && !el.disabled && !el.readOnly) {
                let value = el.value;
                if (inst && typeof inst.value === "function") {
                    try {
                        value = inst.value();
                    } catch (err) {}
                }
                if (isEmptyContent(value)) firstEmpty = el;
            }
        });

        if (firstEmpty) {
            // stopPropagation 就够：两端的 form.js / data-form.js 都在 **form 元素上**监听（冒泡阶段），
            // 事件到不了 form 就不会触发它们自己的 fetch 提交；不必用 stopImmediatePropagation 误伤别的 document 级监听。
            e.preventDefault();
            e.stopPropagation();
            focusEditor(firstEmpty);
            notifyError(__("common.ui.fill_editor_content"));
        }
    },
    true
);

/** 启动序列：DOMContentLoaded 后首次 scan + MutationObserver 兜住后插入的节点。
 *  ⚠️ 这是唯一的启动路径 —— linkadmin:editors-ready 事件已删：它由 layout 的 inline script 派发，而本模块是 defer 脚本，监听器注册晚于派发 → 收不到。 */
function boot() {
    scan();

    if (typeof MutationObserver === "undefined") return;
    /* ⚠️ 只扫**新增的子树**（同 fieldlist.js）—— 任意 DOM 变更都全文档重扫会被自己的渲染反复触发 */
    const mo = new MutationObserver((mutations) => {
        for (const m of mutations) {
            for (const n of m.addedNodes) {
                if (n.nodeType !== 1) continue;
                scan(n);
            }
        }
    });
    mo.observe(document.documentElement, { childList: true, subtree: true });
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
} else {
    boot();
}
