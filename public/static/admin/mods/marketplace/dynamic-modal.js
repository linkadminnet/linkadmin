/*!
 * marketplace/dynamic-modal.js —— 通用 dynamic modal：单一弹窗 + 动态注入 html（account / config 等弹窗都走它）。
 * 用法：`window.__addonsDynamicModal.open({title, size, html, onClose})` · `close(result)` 把 result 透传给 onClose · `lock()/unlock()` 锁窗（操作进行中 ESC/✕ 不关）。模态内约定：`data-mk-cancel` = 关闭按钮；`data-mk-login-submit` / `data-mk-logout-btn` / `data-mk-demo` / `data-mk-start` 由各调用方用 document 委托处理。DOM 骨架在 admin 的 marketplace partial 里，本文件只管行为。
 */

import { t } from './lib.js';

(function () {
    var $root = document.getElementById('addons-dynamic-modal');
    if (!$root) return;
    var $title = $root.querySelector('#addons-dynamic-modal-title');
    var $body  = $root.querySelector('#addons-dynamic-modal-body');
    // ★尺寸类挂**卡片**上（不是居中容器）
    var $box   = $root.querySelector('[data-mk-modal-card]');
    if (!$title || !$body || !$box) return;

    var state = {
        onClose: null,
        isOpen: false,
        // ★ 锁窗：操作进行中（卸载 / 提交 …）时 ESC 与 ✕ 不再关弹窗，避免「操作还在跑，弹窗先没了 → 用户以为没执行」。
        locked: false,
    };

    // size → 尺寸类
    var SIZE_CLASS = {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
    };

    function applySize(size) {
        // 移除所有尺寸类
        var classes = $box.className.split(/\s+/);
        for (var i = classes.length - 1; i >= 0; i--) {
            if (/^sm:max-w-/.test(classes[i])) classes.splice(i, 1);
        }
        classes.push(SIZE_CLASS[size] || SIZE_CLASS.md);
        $box.className = classes.join(' ');
    }

    /**
     * 锁窗时把右上角 ✕ **置灰禁用**。
     * ⚠️ 只在 JS 里挡 click 不够 —— 用户点了没反应会以为按钮坏了；置灰 + disabled 才能把「操作进行中，关不掉」说出来。
     */
    function setLocked(locked) {
        var btn = $root.querySelector('[data-mk-cancel]');
        if (btn) btn.disabled = !!locked;
    }

    function open(opts) {
        opts = opts || {};
        // ★ 默认标题走框架翻译层（服务端注入）—— 查不到译文时回落成 key 本身（英文原文）
        $title.textContent = opts.title || t('modal', 'hint');
        applySize(opts.size || 'md');
        $body.innerHTML = opts.html || '';
        state.onClose = typeof opts.onClose === 'function' ? opts.onClose : null;
        state.isOpen = true;
        state.locked = false;   // 新开一个 → 解锁（锁由调用方在 open 之后按需加）
        setLocked(false);
        if (window.HSOverlay && typeof window.HSOverlay.open === 'function') {
            window.HSOverlay.open($root);
        } else {
            $root.classList.remove('hidden');
        }
    }

    function close(result) {
        state.isOpen = false;
        if (window.HSOverlay && typeof window.HSOverlay.close === 'function') {
            window.HSOverlay.close($root);
        } else {
            $root.classList.add('hidden');
        }
        var cb = state.onClose;
        state.onClose = null;
        if (cb) {
            try { cb(result); } catch (e) { /* ignore */ }
        }
        // 清空 body 防止下次复用看到旧内容
        // ⚠️ 不能无条件清：关闭后很快又 open()（如「登录窗 → 关闭 → 紧接着开依赖窗」）时，这个定时器会把新弹窗的内容也清掉 → 弹窗一片空白。→ 只有「这期间没有重新打开」时才清。
        setTimeout(function () {
            if (!state.isOpen) { $body.innerHTML = ''; }
        }, 200);
    }

    // 关闭按钮(data-mk-cancel)
    $root.addEventListener('click', function (e) {
        if (e.target.closest('[data-mk-cancel]')) {
            e.preventDefault();
            if (state.locked) return;   // ★ 锁窗中 → 不关
            close();
        }
    });

    // ESC 键关闭
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && state.isOpen && !state.locked) {
            close();
        }
    });

    window.__addonsDynamicModal = {
        open: open,
        close: close,
        // ★ 锁窗：操作进行中禁止 ESC / ✕ 关闭（调用方负责 unlock）
        lock: function () { state.locked = true; setLocked(true); },
        unlock: function () { state.locked = false; setLocked(false); },
        isLocked: function () { return state.locked; },
    };
})();
