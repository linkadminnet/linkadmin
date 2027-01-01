/*!
 * marketplace/uninstall-dialog.js —— 卸载确认弹窗（不用原生 confirm）：一次问清插件展示名 + 「同时删除数据库表」（默认不勾）；三态由弹窗自管（确认 / 处理中 / 结果）。
 * ⚠️ 与其它 dynamic modal 共用 `#addons-dynamic-modal-body`（共享容器）→ 监听器只绑一次 + 事件委托；安装弹窗是独立 DOM，不走这里。
 */

import { esc, fill, t } from './lib.js';

(function () {
    var opts = null;          // 当前这次 open() 的参数（重建面板时要用）
    var busy = false;         // 处理中 → 忽略重复点击
    var lastPurge = false;    // 上次勾没勾「同时删除数据库表」（失败重试时保持）
    var lastPurgeConfig = true; // 上次勾没勾「同时清除插件配置」（失败重试时保持）
    var bound = false;

    function bodyEl() {
        return document.getElementById('addons-dynamic-modal-body');
    }

    /* ⚠️ 勾选项按插件实际情况给：有配置项才给「清配置」（默认勾上），有表才给「删表」（默认不勾）；判定数据由 browse.js 取自 uninstall-info */
    function buildCleanupHtml(o) {
        var html = '';
        var tables = Array.isArray(o.tables) ? o.tables : [];
        var configCount = parseInt(o.configCount || 0, 10);

        if (configCount > 0) {
            html += '<label class="flex items-start gap-2.5 rounded border border-line px-3 py-2 cursor-pointer hover:border-amber-300 dark:hover:border-amber-500/30">'
                +   '<input type="checkbox" data-uninstall-purge-config class="mt-0.5 rounded border-line text-amber-600"'
                +     (lastPurgeConfig ? ' checked' : '') + '>'
                +   '<span class="flex-1 min-w-0">'
                +     '<span class="block text-sm font-medium text-fg">'
                +       fill(t('uninstall', 'clearConfig'), { count: configCount })
                +     '</span>'
                +     '<span class="mt-0.5 block text-xs text-muted">'
                +       fill(t('uninstall', 'configDesc'), { name: esc(o.pluginName || '') })
                +     '</span>'
                +   '</span>'
                + '</label>';
        }

        if (tables.length > 0) {
            // 表多的时候只列前 8 张 + 「等 N 张」—— center 有 60 张，全列出来没法看
            var shown = tables.slice(0, 8);
            var more = tables.length > shown.length
                ? ' ' + fill(t('uninstall', 'andMore'), { count: tables.length })
                : '';
            html += '<label class="flex items-start gap-2.5 rounded border border-line px-3 py-2 cursor-pointer hover:border-rose-300 dark:hover:border-rose-500/30">'
                +   '<input type="checkbox" data-uninstall-purge class="mt-0.5 rounded border-line text-rose-600"'
                +     (lastPurge ? ' checked' : '') + '>'
                +   '<span class="flex-1 min-w-0">'
                +     '<span class="block text-sm font-medium text-fg">'
                +       fill(t('uninstall', 'deleteTables'), { count: tables.length })
                +     '</span>'
                +     '<span class="mt-0.5 block text-xs text-rose-600">'
                +       t('uninstall', 'tablesIrreversible')
                +     '</span>'
                +     '<span class="mt-1 block text-[11px] break-all text-muted">' + esc(shown.join('、')) + esc(more) + '</span>'
                +   '</span>'
                + '</label>';
        }

        return html;
    }

    /* ---------- ① 确认态 ---------- */
    function buildHtml(o) {
        var label = esc(o.pluginLabel || o.pluginName || '');

        return '<div class="p-5 space-y-4">'
            + '<div class="flex items-start gap-3 rounded border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-3">'
            +   '<span class="mt-0.5 text-rose-600 text-lg leading-none">!</span>'
            +   '<div class="flex-1 min-w-0">'
            +     '<p class="text-sm font-semibold text-rose-900 dark:text-rose-200">'
            +       fill(t('uninstall', 'confirmUninstall'), { name: label })
            +     '</p>'
            +     '<p class="mt-1 text-xs text-rose-700 dark:text-rose-300">'
            +       esc(o.description || t('uninstall', 'defaultDesc'))
            +     '</p>'
            +   '</div>'
            + '</div>'
            + buildCleanupHtml(o)
            + '<p data-uninstall-error class="hidden text-xs text-rose-600"></p>'
            + '<div class="flex justify-end gap-2 border-t border-line pt-3">'
            +   '<button type="button" data-uninstall-cancel class="la-btn-default px-3 py-1.5 text-xs">' + t('uninstall', 'cancel') + '</button>'
            +   '<button type="button" data-uninstall-confirm class="la-btn-danger px-3 py-1.5 text-xs">'
            +     esc(o.confirmText || t('uninstall', 'confirm'))
            +   '</button>'
            + '</div>'
            + '</div>';
    }

    /* ---------- ② 处理中态（视觉对齐「安装中」进度弹窗）---------- */
    function buildBusyHtml(o, text) {
        var label = esc(o.pluginLabel || o.pluginName || '');
        var step = esc((o && o.steps && o.steps[0]) || t('uninstall', 'deleting'));
        // ⚠️ 处理中**不放任何按钮**（不放一个禁用的「卸载中…」按钮）→ 面板里只有转圈 + 状态文案，用户连「取消」都找不到。
        return '<div class="p-6 text-center">'
            + '<div class="mb-3 flex justify-center">'
            +   '<span class="inline-block size-10 shrink-0 animate-spin rounded-full border-2 border-primary border-t-transparent"></span>'
            + '</div>'
            + '<p class="text-sm font-semibold text-fg">'
            +   esc(text || fill(t('uninstall', 'uninstalling'), { name: label }))
            + '</p>'
            + '<p class="mt-1 text-xs text-muted">' + step + '</p>'
            + '</div>';
    }

    /** 切到处理中态：整个面板换掉 → **「取消」按钮不存在**（用户点不到） */
    function showBusy(text) {
        var b = bodyEl();
        if (b) b.innerHTML = buildBusyHtml(opts, text);
        window.__addonsDynamicModal?.lock?.();   // ESC / ✕ 也关不掉
    }

    /** 回到确认态（带红字）—— 按钮变「重试卸载」，再点会真的重新发请求 */
    function showError(msg) {
        var b = bodyEl();
        if (!b) return;
        b.innerHTML = buildHtml(opts);
        var el = b.querySelector('[data-uninstall-error]');
        if (el) {
            el.textContent = msg || '';
            el.classList.toggle('hidden', !msg);
        }
        var ok = b.querySelector('[data-uninstall-confirm]');
        if (ok) ok.textContent = t('uninstall', 'retry');
        window.__addonsDynamicModal?.unlock?.();
    }

    /* ⚠️ 事件绑定只绑一次 + 事件委托：`#addons-dynamic-modal-body` 是共享容器，每次 open 都 addEventListener 会逐次叠加 → 点「确认」触发上一次的回调 */
    function ensureBound() {
        if (bound) return;
        var body = bodyEl();
        if (!body) return;
        bound = true;

        body.addEventListener('click', function (e) {
            if (e.target.closest('[data-uninstall-cancel]')) {
                e.preventDefault();
                if (busy) return;           // 处理中 → 不许取消
                window.__addonsDynamicModal?.close();
                return;
            }

            if (e.target.closest('[data-uninstall-confirm]')) {
                e.preventDefault();
                if (busy) return;
                var box = bodyEl()?.querySelector('[data-uninstall-purge]');
                lastPurge = !!(box && box.checked);
                // ★配置也一起清（**默认清**）—— 没有这个勾选项 = 该插件压根没有配置项 → 当作「要清」（清的是空气）。
                var cfgBox = bodyEl()?.querySelector('[data-uninstall-purge-config]');
                lastPurgeConfig = !cfgBox ? true : !!cfgBox.checked;
                runConfirm(lastPurge);
            }
        });
    }

    /** ⚠️ 失败后再点一次会真的重新发请求（onConfirm 再调一遍）—— 不是摆设 */
    function runConfirm(purge) {
        busy = true;
        showBusy(fill(t('uninstall', 'uninstalling'), { name: opts.pluginLabel || opts.pluginName || '' }));

        var p;
        try {
            // ★purgeConfig = 是否连插件配置（sys_addon_config）一起清
            p = opts.onConfirm ? opts.onConfirm({ purge: purge, purgeConfig: lastPurgeConfig }) : { ok: true };
        } catch (err) {
            p = Promise.reject(err);
        }

        Promise.resolve(p)
            .then(function (res) {
                busy = false;
                if (res && res.ok === false) {
                    showError(res.message || t('uninstall', 'failed'));
                    return;
                }
                window.__addonsDynamicModal?.unlock?.();
                window.__addonsDynamicModal?.close();
            })
            .catch(function (err) {
                busy = false;
                showError((err && err.message) || t('uninstall', 'failed'));
            });
    }

    window.__addonsUninstallDialog = {
        /**
         * @param {Object} o
         *   o.title / o.pluginLabel / o.pluginName / o.description / o.confirmText
         *   o.onConfirm({purge}) → Promise<{ok:true} | {ok:false,message}>
         */
        open: function (o) {
            o = o || {};
            var modal = window.__addonsDynamicModal;

            // 没有弹窗基座 → 统一确认弹窗（再没有才原生 confirm），别把功能卡死
            if (!modal) {
                var text = fill(t('uninstall', 'confirmNative'), { name: o.pluginLabel || o.pluginName || '' });
                var ask = window.Admin && window.Admin.confirm
                    ? window.Admin.confirm(text)
                    : Promise.resolve(window.confirm(text));
                return ask.then(function (ok) {
                    if (!ok) return null;
                    return o.onConfirm ? o.onConfirm({ purge: false }) : { ok: true };
                });
            }

            opts = o;
            busy = false;
            lastPurge = false;
            lastPurgeConfig = true;   // ★配置默认清（没有配置项的插件照清）
            ensureBound();

            modal.open({
                title: o.title || t('uninstall', 'title'),
                size: 'md',
                html: buildHtml(o),
                onClose: function () {
                    busy = false;
                    opts = null;
                },
            });

            return Promise.resolve(null);
        },

        /** 关闭弹窗（外部兜底） */
        close: function () {
            window.__addonsDynamicModal?.unlock?.();
            window.__addonsDynamicModal?.close();
        },
    };
})();
