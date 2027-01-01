/*!
 * admin/core.js —— admin 端 Admin 对象（替代 /static/admin/core.js）
 * 用法：import Admin from '{{ Vite::asset('resources/js/admin/core.js') }}';
 */

// 跨端公共：lib/（Vite 编译成共享 chunk，admin/web 共用）
import { createFetch } from "../shared/core/fetch.js";
import { confirm, confirmChoice, loading } from "../shared/overlay/dialog.js";
import { csrf, csrfHeaders } from "../shared/core/csrf.js";
import { debounce, throttle } from "../shared/core/time.js";
import { copy } from "../shared/core/clipboard.js";
import { fix, cdn, q, parse, build, assetUrl } from "../shared/core/url.js";
import * as i18nMod from "../shared/core/i18n.js";
// ⚠️ 与上面的命名空间 import 是同一个模块 —— 这里只额外取具名的 __(key)
import { __ } from "../shared/core/i18n.js";
import { open as modalOpen, close as modalClose } from "../shared/overlay/modal.js";
import { notify } from "../shared/overlay/notify.js";
// 按钮级权限控制 —— 服务端注入 config.perms，前端据此藏按钮
import { createPerm, applyPerms } from "./crud/perm.js";
import { config } from "../shared/core/config.js";
import { MSG, post } from "../shared/core/protocol.js";
// 插件安装弹窗 —— 挂在 Admin.installDialog 上（四态：loading → deps → progress → result）
import installDialog from "./plugin/install-dialog.js";
import { rowActions as rowActionsMod } from "./crud/row-actions.js"; // btn-ajax/btn-dialog facade(import 即挂 document 委托)
import { createForm, form } from "../shared/form/form.js";
// 声明式 CRUD table wrapper（mod 端 Admin.crudTable.api.init({...})）
import CrudTable from "./crud/crud-table.js";

// linkadmin-admin lib 组件：命名空间挂在 Admin.{formatter, tree, ...} 上
import * as utilMod from "../shared/core/util.js";
import * as formatterMod from "./crud/formatter.js";
import visible from "../shared/form/visible.js";
import region from "../shared/widgets/region.js";
import fieldlist from "../shared/widgets/fieldlist.js";
import dataForm from "../shared/form/data-form.js";
import slider from "../shared/widgets/slider.js";
import autocomplete from "../shared/widgets/autocomplete.js";
import tree from "../shared/widgets/tree.js";
// ⚠️ 组件统一从 Admin.libs.* 取 —— mod 由框架用 import(绝对URL) 动态加载，处于另一套模块图，import 不到框架 lib ⇒ 由框架注入给 mod。
import { select } from "../shared/widgets/select.js";
import { tabulator } from "./crud/tabulator.js";
import { upload } from "../shared/widgets/upload.js";
import { datepicker } from "../shared/widgets/datepicker.js";
import * as chartMod from "./lib/chart.js";
import * as themeMod from "./shell/theme.js";
import { normalizeRefreshButtons } from "./shell/toolbar.js";
import { bootMod } from "../shared/core/boot-mod.js";

// admin 特有：parent —— 只发消息给 window.parent（iframe 在父窗口里时）
// ⚠️ 必须走协议层（ns/type/payload）—— 壳页的 onMessage 只认 ns=pat，裸 postMessage({type}) 会被静默丢弃。
const parent = {
    /** 刷当前 tab（壳页收到 MSG.REFRESH → tabs.refresh() → 当前 tab 的 iframe 整页重载）。 */
    refresh(payload = {}) {
        post(window.parent, MSG.REFRESH, payload);
    },
    /** 让父壳开一个新标签（iframe 里的 [data-tab-open] 用）。 */
    open(href, title) {
        post(window.parent, MSG.OPEN, { href, title });
    },
};

const _notify = notify("admin");
const _fetch = createFetch();
// 权限上下文（服务端注入 config.perms）。页面没注入（弹窗页 / 未登录）→ 空载荷 → 一律放行（fail-open，与后端一致）。
const _perm = createPerm(config.perms);

// 事件总线（on / emit）：壳模式靠它串起 tab:activated / menu:highlight / theme:apply。
// ⚠️ 只在同一个 document 内派发；跨 iframe 走 postMessage({ns:'pat'})，不要走这里。
const _handlers = new Map();

/** 订阅事件；返回退订函数。 */
function on(event, fn) {
    if (typeof fn !== "function") return () => {};
    if (!_handlers.has(event)) _handlers.set(event, new Set());
    _handlers.get(event).add(fn);
    return () => _handlers.get(event)?.delete(fn);
}

/** 派发事件；单个 handler 抛错不影响其余 handler。 */
function emit(event, payload) {
    const set = _handlers.get(event);
    if (!set || set.size === 0) return;
    set.forEach((fn) => {
        try {
            fn(payload, event);
        } catch (e) {
            console.error(`[Admin] handler error on "${event}"`, e);
        }
    });
}

// 统一信封 —— 所有接口都返 {code,message,data}，这里只补非信封的兜底
_fetch.on("afterResponse", (payload, meta) => {
    // Laravel 422：{message, errors:{field:[msg]}} → 取首个字段错误当 data
    if (meta.status === 422 && payload && typeof payload === "object" && "errors" in payload) {
        const first = Object.values(payload.errors || {})
            .flat()
            .find(Boolean);
        return {
            ok: false,
            status: meta.status,
            data: first || payload.message || __("admin.ui.invalid_request_parameters"),
            message: first || payload.message,
        };
    }
    return null; // 其他情况 → 让默认解析兜底
});

// ⚠️ 翻译字典不再内联注入 —— 改成 ajax 拉取（admin/app.js 在 boot 前 await loadLang()）。这里的 i18nMod 只作为 Admin.i18n 暴露给业务用。

const _form = createForm({ confirm, notify: _notify });

/** 组件注册表 —— 所有 lib 组件的唯一暴露路径（组件由框架注入给 mod，不挂 window）。 */
const libs = {
    // 声明式组件（import 即自 scan DOM）
    tree,
    autocomplete,
    slider,
    visible,
    region,
    fieldlist,
    dataForm,
    // 命令式组件（有工厂函数）
    select,
    tabulator,
    upload,
    datepicker,
    form,
    chart: chartMod, // Chart.js 封装（line / pie / 换肤重画）
};

const Admin = {
    csrf,
    csrfHeaders,   // 发请求用：优先 cookie（永不过期）→ 长驻页面别用 csrf 快照
    fetch: _fetch,
    api: _fetch, // 向后兼容别名
    notify: _notify,
    confirm,
    confirmChoice, // 多选一确认弹窗（批量 / 导出的「范围」二选一）
    loading,
    installDialog, // 插件安装弹窗（install-dialog.js）

    on,
    emit,

    /** 全局初始化收尾：按权限摘按钮；全局委托在各自 lib 模块 import 时已自注册。 */
    init(doc = document) {
        // ⚠️ 弹窗注入的 body（modal.js 调 Admin.init(body)）只按显式规则判 —— 弹窗里的按钮属于另一个资源。
        applyPerms(_perm, doc, { crud: doc === document });
        return Admin;
    },

    form: _form,
    parent,

    /** 权限上下文（按钮级权限控制）。Admin.perm.can('admin.marketplace.install') 显式规则。 */
    perm: _perm,

    url: { fix, cdn, q, parse, build, assetUrl },
    time: { debounce, throttle },
    copy,
    i18n: i18nMod, // { __, t, has, raw, loadTranslations, loadLang, reset }
    modal: { open: modalOpen, close: modalClose },
    crudTable: CrudTable, // { api: { init(opts), reload(), getCtl() } }

    util: utilMod, // { icon(Tabler), tablerGlyph, escapeHtml, debounce, throttle, normalizeHref, uid }
    formatter: formatterMod, // { normal, status, label, image, url, flag, datetime, date, content, search, phone }
    /** 组件注册表（组件的唯一入口）：tree / autocomplete / slider / select / tabulator / upload / datepicker / form。 */
    libs,
    rowActions: rowActionsMod, // btn-ajax/btn-dialog facade(mod 端用 Object.assign 扩展)

    // 主题系统：模块顶部自动 init() 一次（见末尾）；openPanel() / set() 可外部触发
    theme: themeMod, // { init, get, set, reset, colors, openPanel }

    // ⚠️ shell 专用模块（tabs / menu）不在这里挂 —— 内容页（embed 布局）不需要它们，壳页由 shell.js 自己 import 并挂 Admin.tabs。

    boot(currentModule) {
        // 先把没权限的按钮摘掉，再跑模块的 index() —— 顺序很关键：crud-table 的 needRowSelect() 按 [data-crud-action^='bulk-'] 判断多选列；按钮被摘掉 → 多选列自然不出现。
        applyPerms(_perm);

        // 工具栏按钮规范化（「刷新」只留图标）—— 在权限摘除之后跑，免得动将被摘掉的按钮。
        normalizeRefreshButtons();

        // ★ 落地页把「跳转前存下的提示」播出来 —— 提交成功后跳页 / 整页刷新，DOM 里的 toast 会随导航一起销毁 ⇒ 跳转前 defer、这里 flush。
        if (_notify) _notify.flushPending();

        // ⚠️ 只认显式声明的模块 —— 不再按 URL 猜：原先「URL 段 → mod 路径」映射表早已不可达（boot 的调用点带着 config.adminModule.name 守卫，没声明的页面进不到这里）→ 死代码，且天然猜错名字。
        //   ⇒ 后台内容页一律显式写 @adminModule('system/operation-log', 'index')。
        const cfg = currentModule || {};
        if (!cfg || !cfg.name) {
            return; // 没有模块配置 → 纯静态页，不做事
        }

        bootMod({
            name: cfg.name,
            action: cfg.action || "index",
            modsBase: "/static/admin/mods/",
            host: Admin,
            logPrefix: "[Admin]",
        });
    },
};

// 挂全局：addon 内联 <script> 依赖 window.Admin?.notify
window.Admin = Admin;

// 主题系统启动：色板由服务端注入（window.__config.theme ← PageConfig::theme()），前端不再自带副本
// ⚠️ colors[].label 存英文原文（i18n key）—— 面板渲染时由 theme.js 走 __() 翻译
themeMod.init(config.page("theme", {}), () => {});

// 全局 [data-modal] 委托 → Admin.modal.open()（模块级，core.js 被 import 即执行）
// data 属性：data-modal="true" · data-title · data-modal-size|width|height · data-modal-auto-height · data-modal-static · data-modal-fullscreen
if (typeof window !== "undefined") {
    if (!window.__linkadminModalBound) {
        window.__linkadminModalBound = true;
        window.addEventListener(
            "click",
            (e) => {
                // 浏览器原生：ctrl/meta/shift/middle-click 仍走默认行为（新窗口打开）
                if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;

                const a = e.target.closest && e.target.closest('a[data-modal="true"]');
                if (!a || !a.href) return;

                e.preventDefault();
                e.stopPropagation();

                const url = a.href;
                const title = a.dataset.title || a.textContent.trim() || __("common.ui.modal");

                if (!Admin.modal?.open) {
                    window.location.href = url;
                    return;
                }

                const opts = {
                    // ⚠️ 第 1 个参数是结果串（success / closed），载荷在第 2 个（modal.js 传的 laData）
                    // ★ 整页刷新看 reload（子页显式声明 data-success-reload="true"），不看 refresh —— refresh 是「重拉父表格」，宿主那边已经处理过了。两者都做 = 表格端点被请求两次。
                    onClose: (result, data) => {
                        if (data && data.reload) {
                            if (window.parent !== window && Admin.parent?.refresh) {
                                Admin.parent.refresh();
                            } else {
                                window.location.reload();
                            }
                        }
                    },
                };

                if (a.dataset.modalWidth) {
                    opts.width = a.dataset.modalWidth;
                } else if (a.dataset.modalSize) {
                    opts.size = a.dataset.modalSize;
                }

                if (a.dataset.modalHeight) {
                    opts.height = a.dataset.modalHeight;
                }

                if (a.dataset.modalAutoHeight === "true") {
                    opts.autoHeight = true;
                }

                if (a.dataset.modalStatic === "true") {
                    opts.closeOnBackdrop = false;
                }

                // ★ 全屏弹窗（默认关闭）—— 卡片撑满视口 + 清掉 overlay 的 padding ⇒ 「打开另一个页面」不再把当前 iframe 的内容整个换掉。
                if (a.dataset.modalFullscreen === "true") {
                    opts.startMaximized = true;
                }

                Admin.modal.open(url, title, opts);
            },
            true /* useCapture */
        );
    }
}

// 声明式控件的 mountAll；preline autoInit 之后再挂一次（preline 会重扫 [data-hs-*]）
const _v341MountAll = () => {
    if (typeof window === "undefined" || !document.body) return;
    try {
        fieldlist.mountAll(document);
    } catch (e) {
        /* silent */
    }
    try {
        dataForm.mountAll(document);
    } catch (e) {
        /* silent */
    }
    try {
        region.mountAll(document);
    } catch (e) {
        /* silent */
    }
    try {
        slider.bindAll(document);
    } catch (e) {
        /* silent */
    }
    try {
        autocomplete.bindAll(document);
    } catch (e) {
        /* silent */
    }
    try {
        tree.bindAll(document);
    } catch (e) {
        /* silent */
    }
};
if (typeof window !== "undefined") {
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", _v341MountAll);
    } else {
        _v341MountAll();
    }
}

export default Admin;
