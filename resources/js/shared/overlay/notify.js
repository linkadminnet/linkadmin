/*!
 * notify.js — toast 通知（admin/web 同实现，scope Map 单例）
 * 容器 ID 形如 {scope}-notify-stack；同 scope 多次调用返回同一实例；class 全字面量 → Tailwind 静态扫描可识别，无需 safelist
 */
import { store } from "../core/store.js";

const COLORS = {
    success: "border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300",
    error: "border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300",
    warn: "border-amber-200 dark:border-amber-500/30 bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300",
    info: "border-primary/30 bg-primary-soft text-primary",
};

const instances = new Map();

/**
 * 「跳转后才播」的提示 —— 存在 sessionStorage（走 store.js，键前缀与它的 pat: 不同）。
 * ⚠️ DOM 里的 toast 会随导航销毁 → 跳转前 defer() 存起来、落地页 flushPending() 播出来；隐私模式/配额满时 store 静默吞掉（提示丢失，不阻断主流程）。
 */
const PENDING_PREFIX = "la:pending-toast:";

function deferPending(scope, kind, msg, opts = {}) {
    try {
        store.session.set(
            scope,
            { kind: kind || "info", msg: String(msg), duration: opts.duration ?? 3000 },
            PENDING_PREFIX
        );
    } catch (e) {
        // ⚠️ `window.sessionStorage` 本身可能抛（隐私模式 / 禁用 cookie）→ 存不了就存不了（提示丢失，但不阻断主流程）
        console.warn("[notify] defer failed:", e);
    }
}

function takePending(scope) {
    try {
        const p = store.session.get(scope, null, PENDING_PREFIX);
        store.session.remove(scope, PENDING_PREFIX); // 读完即清（无论解析成败）
        return p && p.msg ? p : null;
    } catch (e) {
        return null;
    }
}

export function notify(scope = "default") {
    if (instances.has(scope)) return instances.get(scope);

    const containerId = `${scope}-notify-stack`;
    let container = null;

    function ensure() {
        if (container && document.body.contains(container)) return container;
        container = document.createElement("div");
        container.id = containerId;
        // ⚠️ 子项右对齐：各条按自己的内容宽度排（左对齐会让短提示贴左、长提示贴右 → 右边缘参差）
        container.className = "fixed top-4 right-4 z-[100] flex flex-col items-end gap-2 pointer-events-none";
        document.body.appendChild(container);
        return container;
    }

    function show(kind, msg, opts = {}) {
        const duration = opts.duration ?? 3000;
        const root = ensure();
        const el = document.createElement("div");
        // ⚠️ 宽度**只由上限兜底**（按内容自适应 + min() 里夹一层视口上限）：短提示贴内容、长提示到上限即折行。
        //   去掉下限是因为写死最小宽度会让 4 个字的提示也占满一整条；上限用 min() 夹住视口（100vw - 2rem）→ 窄屏不会顶出屏幕左边。
        el.className = `pointer-events-auto w-fit max-w-[min(28rem,calc(100vw_-_2rem))] rounded border px-4 py-3 text-sm break-words shadow-lg transition-opacity ${COLORS[kind]}`;
        el.textContent = String(msg);
        root.appendChild(el);
        requestAnimationFrame(() => el.classList.remove("opacity-0"));
        setTimeout(() => {
            el.style.opacity = "0";
            setTimeout(() => el.remove(), 300);
        }, duration);
    }

    const inst = {
        success(msg, opts) {
            show("success", msg, opts);
        },
        error(msg, opts) {
            show("error", msg, opts);
        },
        warn(msg, opts) {
            show("warn", msg, opts);
        },
        info(msg, opts) {
            show("info", msg, opts);
        },

        /** 跳转前把提示存起来（落地页再播）—— 导航会销毁 DOM 里的 toast。 */
        defer(kind, msg, opts) {
            deferPending(scope, kind, msg, opts);
        },

        /** 落地页：把存下来的提示播出来（最多一条，播完即清）。 */
        flushPending() {
            const p = takePending(scope);
            if (p) show(p.kind, p.msg, { duration: p.duration });
        },

        /** 兼容上游壳（admin.js / shell.js）的 notify.show({type, message}) 形状，type 映射到 success/error/warn/info。 */
        show(payload = {}, opts) {
            const type = payload.type || payload.kind || "info";
            const msg = payload.message ?? payload.text ?? "";
            const kind =
                { success: "success", error: "error", warn: "warn", warning: "warn", info: "info" }[type] || "info";
            show(kind, msg, opts);
        },
    };

    instances.set(scope, inst);
    return inst;
}
