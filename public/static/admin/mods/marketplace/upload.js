/*!
 * marketplace/upload.js —— 离线安装（「本地安装」整页 + 市场页弹窗共用一份）。两个场景：整页 `/admin/marketplace/upload` → root `#addons-upload-page`（文案桶 `uploadPage`）；市场页里的弹窗 → root `#addons-upload-modal`（文案桶 `uploadModal`）。
 * ⚠️ 端点来自 `window.__config.market.urls`（服务端装配）；文案来自 `window.__config.strings.*`（服务端翻译）。场景差异**只在下面几处 `isModal` 分支**里（认证失效入口 / 结果文案 / 装完后的动作）—— 其余流程（收包 → 勾依赖 → 逐个安装 → 问测试数据）两边逐字相同。
 */

// ⚠️ **具名 import 也会触发模块副作用**（session.js import 即同步 marketAuth）—— 整页靠它拿到市场 token；市场页 browse.js 已经 import 过同一个模块（模块只求值一次）→ 这里 import 无额外副作用。
import { clearSession } from './session.js';
import { fill, t } from './lib.js';

(function () {
    var $root = document.getElementById('addons-upload-page') || document.getElementById('addons-upload-modal');
    if (!$root) return;
    var isModal = $root.id === 'addons-upload-modal';
    var ns = isModal ? 'uploadModal' : 'uploadPage';
    var maxMb = parseInt($root.getAttribute('data-max-mb') || '50', 10);

    var cfg = (window.__config && window.__config.market) || {};
    var urls = cfg.urls || {};
    var csrf = (window.__config && window.__config.csrf)
        || (document.querySelector('meta[name="csrf-token"]') || {}).content
        || '';

    /* CSRF 头 —— **优先用 cookie**（XSRF-TOKEN，Laravel 每个响应都重写 → 永不过期）。⚠️ 页面里烤的明文快照会随 session 轮换作废 → 419；cookie 里是加密串 → 必须走 X-XSRF-TOKEN 头；两个头不能同时发（服务端优先看 X-CSRF-TOKEN）。 */
    function csrfHeaders() {
        var m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
        if (m && m[1]) {
            var v = m[1];
            try { v = decodeURIComponent(v); } catch (_) { /* 不是百分号编码 → 用原值 */ }
            if (v) return { 'X-XSRF-TOKEN': v };
        }
        return csrf ? { 'X-CSRF-TOKEN': csrf } : {};
    }

    var uploadUrl = urls.uploadStore;
    var installUrl = urls.uploadInstall;
    var marketInstallUrl = urls.install;
    var enableUrl = urls.enable;

    function showPane(name) {
        var panes = $root.querySelectorAll('[data-pane]');
        for (var i = 0; i < panes.length; i++) {
            panes[i].classList.toggle('hidden', panes[i].getAttribute('data-pane') !== name);
        }
    }

    /**
     * 响应里带「市场登录已失效」标记？
     * ⚠️ 标记在 `data.auth_expired` —— 只看 `code`/`message` 分不出「登录失效」和「装失败」。
     */
    function isAuthExpired(j) {
        return !!(j && j.data && j.data.auth_expired && j.data.reauth_action === 'clear_session_and_relogin');
    }

    /**
     * 市场登录已失效 —— 两个场景的出口不同：弹窗交给 browse.js 的统一入口（清会话 + 弹登录窗，靠 window.__market 通信）；整页**没有** browse.js 的登录弹窗 → 只能清会话 + 提示去插件管理页登录。
     */
    function handleAuthExpired() {
        if (!isModal) {
            clearSession();
            window.Admin?.notify?.warn('市场登录已过期,请到插件管理页重新登录市场账号');
            return;
        }
        if (window.__market && typeof window.__market.onAuthExpired === 'function') {
            window.__market.onAuthExpired();
            return;
        }
        // 兜底：browse.js 没加载（页面结构变了）→ 至少说清楚为什么失败
        window.Admin?.notify?.warn('市场登录已过期,请重新登录');
    }

    function setResult(ok, data) {
        var pane = $root.querySelector('[data-pane="result"]');
        pane.classList.remove('border-emerald-200 dark:border-emerald-500/30', 'bg-emerald-50 dark:bg-emerald-500/10', 'border-rose-200 dark:border-rose-500/30', 'bg-rose-50 dark:bg-rose-500/10');
        if (ok) pane.classList.add('border-emerald-200 dark:border-emerald-500/30', 'bg-emerald-50 dark:bg-emerald-500/10');
        else pane.classList.add('border-rose-200 dark:border-rose-500/30', 'bg-rose-50 dark:bg-rose-500/10');

        var icon = pane.querySelector('[data-result-icon]');
        var title = pane.querySelector('[data-result-title]');
        var msg = pane.querySelector('[data-result-msg]');
        var back = pane.querySelector('[data-result-back]');   // 只有整页有（弹窗是「完成」按钮）

        icon.textContent = ok ? '✓' : '✗';
        title.textContent = ok ? t(ns, 'installed') : t(ns, 'failed');
        title.className = (isModal ? 'text-sm' : 'text-base') + ' font-semibold mb-1 ' + (ok ? 'text-emerald-900 dark:text-emerald-200' : 'text-rose-900 dark:text-rose-200');
        if (ok && data && (data.title || data.name)) {
            // ⚠️ 用**展示名**（addon.json 的 title）—— yunstep 这种别名用户看不懂。
            var label = data.title || data.name;
            if (isModal) {
                var src = data.source === 'market'
                    ? t(ns, 'marketplace')
                    : (data.source === 'local' ? t(ns, 'localZip') : (data.source || ''));
                msg.textContent = label + ' v' + (data.version || '')
                    + (src ? fill(t(ns, 'source'), { source: src }) : '');
            } else {
                msg.textContent = label + ' @ ' + (data.version || '')
                    + (data.source ? fill(t(ns, 'source'), { source: data.source }) : '');
            }
        } else {
            msg.textContent = (data && (data.error || data.message)) || t(ns, 'unknownError');
        }
        msg.className = (isModal ? 'text-xs' : 'text-sm') + ' ' + (ok ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300');
        if (back) back.classList.toggle('hidden', !ok);
        showPane('result');
    }

    /** POST + JSON → 失败抛异常（错误文案取服务端 message）。 */
    function postJson(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: Object.assign({
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }, csrfHeaders()),
            body: JSON.stringify(body),
            credentials: 'same-origin'
        })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j, status: r.status }; }); })
        .then(function (res) {
            if (!res.ok || !res.j || res.j.code !== 0) {
                var e = new Error((res.j && (res.j.message || res.j.msg || res.j.error)) || ('HTTP ' + res.status));
                // ⚠️ 把**整个信封**挂上去 —— 「市场登录已失效」的标记在 res.j.data 里；只抛一句 message 的话调用方分不出「登录失效」和「装失败」。
                e.payload = res.j;
                throw e;
            }
            return res.j.data || {};
        });
    }

    function doUpload(file) {
        // ⚠️ **不在前端拦「必须登录市场账号」** —— 本地包只给「本体」，依赖才来自市场；市场不可用时（离线装）也该能传包。
        //    市场还活着时，后端 uploadStore 会返 401 并说清原因 → 按后端的话显示即可（前端拦一道只是体验，反而会在离线时把这条路堵死）。
        if (!file.name.toLowerCase().endsWith('.zip')) {
            window.Admin?.notify?.error(t(ns, 'onlyZip'));
            return;
        }
        if (file.size > maxMb * 1024 * 1024) {
            window.Admin?.notify?.error(fill(t(ns, 'tooLarge'), { size: maxMb }));
            return;
        }

        var status = $root.querySelector('[data-status]');
        status.textContent = fill(t(ns, 'uploading'), {
            name: file.name,
            size: (file.size / 1024).toFixed(1),
        });
        showPane('uploading');

        var fd = new FormData();
        fd.append('file', file);
        // ⚠️后端 uploadStore 校验 token（本地安装也要登录市场账号）
        var auth = ((window.__config && window.__config.marketAuth) || {});
        if (auth.token) fd.append('token', auth.token);

        // ⚠️ **阶段 1**：只收包 + peek 依赖，**不安装** —— 本地安装也要「勾选依赖」，所以必须先知道依赖再装。
        fetch(uploadUrl, {
            method: 'POST',
            headers: Object.assign({
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }, csrfHeaders()),
            body: fd
        })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
            if (!res.j || res.j.code !== 0) {
                // ★ 市场登录已失效 → 清会话 / 弹登录窗（按场景走 handleAuthExpired），别只弹一句「安装失败」。
                if (isAuthExpired(res.j)) {
                    handleAuthExpired();
                    setResult(false, { error: '市场登录已过期' });
                    return;
                }
                var err = (res.j && (res.j.error || res.j.message)) || ('HTTP ' + res.status);
                window.Admin?.notify?.error(err);
                setResult(false, { error: err });
                return;
            }

            var data = res.j.data || {};

            // ⚠️ **离线装提示** —— 市场不可达时本地安装仍可继续，但**没做完整性/权限校验**、**依赖也装不上**（依赖本体在市场上）→ 说清代价，别让用户以为跟平时一样。
            if (data.offline) {
                window.Admin?.notify?.warn(t(ns, 'offlineNotice'));
            }

            // 有依赖 → 弹窗让用户勾选；无依赖 → 直接装（**用户无感**）
            // ⚠️依赖勾选与安装进度**共用同一个弹窗**（Admin.installDialog）。
            if (data.has_dependencies && (data.dependencies || []).length && window.Admin?.installDialog) {
                status.textContent = t(ns, 'checkingDeps');
                window.Admin.installDialog.showDependencies({
                    // ⚠️ 弹窗标题**恒为「安装插件」** —— 插件名放在正文首行。
                    activity: fill(t(ns, 'installTitle'), {
                        name: data.title || data.name || '',
                        version: data.version || '',
                    }),
                    description: t(ns, 'depsDesc'),
                    dependencies: data.dependencies || [],
                    confirmText: t(ns, 'confirmInstall'),
                }).then(function (picked) {
                    // picked === null → 用户点了右上角 ✕ → 取消
                    if (picked === null) { setResult(false, { error: t(ns, 'cancelled') }); return; }
                    runInstall(data, picked);
                });
                return;
            }

            runInstall(data, []);
        })
        .catch(function (e) {
            window.Admin?.notify?.error(fill(t(ns, 'networkError'), { message: e.message }));
            setResult(false, { error: e.message });
        });
    }

    /**
     * **阶段 2**：按「勾选的依赖 + 本体」**逐个插件**安装。
     * ⚠️ 本地安装也要**弹窗显示进度**，且要能看到「勾选的依赖」一个一个被装上 → 进度弹窗逐条推进；本体走 upload/install（本地 ZIP），依赖走市场 install —— 与服务端 installDependenciesFromMarket 的口径一致（依赖本来就来自市场）。
     */
    function runInstall(data, deps) {
        var status = $root.querySelector('[data-status]');
        status.textContent = t(ns, 'installing');
        showPane('uploading');

        var auth = ((window.__config && window.__config.marketAuth) || {});
        var plan = window.Admin.installDialog.buildPlan({
            main: { key: data.name, label: data.title || data.name, version: data.version },
            deps: data.dependencies || [],
            picked: deps || []
        });

        window.Admin.installDialog.run({
            activity: fill(t(ns, 'installingName'), { name: data.title || data.name || '' }),
            // ⚠️ **items 必须是完整的 plan**（不能只传 {key,label}）—— execute 拿到的就是这里的对象，`item.main` 决定「本体走本地 / 依赖走市场」；裁掉 main → 本体会被当成依赖**从市场装**（本地包白传，反而去市场下载）。
            items: plan,
            execute: function (item) {
                if (item.action === 'skip') {
                    return { ok: true, note: item.note || t(ns, 'skipped') };
                }

                if (item.action === 'enable') {
                    // 已装未启用 → 走 /enable（install 会因「已存在，请先卸载」被拒）
                    return postJson(enableUrl + '?name=' + encodeURIComponent(item.key), {})
                        .then(function () { return { ok: true, note: t(ns, 'enabled') }; });
                }

                if (item.main) {
                    // 本体：本地 ZIP 安装（upload_token 用完即删，只发一次）
                    return postJson(installUrl, {
                        upload_token: data.upload_token,
                        deps: [],
                        token: auth.token || null
                    }).then(function (d) {
                        return { ok: true, note: t(ns, 'installedV') + (d.version || ''), data: d };
                    });
                }

                // 依赖：从市场装（版本取依赖清单里满足约束的那个）
                return postJson(marketInstallUrl, {
                    name: item.key,
                    version: item.version,
                    deps: [],
                    token: auth.token || null
                }).then(function (d) {
                    return { ok: true, note: t(ns, 'installedV') + (d.version || item.version || ''), data: d };
                });
            },
            // ★装完还要在**同一个弹窗**里问「是否导入测试数据」→ 不能让 run() 的「1 秒后自动关窗」抢先关掉。
            autoClose: false
        })
        .then(function (r) {
            var mainRes = null;
            for (var i = 0; i < r.results.length; i++) {
                if (r.results[i].item.main) { mainRes = r.results[i]; break; }
            }

            if (!mainRes || !mainRes.ok) {
                var err = (mainRes && mainRes.note) || t(ns, 'failed');
                window.Admin?.notify?.error(err);
                setResult(false, { error: err });
                return;
            }

            var d = mainRes.data || {};
            if (isModal) {
                var installed = d.dependencies_installed || [];
                var missing = d.missing_dependencies || {};
                var missingKeys = Object.keys(missing);
                // ★ **能力依赖**（`ability_requires` 段）—— 与插件依赖并列。
                var missingAbilities = d.missing_abilities || {};
                var missingAbilityKeys = Object.keys(missingAbilities);

                window.Admin?.notify?.success(
                    installed.length
                        ? fill(t(ns, 'installedWithDeps'), {
                            name: d.name,
                            version: d.version,
                            deps: installed.join('、'),
                        })
                        : '✓ ' + d.name + ' @ ' + d.version
                );
                // ⚠️ **离线装**（市场不可达时放行的）→ 成功之后也要说清代价
                if (d.offline) {
                    window.Admin?.notify?.warn(t(ns, 'offlineNotice'));
                }
                if (missingKeys.length) {
                    // ⚠️ 后端给的原因已经带**展示名**（「微信小程序 SDK（未启用）」）—— 别再把插件别名（wechat-mini）拼上去，用户看不懂别名。
                    window.Admin?.notify?.warn(
                        fill(t(ns, 'depsNotReady'), {
                            list: missingKeys.map(function (k) { return '· ' + (missing[k] || k); }).join('；'),
                        })
                    );
                } else if (missingAbilityKeys.length) {
                    window.Admin?.notify?.warn(
                        '所需能力未就绪，插件暂未启用：' +
                        missingAbilityKeys.map(function (k) { return '· ' + (missingAbilities[k] || k); }).join('；')
                    );
                }
                setResult(true, d);
                //安装成功后立即刷新市场表格（mergeLocalOnlyAddons 会拉到这个新装的插件）
                if (window.__market && typeof window.__market.reload === 'function') {
                    setTimeout(window.__market.reload, 500);
                }
            } else {
                window.Admin?.notify?.success('✓ ' + (d.title || d.name) + ' @ ' + (d.version || ''));
                // ⚠️ **离线装**（市场不可达时放行的）→ 成功之后也要说清代价
                if (d.offline) {
                    window.Admin?.notify?.warn(t(ns, 'offlineNotice'));
                }
                setResult(true, d);
            }

            // ★装完问「该插件带测试数据，是否导入？」
            //    （演示种子默认不灌 —— 弱密码账号 / 假订单进客户库是事故不是功能）
            return window.Admin.installDialog.offerDemoData({
                name: d.name || data.name,
                label: d.title || data.title || d.name || data.name
            }).then(function (demo) {
                // 没有测试数据 → 弹窗还开着（autoClose 已被关掉）→ 这里自己关
                if (!demo || !demo.available) {
                    window.Admin.installDialog.close();
                }
            });
        })
        .catch(function (e) {
            // ★ 装依赖 / 装本体那两步若撞上「市场登录已失效」→ 弹窗场景同样走统一入口（否则用户看到的是「安装失败」，完全不知道要重新登录）。
            if (isModal && isAuthExpired(e && e.payload)) {
                handleAuthExpired();
                setResult(false, { error: '市场登录已过期' });
                return;
            }
            window.Admin?.notify?.error(fill(t(ns, 'networkError'), { message: e.message }));
            setResult(false, { error: e.message });
        });
    }

    // 拖拽高亮
    var choosePane = $root.querySelector('[data-pane="choose"]');
    ['dragover', 'dragenter'].forEach(function (ev) {
        choosePane.addEventListener(ev, function (e) {
            e.preventDefault();
            choosePane.classList.add('border-primary/30', 'bg-primary/5');
        });
    });
    ['dragleave', 'dragend'].forEach(function (ev) {
        choosePane.addEventListener(ev, function (e) {
            if (!choosePane.contains(e.relatedTarget)) {
                choosePane.classList.remove('border-primary/30', 'bg-primary/5');
            }
        });
    });
    choosePane.addEventListener('drop', function (e) {
        e.preventDefault();
        choosePane.classList.remove('border-primary/30', 'bg-primary/5');
        var file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
        if (file) doUpload(file);
    });

    $root.querySelector('[data-file]').addEventListener('change', function (e) {
        var file = e.target.files && e.target.files[0];
        if (file) doUpload(file);
    });

    $root.querySelector('[data-reset]').addEventListener('click', function (e) {
        e.preventDefault();
        showPane('choose');
    });

    if (!isModal) return;

    // ---------- 以下只有市场页弹窗有 ----------

    // 暴露 open/close 给外部按钮调用
    window.__addonsUploadModal = {
        open: function () {
            //未登录 admin 直接跳登录页（避免打开 modal 后上传 POST 401/302 闪退）
            if (!cfg.adminAuth) {
                var loginUrl = cfg.adminLoginUrl || '/admin/login';
                window.location.href = loginUrl;
                return;
            }
            // ★**本地安装也要登录市场账号** —— 本地包只给「本体」，依赖一律从市场装（没账号装不了依赖 / 也没有购买权限）；后端 uploadStore 也会拦一道，这里是**体验层**的第一道。
            // ★「需要先登录市场账号」的提示**只在入口处弹一次**，弹窗里不重复提示 —— 直接弹**市场账号登录窗**，登录成功后自动接着开这个上传窗（browse.js 暴露了 __market.requestLogin 钩子，内部管 pendingUploadAfterLogin）。
            var auth = ((window.__config && window.__config.marketAuth) || {});
            // ⚠️ **市场不可用 → 不拦这一道**（离线装）：市场活着时弹登录窗是合理的（付费依赖要凭据）；市场挂了还弹 → 用户登不上去（要登的就是它）→ 永远进不了这个上传窗，**本地安装被市场卡死**。
            //    市场是否可用由 browse.js 的 state.marketAvailable 判定（列表接口降级时会置 false）。
            var marketDown = !!(window.__market && window.__market.state
                && window.__market.state.marketAvailable === false);
            if (!auth.token && !marketDown) {
                if (window.__market && typeof window.__market.requestLogin === 'function') {
                    window.__market.requestLogin();
                } else {
                    // 兜底：browse.js 没加载（页面结构变了）→ 至少说清楚为什么打不开
                    window.Admin?.notify?.warn(t(ns, 'needLogin'));
                }
                return;
            }
            showPane('choose');
            if (window.HSOverlay && typeof window.HSOverlay.open === 'function') {
                window.HSOverlay.open($root);
            } else {
                // 兜底（preline 未加载时直接显示）
                $root.classList.remove('hidden');
            }
        },
        close: function () {
            if (window.HSOverlay && typeof window.HSOverlay.close === 'function') {
                window.HSOverlay.close($root);
            } else {
                $root.classList.add('hidden');
            }
        },
    };

    // Modal 内关闭按钮（结果面板的"完成"+ 顶栏 ✕）
    $root.querySelectorAll('[data-upload-close], [data-upload-close-after]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            window.__addonsUploadModal.close();
        });
    });

    // ESC 键关闭
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !$root.classList.contains('hidden')) {
            window.__addonsUploadModal.close();
        }
    });
})();
