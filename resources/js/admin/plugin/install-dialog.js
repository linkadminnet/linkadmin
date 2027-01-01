/*!
 * install-dialog.js —— 插件安装弹窗（框架 admin 端）
 * ⚠️ 一个弹窗走完四态（不是「一个弹窗接一个弹窗」）：loading ── 点「安装」后立刻弹出来（原来只是一条 toast「正在读取插件依赖…」）
 */

import { config } from "../../shared/core/config.js";
import { csrfHeaders } from "../../shared/core/csrf.js";
import { __ } from "../../shared/core/i18n.js";
import { escapeHtml as esc } from "../../shared/core/util.js";

/** 各状态的图标 / 颜色 / 文案（文案走 i18n → 字典到位后显示译文）。 */
function stateMeta(st) {
    switch (st) {
        case "done":
            return { icon: "✓", cls: "text-emerald-600", label: __("admin.addon.completed") };
        case "failed":
            return { icon: "✗", cls: "text-rose-600", label: __("admin.addon.failed") };
        case "skipped":
            return { icon: "–", cls: "text-faint", label: __("admin.addon.skipped") };
        default:
            return { icon: "○", cls: "text-faint", label: __("admin.addon.waiting") };
    }
}

/** 极简转圈（不用 la-spinner —— 它是 1.75rem，列表行里太大）。 */
const SPINNER_HTML =
    '<span class="inline-block size-3.5 shrink-0 animate-spin rounded-full border-2 border-current border-t-transparent"></span>';

let rootEl = null;

const state = {
    open: false,
    running: false,
    /** loading | deps | progress | demo —— 弹窗当前处在哪个态 */
    mode: "progress",
    items: [], // { key, label, note, state }
    deps: null, // { description, dependencies[], confirmText }
    demo: null, // { description, seeders[], importText, skipText }
    error: "", // 失败摘要（progress 态收尾时填）
    message: "", // loading 态的提示文案
    activity: "", // 正文首行（「正在安装「xxx」」这类上下文）
};

/** 依赖态的 Promise resolver —— 用户点「确认安装」给名单，点右上角 ✕ 给 null。 */
let depsResolver = null;

/** 确认态（付费插件二次确认）的 resolver —— 确认给 true，✕ 给 null。 */
let actionResolver = null;

/** 测试数据态的 resolver —— 「导入」给 true，「跳过」/✕ 给 false。 */
let demoResolver = null;

/* 每次 run() 的令牌 —— 自动关闭时用来判断「这轮已经结束了、没有新一轮在跑」 */
let runToken = 0;

/** 完整完成 → 自动关闭弹窗的等待时长（毫秒）—— 留一点时间让用户看见最后的 ✓ */
const AUTO_CLOSE_DELAY = 1000;


function ensureRoot() {
    if (rootEl && document.body.contains(rootEl)) return rootEl;

    rootEl = document.createElement("div");
    rootEl.id = "addons-install-dialog";
    rootEl.className =
        "fixed inset-0 z-[10000] hidden items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4";
    rootEl.setAttribute("role", "dialog");
    rootEl.setAttribute("aria-labelledby", "addons-install-dialog-title");

    // ⚠️ **标题旁没有转圈** —— 标题恒为「安装插件」，加载动画由**正文**自己带（loading 态转圈 / progress 态进度条 + 每行转圈）；标题旁再挂一个会与正文转圈重复。
    rootEl.innerHTML = `
        <div class="w-full max-w-lg rounded-md border border-line bg-surface shadow-xl overflow-hidden">
            <div class="flex items-center justify-between gap-3 px-5 py-3 border-b border-line">
                <h3 id="addons-install-dialog-title" class="text-base font-semibold text-fg truncate">${__("admin.addon.install_plugin")}</h3>
                <div class="flex items-center gap-2 shrink-0">
                    <span data-dlg-count class="text-xs text-muted"></span>
                    <button type="button" data-dlg-x title="${__("common.addon.close")}" aria-label="${__("common.addon.close")}"
                            class="size-8 inline-flex justify-center items-center rounded text-muted hover:bg-surface-2 transition disabled:opacity-40 disabled:hover:bg-transparent">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>

            <div data-dlg-body class="px-5 py-4 space-y-3"></div>

            <!-- 底部按钮区：只有**一个**主动作（deps 态 = 确认安装 / 失败态 = 完成）。
                 平时整块 hidden —— **不放「关闭 / 取消」**，右上角 ✕ 就是唯一的关闭入口。 -->
            <div data-dlg-footer class="hidden">
                <div class="flex items-center justify-end gap-2 border-t border-line bg-surface-2 px-5 py-3"></div>
            </div>
        </div>
    `;
    document.body.appendChild(rootEl);

    // 事件只绑一次（DOM 是复用的，内容全部靠事件委托）
    rootEl.addEventListener("click", onClick);
    rootEl.addEventListener("change", onChange);

    // ⚠️ 点遮罩不关 —— 与卸载弹窗同口径：关闭入口只有「右上角 ✕ / ESC / 底部主动作按钮」，安装中（running）连 ✕ / ESC 都不响应；点遮罩就关 = 误点一下就把用户刚点开的安装流程丢了

    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape" && state.open && !state.running) installDialog.close();
    });

    return rootEl;
}


function onClick(e) {
    if (e.target.closest("[data-dlg-x]")) {
        e.preventDefault();
        installDialog.close();
        return;
    }
    if (e.target.closest("[data-dlg-confirm]")) {
        e.preventDefault();
        if (state.mode === "confirm") confirmAction();
        else confirmDependencies();
        return;
    }
    if (e.target.closest("[data-dlg-done]")) {
        e.preventDefault();
        installDialog.close();
        return;
    }
    // 测试数据态的两个动作（导入 / 跳过）
    if (e.target.closest("[data-dlg-demo-import]")) {
        e.preventDefault();
        resolveDemo(true);
        return;
    }
    if (e.target.closest("[data-dlg-demo-skip]")) {
        e.preventDefault();
        resolveDemo(false);
        return;
    }
}

/** 测试数据态：用户点了「导入」/「跳过」→ 关窗 → resolve 给调用方。 */
function resolveDemo(importIt) {
    const r = demoResolver;
    demoResolver = null;
    installDialog.close();
    if (r) r(importIt);
}

/** 「只安装本体」开关 —— 取消全部勾选，且**不放开**本来就不可勾选的那几条。 */
function onChange(e) {
    const only = e.target.closest("[data-dep-only]");
    if (!only) return;
    const self = only.checked;
    rootEl.querySelectorAll("[data-dep-name]").forEach((box) => {
        const origin = box.getAttribute("data-dep-origin-disabled") === "1";
        box.checked = !self && !origin;
        box.disabled = self || origin;
    });
}

/** 「确认安装」→ 收集勾选的依赖名 → 关窗 → resolve 给调用方。 */
function confirmDependencies() {
    const picked = [];
    rootEl.querySelectorAll("[data-dep-name]").forEach((box) => {
        if (box.checked && !box.disabled) picked.push(box.getAttribute("data-dep-name"));
    });
    const r = depsResolver;
    depsResolver = null;
    installDialog.close();
    if (r) r(picked);
}

/** 「继续」→ 关窗 → resolve(true) 给调用方（付费插件二次确认）。 */
function confirmAction() {
    const r = actionResolver;
    actionResolver = null;
    installDialog.close();
    if (r) r(true);
}


/** loading 态 —— 后端在拉包 peek addon.json，让用户看见「在等」。 */
function loadingHtml(message) {
    return (
        '<div class="flex items-center gap-3 py-1">' +
        SPINNER_HTML +
        '<span class="text-sm text-muted">' +
        esc(message || __("admin.addon.reading_plugin_dependencies")) +
        "</span>" +
        "</div>"
    );
}

/** 正文首行 —— 上下文（插件名 / 装还是升级）。**标题固定「安装插件」，上下文全在正文里。** */
function activityHtml(activity) {
    if (!activity) return "";
    return '<p data-dlg-activity class="text-sm font-medium text-fg">' + esc(activity) + "</p>";
}

/** 单条依赖的说明文案 */
function depBadge(d) {
    const ver = d.installed_version || "";
    const tgt = d.target_version || d.latest_version || "";

    switch (d.state) {
        case "satisfied":
            return {
                cls: "text-emerald-600",
                text: __("admin.addon.installed_text_no_action", ver ? "v" + ver : ""),
            };
        case "installed_disabled":
            return {
                cls: "text-muted",
                text: __("admin.addon.installed_text_enabled_enabled_together", ver ? " v" + ver : ""),
            };
        case "version_mismatch":
            return {
                cls: "text-amber-600",
                text: __("admin.addon.installed_v_text_upgrade_v_text", ver || "?", tgt || "?"),
            };
        case "not_installed":
            return {
                cls: "text-primary",
                text: __("admin.addon.text_installed_together_text", Number(d.price) > 0 ? __("admin.addon.purchased") : __("admin.addon.free"), tgt ? " v" + tgt : ""),
            };
        case "paid_not_owned":
            return { cls: "text-amber-600", text: d.reason || __("admin.addon.purchase_required") };
        case "not_in_market":
            return {
                cls: "text-rose-600",
                text: d.reason || __("admin.addon.plugin_marketplace"),
            };
        case "market_unavailable":
            return { cls: "text-rose-600", text: d.reason || __("admin.addon.marketplace_unreachable") };
        case "unresolvable":
            return {
                cls: "text-rose-600",
                text: d.reason || __("admin.addon.version_constraint_met"),
            };
        default:
            return { cls: "text-muted", text: d.reason || "" };
    }
}

function depRowHtml(d) {
    const b = depBadge(d);
    const title = d.title || d.name;
    const constraint = d.constraint ? '<span class="text-[11px] text-faint">' + esc(d.constraint) + "</span>" : "";
    const indirect =
        d.is_direct === false
            ? '<span class="text-[11px] text-faint">' + __("admin.addon.indirect_dependency") + "</span>"
            : "";

    // 已就绪 → 不给勾选框（没得选）
    if (d.state === "satisfied") {
        return (
            '<div class="flex items-start gap-2.5 rounded border border-line px-3 py-2 bg-surface-2">' +
            '<span class="mt-0.5 text-emerald-600 text-xs font-bold">✓</span>' +
            '<span class="flex-1 min-w-0">' +
            '<span class="flex items-center gap-2 flex-wrap">' +
            '<span class="text-sm font-medium text-fg">' +
            esc(title) +
            "</span>" +
            constraint +
            indirect +
            "</span>" +
            '<span class="mt-0.5 block text-xs ' +
            b.cls +
            '">' +
            esc(b.text) +
            "</span>" +
            "</span></div>"
        );
    }

    const canCheck = !!d.installable;
    const checked = canCheck && d.checked !== false;

    return (
        '<label class="flex items-start gap-2.5 rounded border border-line px-3 py-2' +
        (canCheck ? " cursor-pointer hover:border-primary/30" : " bg-surface-2 opacity-70") +
        '">' +
        '<input type="checkbox" data-dep-name="' +
        esc(d.name) +
        '"' +
        (checked ? " checked" : "") +
        (canCheck ? "" : " disabled") +
        // ⚠️ 记录「本来就不可勾选」—— 「只装本体」开关来回切时要靠它还原，不能把「未购买 / 市场没有」的那几条也放开
        ' data-dep-origin-disabled="' +
        (canCheck ? "0" : "1") +
        '"' +
        ' class="mt-0.5 rounded border-line text-primary">' +
        '<span class="flex-1 min-w-0">' +
        '<span class="flex items-center gap-2 flex-wrap">' +
        '<span class="text-sm font-medium text-fg">' +
        esc(title) +
        "</span>" +
        constraint +
        indirect +
        "</span>" +
        '<span class="mt-0.5 block text-xs ' +
        b.cls +
        '">' +
        esc(b.text) +
        "</span>" +
        "</span></label>"
    );
}

/** confirm 态 —— 一次二次确认（例：付费插件「购买后即可安装」）。 */
function confirmHtml(d) {
    return (
        '<div class="space-y-3">' +
        activityHtml(d && d.activity) +
        '<p class="text-sm text-muted">' +
        esc((d && d.description) || "") +
        "</p>" +
        "</div>"
    );
}

/** deps 态 —— 摊开依赖清单让用户按需勾选。 */
function depsHtml(d) {
    const list = (d && d.dependencies) || [];
    const rows = list.map(depRowHtml).join("");
    const onlySelf =
        '<label class="flex items-start gap-2 pt-1 text-xs text-muted">' +
        '<input type="checkbox" data-dep-only class="mt-0.5 rounded border-line text-primary">' +
        "<span>" +
        __("admin.addon.install_only_plugin_install_dependencies") +
        "</span></label>";

    return (
        '<div class="space-y-4">' +
        activityHtml(d && d.activity) +
        '<p class="text-sm text-muted">' +
        esc((d && d.description) || __("admin.addon.version_requires_following_plugins_2")) +
        "</p>" +
        '<div class="space-y-2">' +
        rows +
        "</div>" +
        onlySelf +
        "</div>"
    );
}

/**
 * demo 态 —— 「该插件带测试数据，是否导入？」
 * ⚠️ 必须把具体项列出来 —— 只说「有测试数据」用户没法判断该不该导。
 */
function demoHtml(d) {
    const list = (d && d.seeders) || [];
    const rows = list
        .map(function (s) {
            const name = s.label || s.name || s.class;
            // ⚠️ marked = false = 种子没显式声明自己是演示数据（靠「不是基线种子」兜底判定）→ 标出来，别让用户以为是「官方声明的演示数据」
            const tag = s.marked
                ? ""
                : '<span class="text-[11px] text-amber-600">' + __("admin.addon.untagged") + "</span>";
            return (
                '<div class="flex items-start gap-2.5 rounded border border-line px-3 py-2 bg-surface-2">' +
                '<span class="mt-0.5 text-primary text-xs font-bold">•</span>' +
                '<span class="flex-1 min-w-0">' +
                '<span class="flex items-center gap-2 flex-wrap">' +
                '<span class="text-sm font-medium text-fg">' +
                esc(name) +
                "</span>" +
                tag +
                "</span>" +
                '<span class="mt-0.5 block text-xs text-muted">' +
                esc(s.name || s.class || "") +
                "</span>" +
                "</span></div>"
            );
        })
        .join("");

    return (
        '<div class="space-y-3">' +
        activityHtml(d && d.activity) +
        '<p class="text-sm text-muted">' +
        esc(
            (d && d.description) ||
                __("admin.addon.plugin_contains_test_data_demo_content")
        ) +
        "</p>" +
        '<div class="space-y-2">' +
        rows +
        "</div>" +
        '<p class="text-[11px] text-amber-600">' +
        __("admin.addon.test_data_contains_demo_accounts_sample") +
        "</p>" +
        "</div>"
    );
}

function itemRowHtml(item) {
    const st = item.state || "pending";
    const meta = stateMeta(st);
    const icon =
        st === "running"
            ? SPINNER_HTML.replace("border-current", meta.cls)
            : `<span class="${meta.cls} shrink-0 text-xs leading-4">${meta.icon}</span>`;
    const note = item.note ? ` · ${esc(item.note)}` : "";

    return `<li class="flex items-start gap-2 text-xs">
        <span class="mt-0.5 inline-flex size-4 items-center justify-center">${icon}</span>
        <span class="flex-1 min-w-0">
            <span class="font-medium text-fg">${esc(item.label || item.key)}</span>
            <span class="text-muted">${esc(meta.label)}${note}</span>
        </span>
    </li>`;
}

/** progress 态 —— 进度条 + 逐项清单 + 失败摘要。 */
function progressHtml() {
    const total = state.items.length;
    const settled = state.items.filter(
        (i) => i.state === "done" || i.state === "failed" || i.state === "skipped"
    ).length;
    const percent = total > 0 ? Math.round((settled / total) * 100) : 0;

    const running = state.items.find((i) => i.state === "running");
    let stage = "";
    if (running) stage = __("admin.addon.processing_text", running.label || running.key);
    else if (state.running) stage = __("admin.addon.preparing");

    const error = state.error ? '<p data-dlg-error class="text-xs text-rose-600">' + esc(state.error) + "</p>" : "";

    return (
        '<div class="space-y-3">' +
        activityHtml(state.activity) +
        '<div class="h-2 w-full overflow-hidden rounded-full bg-surface-2">' +
        '<div data-dlg-bar class="h-full rounded-full bg-primary transition-all duration-300" style="width:' +
        percent +
        '%"></div>' +
        "</div>" +
        (stage
            ? '<p data-dlg-stage class="text-xs text-muted">' + esc(stage) + "</p>"
            : '<p data-dlg-stage class="text-xs text-muted"></p>') +
        '<ul data-dlg-list class="max-h-64 space-y-1.5 overflow-y-auto">' +
        state.items.map(itemRowHtml).join("") +
        "</ul>" +
        error +
        "</div>"
    );
}

/** 底部按钮区 —— 每个态最多一个按钮（deps/confirm = 主动作 / 失败 = 完成 / 其余 = 无）。 */
function footerHtml() {
    if (state.mode === "deps") {
        const text = (state.deps && state.deps.confirmText) || __("admin.addon.confirm_install");
        return (
            '<button type="button" data-dlg-confirm class="la-btn-primary px-3 py-1.5 text-xs">' +
            esc(text) +
            "</button>"
        );
    }
    if (state.mode === "confirm") {
        const text = (state.deps && state.deps.confirmText) || __("admin.addon.continue");
        return (
            '<button type="button" data-dlg-confirm class="la-btn-primary px-3 py-1.5 text-xs">' +
            esc(text) +
            "</button>"
        );
    }
    // 测试数据态有两个动作（跳过 / 导入）—— 「导入」是主动作（primary），「跳过」是次动作（default），别反了
    if (state.mode === "demo") {
        const importText = (state.demo && state.demo.importText) || __("admin.addon.import_test_data");
        const skipText = (state.demo && state.demo.skipText) || __("admin.addon.skip");
        return (
            '<button type="button" data-dlg-demo-skip class="la-btn-default px-3 py-1.5 text-xs">' +
            esc(skipText) +
            "</button>" +
            '<button type="button" data-dlg-demo-import class="la-btn-primary px-3 py-1.5 text-xs">' +
            esc(importText) +
            "</button>"
        );
    }
    if (state.error) {
        return (
            '<button type="button" data-dlg-done class="la-btn-primary px-3 py-1.5 text-xs">' +
            __("admin.addon.done") +
            "</button>"
        );
    }
    return "";
}


function render() {
    if (!rootEl) return;

    const body = rootEl.querySelector("[data-dlg-body]");
    const footer = rootEl.querySelector("[data-dlg-footer]");
    const footerInner = footer ? footer.querySelector("div") : null;
    const count = rootEl.querySelector("[data-dlg-count]");
    const x = rootEl.querySelector("[data-dlg-x]");

    if (state.mode === "loading") {
        if (body) body.innerHTML = loadingHtml(state.message);
        if (count) count.textContent = "";
    } else if (state.mode === "confirm") {
        if (body) body.innerHTML = confirmHtml(state.deps);
        if (count) count.textContent = "";
    } else if (state.mode === "deps") {
        if (body) body.innerHTML = depsHtml(state.deps);
        if (count) count.textContent = "";
    } else if (state.mode === "demo") {
        if (body) body.innerHTML = demoHtml(state.demo);
        if (count) count.textContent = "";
    } else {
        if (body) body.innerHTML = progressHtml();
        if (count) {
            const total = state.items.length;
            const settled = state.items.filter(
                (i) => i.state === "done" || i.state === "failed" || i.state === "skipped"
            ).length;
            count.textContent = total > 1 ? `${settled}/${total}` : "";
        }
    }

    // ⚠️ 安装中（running）→ ✕ 置灰禁用：让「关不掉」看得见，而不是点一下没反应（像坏了）
    if (x) x.disabled = !!state.running;

    if (footer && footerInner) {
        footerInner.innerHTML = footerHtml();
        if (footerInner.innerHTML) footer.classList.remove("hidden");
        else footer.classList.add("hidden");
    }
}


function openState({ mode, activity, message, items, running }) {
    ensureRoot();
    state.open = true;
    state.mode = mode || "progress";
    state.running = !!running;
    state.error = "";
    if (message !== undefined) state.message = message;
    if (activity !== undefined) state.activity = activity;
    if (items) {
        state.items = items.map((it) => ({
            key: it.key,
            label: it.label || it.key,
            note: it.note || "",
            state: it.state || "pending",
        }));
    }

    // ⚠️ 标题恒为「安装插件」—— 不随插件名 / 加载状态变；上下文（装的是哪个、装还是升级）全在正文首行（activity）

    rootEl.classList.remove("hidden");
    rootEl.classList.add("flex");
    render();
}


const installDialog = {
    /**
     * 由「依赖清单 + 用户勾选名单 + 本体」拼出安装计划（进度弹窗的逐项清单）。
     * 依赖项动作三种：install（本地没装 → 从市场装）/ enable（已装未启用 → 走 /enable）/ skip（已装但版本不满足 → 如实跳过）。
     * @param {{main:{key:string,label?:string,version?:string}, deps?:Array, picked?:string[]}} opts
     * @returns {Array<{key:string,label:string,action:string,version:string,note:string,main?:boolean}>}
     */
    buildPlan({ main, deps = [], picked = [] }) {
        const items = [];
        const entries = (deps || []).filter((d) => (picked || []).includes(d.name));

        entries.forEach((d) => {
            let action = "install";
            let note = "";

            if (d.state === "satisfied") {
                action = "skip";
                note = __("admin.addon.ready");
            } else if (d.state === "installed_disabled") {
                action = "enable";
            } else if (d.state === "version_mismatch") {
                action = "skip";
                note = __("admin.addon.installed_v_text_version_satisfied", d.installed_version || "?");
            }

            items.push({
                key: d.name,
                label: d.title || d.name,
                action,
                version: d.target_version || "",
                note,
                dep: d,
            });
        });

        // 本体永远排最后（依赖装完再装本体）
        items.push({
            key: main.key,
            label: main.label || main.key,
            action: "install",
            version: main.version || "",
            main: true,
        });

        return items;
    },

    /**
     * 取某插件某版本的依赖清单。
     * ⚠️ 权威来源 = 插件包内的 addon.json → 后端要下载一次包。
     * @returns Promise<{has_dependencies:boolean, requires:object, dependencies:Array}>
     */
    fetchDependencies(name, version) {
        const cfg = config.market || {};
        const base = (cfg.urls && cfg.urls.dependencies) || "/admin/marketplace/dependencies";
        const auth = config.marketAuth || {};

        let q = "?name=" + encodeURIComponent(name);
        if (version) q += "&version=" + encodeURIComponent(version);
        if (auth.uid) q += "&uid=" + encodeURIComponent(auth.uid);
        if (auth.token) q += "&token=" + encodeURIComponent(auth.token);

        return fetch(base + q, {
            method: "GET",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                ...csrfHeaders(),
            },
            credentials: "same-origin",
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (j) {
                if (!j || j.code !== 0) {
                    throw new Error(
                        (j && (j.message)) || __("admin.addon.failed_query_dependencies")
                    );
                }
                return j.data || {};
            });
    },

    /** 打开弹窗并停在「加载中」态（点「安装」后**立刻**调它）。 */
    showLoading(opts = {}) {
        openState({
            mode: "loading",
            message: opts.message || __("admin.addon.reading_plugin_dependencies"),
        });
        return installDialog;
    },

    /**
     * 切到「二次确认」态（例：付费插件「购买后即可安装」）→ 等用户点「继续」。
     * ⚠️ 不用浏览器原生 confirm() —— 样式不统一、还会卡住整个页面。
     * @param {{activity?:string, description?:string, confirmText?:string}} opts
     * @returns Promise<boolean>  true = 确认；false = 用户点了右上角 ✕ 取消
     */
    showConfirm(opts = {}) {
        state.deps = {
            activity: opts.activity || "",
            description: opts.description || "",
            confirmText: opts.confirmText || __("admin.addon.continue"),
        };
        openState({ mode: "confirm", activity: state.deps.activity });
        return new Promise((resolve) => {
            actionResolver = resolve;
        });
    },

    /**
     * 切到「选装依赖」态 → 等用户点「确认安装」。
     * @param {{activity?:string, description?:string, dependencies?:Array, confirmText?:string}} opts
     * @returns Promise<string[]|null>  勾选的依赖名；null = 用户点了右上角 ✕ 取消
     */
    showDependencies(opts = {}) {
        state.deps = {
            activity: opts.activity || "",
            description:
                opts.description ||
                __("admin.addon.version_requires_following_plugins"),
            dependencies: opts.dependencies || [],
            confirmText: opts.confirmText || __("admin.addon.confirm_install"),
        };
        openState({ mode: "deps", activity: state.deps.activity });
        return new Promise((resolve) => {
            depsResolver = resolve;
        });
    },

    /**
     * 切到「测试数据」态 → 等用户选「导入」/「跳过」。
     * @param {{activity?:string, description?:string, seeders?:Array, importText?:string, skipText?:string}} opts
     * @returns Promise<boolean>  true = 导入；false = 跳过 / 点了右上角 ✕
     */
    showDemoData(opts = {}) {
        state.demo = {
            activity: opts.activity || "",
            description: opts.description || "",
            seeders: opts.seeders || [],
            importText: opts.importText || __("admin.addon.import_test_data"),
            skipText: opts.skipText || __("admin.addon.skip"),
        };
        // ⚠️ 作废上一轮 run() 的自动关窗令牌 —— 否则 run() 排的「1 秒后自动关窗」会把用户正在看的测试数据提示一起关掉
        runToken++;
        openState({ mode: "demo", activity: state.demo.activity });
        return new Promise((resolve) => {
            demoResolver = resolve;
        });
    },

    /**
     * 装完询问「是否导入测试数据」—— 探测 → 提问 → 导入，三步包起来。
     * ⚠️ 探测与导入都是独立请求（不是装完那次请求的返回体）—— 判别「基线 / 演示」靠 class_implements() → 要求种子类可加载。
     * @param {{name:string, label?:string, urls?:{demoData?:string, importDemoData?:string}}} opts
     * @returns Promise<{available:boolean, imported:boolean, importedCount:number, failed:string[]}>
     */
    async offerDemoData(opts = {}) {
        const name = opts.name || "";
        if (!name) return { available: false, imported: false, importedCount: 0, failed: [] };

        const cfg = config.market || {};
        const urls = opts.urls || {};
        const demoDataUrl = urls.demoData || "/admin/marketplace/demo-data";
        const importUrl = urls.importDemoData || "/admin/marketplace/demo-data/import";
        const csrfHdr = csrfHeaders();

        // ① 探测：这个插件带不带测试数据
        let info = null;
        try {
            const r = await fetch(demoDataUrl + "?name=" + encodeURIComponent(name), {
                method: "GET",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    ...csrfHdr,
                },
                credentials: "same-origin",
            });
            const j = await r.json();
            if (j && j.code === 0) info = j.data || {};
        } catch (e) {
            // 探测失败**不阻断** —— 装都装完了，提示不出来也不该报错吓人
            return { available: false, imported: false, importedCount: 0, failed: [] };
        }

        if (!info || !info.available) {
            return { available: false, imported: false, importedCount: 0, failed: [] };
        }

        // ② 提问（同一个弹窗切到 demo 态）
        const wantImport = await installDialog.showDemoData({
            activity: __("admin.addon.text_contains_count_test_data_items", opts.label || name, info.count || 0),
            description: __("admin.addon.plugin_contains_test_data_demo_content_2"),
            seeders: info.seeders || [],
        });

        if (!wantImport) {
            return { available: true, imported: false, importedCount: 0, failed: [] };
        }

        // ③ 导入
        try {
            const r = await fetch(importUrl, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    ...csrfHdr,
                },
                body: JSON.stringify({ name: name }),
                credentials: "same-origin",
            });
            const j = await r.json();
            if (j && j.code === 0) {
                const d = j.data || {};
                const imported = (d.imported || []).length;
                const failed = d.failed || [];
                if (imported > 0) {
                    window.Admin?.notify?.success(__("admin.addon.imported_count_test_data_items", imported));
                }
                if (failed.length) {
                    window.Admin?.notify?.warn(
                        __("admin.addon.some_test_data_failed_import_text", failed.join("、"))
                    );
                }
                return {
                    available: true,
                    imported: imported > 0,
                    importedCount: imported,
                    failed: failed,
                };
            }
            const msg = (j && (j.message)) || __("admin.addon.import_failed");
            window.Admin?.notify?.error(msg);
            return { available: true, imported: false, importedCount: 0, failed: [], message: msg };
        } catch (e) {
            window.Admin?.notify?.error(__("admin.addon.failed_import_test_data_text", e.message));
            return { available: true, imported: false, importedCount: 0, failed: [], message: e.message };
        }
    },

    /** 更新某一项的状态。state ∈ pending | running | done | failed | skipped */
    setState(key, st, note) {
        const item = state.items.find((i) => i.key === key);
        if (!item) return installDialog;
        item.state = st;
        if (note !== undefined && note !== null) item.note = String(note);
        render();
        return installDialog;
    },

    /** 全部结束。ok=false 时展示错误摘要（弹窗留着，用户看完点「完成」/✕）。 */
    finish(opts = {}) {
        state.running = false;
        state.error = opts.ok === false ? opts.message || __("admin.addon.some_plugins_failed_install") : "";
        render();
        return installDialog;
    },

    /**
     * 关闭弹窗。
     * ⚠️ 安装中（running）关不掉 —— 防「操作还在跑，弹窗先没了 → 用户以为没执行」。
     */
    close() {
        if (!rootEl) return installDialog;
        if (state.running) return installDialog;

        state.open = false;
        state.running = false;
        state.mode = "progress";
        state.items = [];
        state.error = "";
        state.activity = "";
        rootEl.classList.add("hidden");
        rootEl.classList.remove("flex");
        render();

        // 依赖态被关掉 → resolve(null)（= 用户取消）
        const r = depsResolver;
        depsResolver = null;
        if (r) r(null);

        // 确认态被关掉 → resolve(false)（= 用户取消）
        const a = actionResolver;
        actionResolver = null;
        if (a) a(false);

        // 测试数据态被关掉 → resolve(false)（= 跳过导入）
        const dm = demoResolver;
        demoResolver = null;
        if (dm) dm(false);

        return installDialog;
    },

    isOpen() {
        return !!state.open;
    },

    /**
     * 驱动一次（批量）安装：逐项执行 execute，逐条推进进度。
     * ⚠️ items 必须是 {@see buildPlan} 的完整返回值（直接传 plan）。
     * @param {{activity?:string, items:Array, execute:(item)=>Promise<{ok?:boolean,note?:string}>, continueOnError?:boolean}} opts
     * @returns {Promise<{ok:boolean, results:Array}>}
     */
    async run(opts = {}) {
        const items = opts.items || [];
        const execute = opts.execute;
        const continueOnError = opts.continueOnError !== false;

        const myToken = ++runToken;

        openState({
            mode: "progress",
            activity: opts.activity || "",
            items,
            running: true,
        });

        const results = [];
        let ok = true;

        for (const item of items) {
            installDialog.setState(item.key, "running", "");

            try {
                const r = (await execute(item)) || {};
                const itemOk = r.ok !== false;
                installDialog.setState(item.key, itemOk ? "done" : "failed", r.note || "");
                results.push({ item, ok: itemOk, note: r.note || "", data: r.data });
                if (!itemOk) ok = false;
            } catch (e) {
                const msg = (e && e.message) || String(e);
                installDialog.setState(item.key, "failed", msg);
                results.push({ item, ok: false, note: msg });
                ok = false;
                if (!continueOnError) break;
            }
        }

        // 没跑到的（提前中断）→ 标记为跳过，别让进度条停在半截
        state.items.forEach((i) => {
            if (i.state === "pending" || i.state === "running") {
                i.state = "skipped";
                i.note = i.note || __("admin.addon.executed");
            }
        });

        const failed = results.filter((r) => !r.ok);
        installDialog.finish({
            ok,
            message: failed.length
                ? __("admin.addon.count_plugins_failed_install_text", failed.length, failed.map((r) => r.item.label || r.item.key).join("、"))
                : "",
        });

        // **完整完成后自动关闭弹窗**（不用再手动点「完成」）；⚠️ 失败时**不自动关** —— 弹窗里是错误摘要，一关就看不到。
        //   ⚠️ 用 runToken 判「这轮仍是当前轮」（1 秒内又开一轮的话不能关掉新一轮）；`autoClose: false` → 调用方自己管关窗（装完还要问「是否导入测试数据」）。
        if (ok && opts.autoClose !== false) {
            setTimeout(() => {
                if (runToken === myToken && !state.running) {
                    installDialog.close();
                }
            }, AUTO_CLOSE_DELAY);
        }

        return { ok, results };
    },
};

export default installDialog;
