/*!
 * web/core.js —— web 端 Web 对象（替代 /static/web/core.js）
 * ⚠️ 业务 mod（order/user/ticket/forum/…）在插件自己的 public/web/mods/ 下。
 */

import { createFetch }       from '../shared/core/fetch.js';
import { confirm }           from '../shared/overlay/dialog.js';
import { csrf, csrfHeaders }  from '../shared/core/csrf.js';
import { debounce, throttle }from '../shared/core/time.js';
import { copy }              from '../shared/core/clipboard.js';
import { fix, cdn, q, parse, build, assetUrl } from '../shared/core/url.js';
import { bootMod }            from '../shared/core/boot-mod.js';
import * as i18nMod          from '../shared/core/i18n.js';
import { open as modalOpen, close as modalClose } from '../shared/overlay/modal.js';
import { notify }            from '../shared/overlay/notify.js';
// form.js 在 web/app.js 已 import（自启 autoBind），web/core.js 不再重复 createForm
// ⚠️ ESM 模块单例 —— 这里 import 不会产生第二个实例。
import { form }           from '../shared/form/form.js';
import { createUploader, upload } from '../shared/widgets/upload.js';
import { select }         from '../shared/widgets/select.js';
import { datepicker }     from '../shared/widgets/datepicker.js';
import visible             from '../shared/form/visible.js';
import { bindSendCodeButtons } from './code.js';

const _notify = notify('web');
const _fetch  = createFetch();
// web 端只使用 Laravel {code, data, message} 协议；不注册多协议适配器

// ⚠️ 翻译字典不再内联注入 —— 改成 ajax 拉取（web/app.js 在 boot 前 await loadLang()）。这里的 i18nMod 只作为 Web.i18n 暴露给业务用。

// form 实例由 form.js 自启 autoBind 接管；这里只暴露 form.instance（手动调 submitAsync 用）
const _form = form.instance;

// 单文件上传工具工厂（shared/widgets/upload.js）：Web.upload({...}).pickAndUpload({...})
// ⚠️ 必须包一层箭头函数：直接 `const _upload = createUploader` 在 minify 后可能被同名变量 shadow。
const _upload = (...args) => createUploader(...args);

/** 组件注册表 —— 所有 lib 组件的唯一暴露路径（与 admin 端 Admin.libs 同构）。 */
const libs = {
    form,
    upload,
    select,
    datepicker,
    visible,
}

const Web = {
    csrf,
    csrfHeaders,   // 发请求用：优先 cookie（永不过期）→ 长驻页面别用 csrf 快照
    fetch: _fetch,
    api: _fetch,                            // 向后兼容别名
    notify: _notify,
    confirm,

    form: _form,
    // 验证码发送（短信 / 邮箱）—— 认证页 + 账户设置页共用一份实现。业务 mod 用 Web.sendCode.bind() 调。
    sendCode: { bind: bindSendCodeButtons },
    upload: _upload,  // 单文件上传工具工厂（shared/widgets/upload.js）：Web.upload({...}).pickAndUpload({...})
    // ⚠️ 收藏 / 投票 / 回复是 center 的论坛业务 → 已迁到 center 自己的 web mod，框架 Web 只留横切能力。

    /** 组件注册表（组件的唯一入口）。 */
    libs,

    url: { fix, cdn, q, parse, build, assetUrl },
    time: { debounce, throttle },
    copy,
    i18n: i18nMod,                          // { __, t, raw, loadTranslations, loadLang }
    modal: { open: modalOpen, close: modalClose },

    // 页面刷新（替代 admin 端的 Admin.parent.refresh）
    _reload(url) {
        if (url) {
            window.location.href = url;
        } else {
            window.location.reload();
        }
    },

    // [data-copy] 全局委托：点击带 data-copy 的按钮自动复制值（text → 直接复制；selector → 取目标节点 value / innerText）
    _bindCopy() {
        document.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-copy]');
            if (!btn) return;
            e.preventDefault();
            const raw = btn.getAttribute('data-copy') || '';
            let text = raw;
            // ⚠️ 是 selector 则取节点内容，但 URL（如 http://…）首字符 h 是 \w → 会误判走 selector 分支，querySelector 抛 SyntaxError 中断整个 handler → 必须 try/catch。
            if (/^[#.\[\w]/.test(raw)) {
                let el = null;
                try { el = document.querySelector(raw); } catch (_) { /* 非合法选择器 */ }
                if (el) {
                    text = el.value ?? el.innerText ?? el.textContent ?? raw;
                }
            }
            const ok = await copy(text);
            if (ok && _notify) {
                const original = btn.innerHTML;
                btn.innerHTML = '<i class="ti ti-check"></i> ' + i18nMod.t('web.ui.copied');
                btn.classList.add('la-btn--secondary');
                setTimeout(() => { btn.innerHTML = original; btn.classList.remove('la-btn--secondary'); }, 1200);
            }
        });
    },

    boot(currentModule) {
        // ⚠️ 页面显式声明优先：`{ name: '' }`（@webModule('')）= 本页无模块（错误页）→ 不按 URL 猜。
        //   只有 null / undefined（页面没写 @webModule）才走 URL 推导 —— 否则 404 页会去 import 一个不存在的 mod。
        const declared = currentModule !== null && currentModule !== undefined;
        const cfg = declared ? currentModule : (Web._detectModuleFromUrl() || {});

        // ★ 落地页把「跳转前存下的提示」播出来 —— 提交成功后跳页，DOM 里的 toast 会被导航一起销毁 ⇒ 跳转前 defer、这里 flush。
        if (_notify) _notify.flushPending();

        // 表单自动绑定（Parsley + 异步提交）—— 与模块加载解耦，即使 cfg 没匹配到模块也跑
        if (!window.__webFormBound) {
            window.__webFormBound = true;
            const run = () => {
                try {
                    Web.form.autoBind();
                } catch (e) {
                    console.error('[Web.boot] autoBind failed:', e);
                }
            };
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', run, { once: true });
            } else {
                run();
            }
        }

        if (!cfg || !cfg.name) {
            return;
        }

        // 业务 mod 追加 &_=<页面加载时间戳> 绕开浏览器对单一 URL 的启发式缓存（否则改完 mod 仍拿到旧内容）
        bootMod({
            name: cfg.name,
            action: cfg.action || 'index',
            modsBase: '/static/web/mods/',
            cacheBust: true,
            host: Web,
            logPrefix: '[Web]',
        });
    },

    // URL → 模块名 + action 推导
    _detectModuleFromUrl() {
        const path = window.location.pathname.replace(/\/+$/, '');
        const segs = path.split('/').filter(Boolean);

        if (segs.length === 0) {
            return { name: 'home', action: 'index' };
        }

        if (segs[0] === 'addon' && segs.length >= 2) {
            const addonName = segs[1];
            if (segs.length <= 3) {
                const resource = '/addons/' + addonName + '/web/mods/' + addonName;
                const rest = segs.slice(2);
                return { name: resource, action: rest[0] || 'index' };
            }
            const resource = '/addons/' + addonName + '/web/mods/' + segs[2];
            const rest = segs.slice(3);
            let action = rest[rest.length - 1] || 'index';
            if (action === 'create') action = 'add';
            else if (action === 'show') action = 'detail';
            return { name: resource, action };
        }

        const resource = segs[0];
        const rest = segs.slice(1);

        if (rest.length === 0) {
            return { name: resource, action: 'index' };
        }

        let action = rest[rest.length - 1];
        if (action === 'show') action = 'detail';
        if (resource === 'auth' && action === 'confirm') {
            action = 'logoutConfirm';
        }

        // 登录/注册/登出都走 auth.js
        if (resource === 'login')    return { name: 'auth', action: 'login' };
        if (resource === 'register') return { name: 'auth', action: 'register' };
        if (resource === 'logout' && action === 'index') {
            return { name: 'auth', action: 'logout' };
        }

        return { name: resource, action };
    },
};

// 挂全局：未来 addon / 第三方页面可 window.Web?.notify?.success()
window.Web = Web;

// [data-copy] 一次性自动绑定（DOMContentLoaded 时执行）
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => Web._bindCopy());
} else {
    Web._bindCopy();
}

export default Web;
