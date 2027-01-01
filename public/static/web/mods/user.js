/*!
 * user.js — 会员中心模块 JS（/user, /user/settings, /user/profile, /user/password, /logout/confirm）；表单提交全部由 web.form.autoBind() 接管，本模块只负责「纯客户端交互」（密码强度条 / 头像上传 / 换绑手机验证码）。
 * ⚠️ /logout/confirm 的路由名与本模块不同名 → logout_confirm.blade.php 用 @webModule('user', 'logout') 显式指定。
 */

/** 取翻译（web 布局已注入 window.__i18n；缺字典时回落到 key 本身）。 */
function _t(key, ...args) {
    const i18n = window.Web && window.Web.i18n;
    return i18n ? i18n.t(key, ...args) : key;
}

export default {
    /** /user —— 会员中心首页（服务端渲染，无交互） */
    index() {
        // no-op
    },

    /** /user/settings —— 账户设置：头像上传 + 换绑手机验证码（表单提交由 autoBind 接管） */
    settings() {
        bindAvatarUpload();
        bindCodeSend();
    },

    /** /user/profile —— 头像上传（表单提交由 autoBind 接管） */
    profile() {
        bindAvatarUpload();
    },

    /** /user/password —— 新密码强度可视化 */
    password() {
        bindPasswordStrength();
    },

    /** /logout/confirm —— 登出确认（「全部退出」是 POST 表单，服务端处理） */
    logout() {
        // no-op
    },
};

/* 密码强度条：4 段进度条 + 文案标签；评分 = 长度 ≥6 / ≥10 / 大小写齐全 / 数字 + 符号；颜色 = 弱 → 一般 → 良好 → 强 */
function bindPasswordStrength() {
    var input = document.getElementById('pwd-new');
    var wrap  = document.getElementById('pwd-strength');
    var label = document.getElementById('pwd-strength-label');
    if (!input || !wrap || !label) return;

    var COLORS = ['bg-slate-200', 'bg-rose-500', 'bg-amber-500', 'bg-blue-500', 'bg-emerald-500'];
    var LABELS = [
        _t('web.ui.enter_new_password'),
        _t('web.ui.weak_length_only'),
        _t('web.ui.fair_add_upper_lower_case'),
        _t('web.ui.good_includes_digits_symbols'),
        _t('web.ui.strong_length_complexity'),
    ];

    function update(pwd) {
        var score = 0;
        if (pwd) {
            if (pwd.length >= 6)  score++;
            if (pwd.length >= 10) score++;
            if (/[A-Z]/.test(pwd) && /[a-z]/.test(pwd)) score++;
            if (/\d/.test(pwd) && /[^A-Za-z0-9]/.test(pwd)) score++;
        }

        var bars = wrap.querySelectorAll('div');
        for (var i = 0; i < bars.length; i++) {
            bars[i].className = 'h-1.5 flex-1 rounded-full ' + (i < score ? COLORS[score] : 'bg-slate-200');
        }
        label.textContent = LABELS[score];
    }

    input.addEventListener('input', function (e) { update(e.target.value); });
    update(input.value);
}

/* 头像上传：点头像 → 选文件 → 客户端预校验(≤2MB / jpeg|png|webp) → XHR POST /upload → 拿 url 写入 hidden avatar_url → 即时预览 → 点「保存修改」才落库；用 XHR 而非 Web.upload（需要 onprogress 展示百分比）。
   DOM 约定：[data-avatar-block] 头像按钮 · [data-avatar-display] 头像容器 · [data-avatar-initial] 上传失败还原用 · form[data-avatar-target] 承载 hidden input[name=avatar_url]。 */
function bindAvatarUpload() {
    var block = document.querySelector('[data-avatar-block]');
    if (!block) return;

    var display     = block.querySelector('[data-avatar-display]');
    var initialEl   = block.querySelector('[data-avatar-initial]');
    var initialHTML = initialEl ? initialEl.innerHTML : '';

    var endpoint = (window.__routes && window.__routes.upload) || '/upload';
    // ⚠️ 优先读 window.__config.csrf（页面级配置的唯一出口）—— meta 只作兜底
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf     = (window.__config && window.__config.csrf)
                   || (csrfMeta && csrfMeta.getAttribute('content')) || '';

    // hidden input：view 已写死一份时直接用，没有就挂到目标 form 上
    var avatarInput = document.querySelector('input[name="avatar_url"]');
    if (!avatarInput) {
        var form = block.closest('form') || document.querySelector('form[data-avatar-target]');
        if (form) {
            avatarInput = document.createElement('input');
            avatarInput.type = 'hidden';
            avatarInput.name = 'avatar_url';
            avatarInput.value = '';
            form.appendChild(avatarInput);
        }
    }

    function setDisplay(html) { if (display) display.innerHTML = html; }

    function restoreDisplay() {
        var img = display && display.querySelector('img');
        if (img) {
            setDisplay('<img src="' + img.src + '" alt="" class="la-avatar la-avatar--lg object-cover">');
        } else if (initialHTML) {
            setDisplay(initialHTML);
        }
    }

    function notify(type, msg) {
        if (window.Web && window.Web.notify && window.Web.notify[type]) {
            window.Web.notify[type](msg);
        } else {
            alert(msg);
        }
    }

    block.addEventListener('click', function () {
        var picker = document.createElement('input');
        picker.type = 'file';
        picker.accept = 'image/jpeg,image/png,image/webp';
        picker.style.cssText = 'position:fixed;left:-9999px;top:0';
        document.body.appendChild(picker);

        picker.addEventListener('change', function () {
            var file = picker.files && picker.files[0];
            document.body.removeChild(picker);
            if (file) upload(file);
        }, { once: true });

        picker.click();
    });

    function upload(file) {
        // 1) 客户端预校验
        if (file.size > 2 * 1024 * 1024) { notify('error', _t('web.ui.avatar_exceed_2mb')); return; }
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
            notify('error', _t('web.ui.avatar_jpg_png_webp_image'));
            return;
        }

        // 2) 本地预览（半透明）
        var reader = new FileReader();
        reader.onload = function (e) {
            setDisplay('<img src="' + e.target.result + '" alt="" class="la-avatar la-avatar--lg object-cover opacity-60">');
        };
        reader.readAsDataURL(file);

        // 3) query 让服务端收紧校验
        var url = endpoint + (endpoint.indexOf('?') >= 0 ? '&' : '?')
            + 'accept=image/jpeg,image/png,image/webp&max_kb=2048';

        var fd = new FormData();
        fd.append('file', file);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.addEventListener('progress', function (e) {
            if (!e.lengthComputable) return;
            var pct = Math.round((e.loaded / e.total) * 100);
            setDisplay('<div class="la-avatar la-avatar--lg text-xs font-bold text-white">' + pct + '%</div>');
        });

        xhr.addEventListener('load', function () {
            var payload = null;
            try { payload = JSON.parse(xhr.responseText); } catch (_) { /* 非 JSON */ }

            if (xhr.status >= 200 && xhr.status < 300 && payload && payload.code === 0) {
                var fileUrl = payload.data && payload.data.url;
                if (!fileUrl) {
                    restoreDisplay();
                    notify('error', _t('web.ui.upload_succeeded_no_file_url_returned'));
                    return;
                }
                if (avatarInput) avatarInput.value = fileUrl;
                setDisplay('<img src="' + fileUrl + '?v=' + Date.now() + '" alt="" class="la-avatar la-avatar--lg object-cover">');
                notify('success', _t('web.ui.avatar_uploaded_click_save_changes_apply'));
            } else {
                restoreDisplay();
                var msg = (payload && payload.message)
                    || (payload && payload.errors
                        ? Object.values(payload.errors).flat().filter(Boolean).join('；')
                        : null)
                    || _t('web.ui.upload_failed_http_count', xhr.status);
                notify('error', msg);
            }
        });

        xhr.addEventListener('error', function () {
            restoreDisplay();
            notify('error', _t('web.ui.network_error_upload_failed'));
        });

        xhr.send(fd);
    }
}
/* 换绑手机 / 邮箱：获取验证码 —— 发码实现见框架的 code.js（挂在 window.Web.sendCode，认证页与本页共用一份）；按钮由 blade 的 data-sendcode* 标记驱动。 */
function bindCodeSend() {
    window.Web.sendCode.bind();
}
