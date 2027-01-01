/*!
 * mods/marketplace/browse.js —— 插件市场。8 列（插件/类型/版本/下载/开发者/价格/状态/操作）· 操作列 = split button（主按钮 + 版本下拉 popover）· 状态列 = toggle 开关 · 筛选 = **服务端** query（show / category / price / type / kw 复合 AND），前端不做二次过滤 · Tab 渲染 = renderTabs() 全量重画 · 弹窗统一走 __addonsDynamicModal.open({title, size, html, onClose})。
 * 服务端字段（loadCatalog）：id / name / version / versions[] / title / intro / image / price / flag · category / category_id / category_name · author / type(ext|app) / icon / gradient · owned / downloads / releaselist · installed_version / has_update / is_local_only · addon_url / config_url · author_local（true = 开发者名取自**插件自己的 addon.json** → 不可点击）。versions[] 每项含 version / min_system_version / allowed / reason / requires / compatible —— ⚠️ allowed = 「这个版本能不能用在我这儿」（四件事折成**一个**布尔 + **一个**原因；市场端算好，前端只读）。⚠️ addon_url = 插件在**站点前台**的详情页，市场端给的就是**绝对地址** → 直接甩给 <a href> 即可。
 */

// ★ 导入即完成「localStorage → window.__config.marketAuth」的同步 —— marketAuth 的真源是 localStorage（服务端不知道），页面加载时必须灌一次；改造前这段同步散在两个 blade 的内联脚本里 → 现在收在 session.js 一处。
import './session.js';
import { SESSION_KEY, clearSession as clearStoredSession, readCredentials } from './session.js';
import { fill, t } from './lib.js';

const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? '')) ?? String(s ?? '');

/* ---------------- 按钮级权限----------------
 * 每个操作按钮都对应一条 `admin.marketplace.*` 规则；⚠️ 口径与后端一致：规则在库里还不存在 → **放行**（fail-open）。没有这条规则的用户**看不到**对应按钮，而不是点了才吃 403。
 */
const permRule = {
    install:   'admin.marketplace.install',
    upgrade:   'admin.marketplace.plugins.upgrade',
    config:    'admin.marketplace.plugins.config',
    uninstall: 'admin.marketplace.plugins.uninstall',
    status:    'admin.marketplace.plugins.enable',
    view:      'admin.marketplace.market.public',
};

/** 用户是否持有该规则（没注入权限上下文 → 一律放行）。 */
const canRule = (rule) => {
    const perm = window.Admin?.perm;
    if (!perm) return true;
    return perm.can(rule);
};

/* ---------------- 插件图标兜底：背景色 + 首文字 ----------------
 * ⚠️ 方块背景是**一串 Tailwind class** —— Tailwind 4 靠静态扫描生成 CSS，class 名只出现在 JS 字符串里、又不在 `@source` 白名单 / 产物没重建时，这条 class **不会进 CSS 产物** → 方块没有背景色，而文字是白色的 → **白底白字** → 看着就是「这个插件没有图标」，**零报错、零日志**；所以只认白名单里的渐变（cfg.gradients，框架 AddonIconPalette 注入），服务端给了白名单外的值 → **回落默认色**（可见），绝不把未知 class 糊到 DOM 上。
 */
// ⚠️ 页面级配置统一走 `window.__config` —— mod 由框架用 import(绝对URL) 动态加载，import 不到框架的 config 模块，只能读全局。
const MARKET_CFG = (window.__config && window.__config.market) || {};
const DEFAULT_GRADIENT = MARKET_CFG.defaultGradient
    || 'bg-gradient-to-br from-blue-500 to-indigo-600';
const GRADIENTS = new Set([
    DEFAULT_GRADIENT,
    ...(MARKET_CFG.gradients || []),
]);

/**
 * 标题首文字 —— 按 **code point** 取（[...s][0]）。
 * ⚠️ 不用 slice(0,1)：它按 UTF-16 code unit 切 → 生僻字（𠮷）/ emoji 被截成半个 → 半个乱码。
 */
const firstChar = (s) => {
    const t = String(s ?? '').trim();
    return t ? [...t][0] : '?';
};

/* ---------------- 工具 ---------------- */
/* ---------- 「有没有更新」—— ★ **市场端说了算** ----------
 * ⚠️ 原来前端自己比版本 ⇒ 认不出预发布号 + 规则散落三处 → 口径容易打架；现在**市场端算好**（`has_update` / `can_upgrade`）→ 前端只读标志位，其中 `can_upgrade` = **有更新**（**不看有没有权限**）—— 没买 / 授权过期 / 平台不兼容 → 也照样给「升级」入口，由版本下拉里逐版本灰显 + 原因说清「为什么升不了」；老市场端不返它 → 回落 `has_update`。
 */
const isUpgradable = (p) => p.can_upgrade === true || (p.can_upgrade === undefined && p.has_update === true);

/* ---------- 版本下拉浮层：portal 到 body + 放不下就向上翻 ----------
 * ★ 根因 = 浮层祖先里有**两处 overflow:hidden**（Tabulator 自带样式 + 框架设计系统组件裁圆角）→ 浮层一旦越过列表下边界就被**整个裁掉**；连 `position:fixed` 都救不了（祖先的 `transform:translateZ(0)` 让它成了 fixed 元素的**包含块**）⇒ 唯一可靠的做法 = **把浮层挂到 body 上**；★ **放不下就向上翻**（两边都不够 → 就地截断 + 内部滚动）。⚠️ **这一段放在模块层（不在 index() 里面）** —— 后台的 mod 引导存在**双实例**：index() 会被调用两次 ⇒ 同一个悬停会开出**两份**浮层。
 */
const DROP_MARGIN = 8;        // 浮层与视口边缘的留白
const DROP_MIN_HEIGHT = 64;  // 极端小视口时面板的最小高度（再小就没法点版本了）

let dropState = null;   // { group, menu, h } —— 当前打开的版本下拉（menu = body 上的浮层副本）

/** 收起版本下拉：body 上的浮层副本直接摘掉。 */
function closeVersionDrop() {
    if (!dropState) return;
    const { group, menu } = dropState;
    dropState = null;
    menu.remove();
    const trig = group && group.isConnected ? group.querySelector('[data-mk-drop-trigger]') : null;
    if (trig) trig.setAttribute('aria-expanded', 'false');
}

/**
 * 按触发按钮的位置给浮层定位；下方放不下就向上翻。
 * @param {number} h 浮层内容高度（打开时量一次，滚动重定位时复用 —— 免得每次滚动都强制重排）
 */
function positionVersionDrop(h) {
    if (!dropState) return;
    const { group, menu } = dropState;
    const trig = group.querySelector('[data-mk-drop-trigger]') || group;
    const r = trig.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;

    const below = Math.max(0, vh - r.bottom - DROP_MARGIN);   // 下方可用高度
    const above = Math.max(0, r.top - DROP_MARGIN);           // 上方可用高度
    let dir;
    let maxH;
    if (h <= below) {           // 下方放得下 → 向下展开
        dir = 'down'; maxH = h;
    } else if (h <= above) {    // 只有上方放得下 → 向上展开
        dir = 'up'; maxH = h;
    } else if (above > below) { // 两边都不够 → 取空间大的一边，并截断 + 内部滚动
        dir = 'up'; maxH = above;
    } else {
        dir = 'down'; maxH = below;
    }
    // 极端小视口时也别塌成 0
    maxH = Math.max(DROP_MIN_HEIGHT, Math.min(maxH, vh - DROP_MARGIN * 2));
    menu.style.maxHeight = Math.round(maxH) + 'px';
    menu.style.overflowY = maxH < h ? 'auto' : 'visible';
    menu.style.maxWidth = (vw - DROP_MARGIN * 2) + 'px';

    // 宽度在定完高度上限之后再量 —— 加了内部滚动条宽度会变
    const w = menu.offsetWidth;
    // 右边对齐触发按钮（右边缘贴着），再夹进视口
    const left = Math.max(DROP_MARGIN, Math.min(r.right - w, vw - w - DROP_MARGIN));
    menu.style.left = Math.round(left) + 'px';
    menu.style.top = Math.round(dir === 'up' ? r.top - maxH : r.bottom) + 'px';
}

/** 打开版本下拉：把 <ul> **复制**一份挂到 body 上定位（脱离表格的 overflow 裁切）。 */
function openVersionDrop(group) {
    if (!group) return;
    const src = group.querySelector('[data-mk-drop-menu]');
    if (!src) return;
    if (dropState && dropState.group === group) { positionVersionDrop(dropState.h); return; }
    closeVersionDrop();
    // ★ 用**副本**而不是把原 <ul> 搬走 —— 搬走会让浏览器给「刚被摘掉的那个节点」补一个 mouseout（relatedTarget=null），我们的 mouseout 委托会当成「鼠标移开了」→ 刚打开就立刻被关掉。复制一份没有这个问题（原 <ul> 一直留在单元格里当数据源）。
    const menu = src.cloneNode(true);
    menu.removeAttribute('data-mk-drop-menu');
    menu.classList.remove('hidden');
    menu.style.position = 'fixed';
    menu.style.right = 'auto';
    menu.style.zIndex = '9999';
    menu.style.maxHeight = 'none';
    document.body.appendChild(menu);
    const trig = group.querySelector('[data-mk-drop-trigger]');
    if (trig) trig.setAttribute('aria-expanded', 'true');
    const h = menu.offsetHeight;          // 内容高度（不设上限时量）
    dropState = { group, menu, h };
    positionVersionDrop(h);
}

/* 版本下拉的交互 —— **全部挂在 document 上做委托**：浮层副本挂在 body 上（不在按钮组里了）→ 不委托就拦不到它的 hover / click。
 * ⚠️ **只有「更多」那个箭头按钮能开下拉** —— 安装 / 升级的图标按钮自己带 data-tip 悬浮提示，整组一起触发会让提示和下拉叠在一起。⇒ 触发元素从「整个按钮组」收窄成「箭头按钮」；箭头也因此**不再挂 title**（原生 title 延迟 1s 弹出，正好盖在下拉上）→ 只留 aria-label。 */
document.addEventListener('mouseover', (e) => {
    const trig = e.target.closest ? e.target.closest('[data-mk-drop-trigger]') : null;
    if (!trig) return;
    const group = trig.closest('[data-mk-drop]');
    if (group) openVersionDrop(group);
});
document.addEventListener('mouseout', (e) => {
    if (!dropState) return;
    const { group, menu } = dropState;
    const trig = group.querySelector('[data-mk-drop-trigger]');
    const to = e.relatedTarget;
    // 鼠标还在箭头按钮或浮层面板里 → 不收起（否则按钮 → 面板的路上会闪一下）
    if (to && ((trig && trig.contains(to)) || menu.contains(to))) return;
    // ★ relatedTarget 为空 = 可能是「节点被摘掉」补发的合成 mouseout，也可能是鼠标真的移开了 → 用指针位置复核一次（还在箭头/浮层上方就不关）
    if (!to) {
        const el = document.elementFromPoint(e.clientX, e.clientY);
        if (el && ((trig && trig.contains(el)) || menu.contains(el))) return;
    }
    closeVersionDrop();
});
document.addEventListener('focusin', (e) => {
    const trig = e.target.closest ? e.target.closest('[data-mk-drop-trigger]') : null;
    if (!trig) return;
    const group = trig.closest('[data-mk-drop]');
    if (group) openVersionDrop(group);
});
document.addEventListener('focusout', (e) => {
    if (!dropState) return;
    const { group, menu } = dropState;
    const to = e.relatedTarget;
    if (to && (group.contains(to) || menu.contains(to))) return;
    closeVersionDrop();
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeVersionDrop();
});
// 页面滚动 / 窗口尺寸变化 → 触发按钮已经移位，而浮层是 fixed 定位不会跟着动 → 跟着重新定位
window.addEventListener('scroll', () => { if (dropState) positionVersionDrop(dropState.h); }, true);
window.addEventListener('resize', () => { if (dropState) positionVersionDrop(dropState.h); });

/* ---------------- 入口 ---------------- */
export async function index(Admin) {
    const A = Admin;
    const root = document.getElementById('addons-market');
    if (!root) return;

    const $  = (sel) => root.querySelector(sel);
    const $$ = (sel) => Array.from(root.querySelectorAll(sel));

    const cfg = (window.__config && window.__config.market) || {};
    const getAuth = () => (window.__config && window.__config.marketAuth) || { token: '' };

    /* ---------- CSRF token（★ ）----------
     * ⚠️ **不要再用「页面渲染时烤进 JS 的 cfg.csrf」** —— 那是**快照**，会失效：Laravel 的 `Session::regenerate()`（登录 / 退出 / 跨端一键登录）**会重新生成 CSRF token** → 页面还开着时快照就作废了 → 页面上**任何** POST 都 419。✅ **现取**：`XSRF-TOKEN` cookie（Laravel 每个响应都重写 → 永远是最新值）；⚠️ cookie 里是**加密值**（JS 解不开）→ 必须走 **`X-XSRF-TOKEN`** 头，`X-CSRF-TOKEN` 头要的是**明文** token；cookie 不存在 → 回落到页面 meta 里的明文 token；⚠️ 两个头**不能同时发**（旧的快照会赢 → 白改）。
     */
    function csrfHeaders() {
        const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
        if (m && m[1]) {
            let v = m[1];
            try { v = decodeURIComponent(v); } catch (_) { /* 不是百分号编码 → 用原值 */ }
            return { 'X-XSRF-TOKEN': v };
        }
        return { 'X-CSRF-TOKEN': cfg.csrf || '' };
    }

    /** 取一张图形验证码（市场端出题）—— 图片是 data URI 内联，浏览器不直连市场主机。 */
    async function loadCaptcha() {
        const img = document.querySelector('[data-mk-captcha-img]');
        const row = document.querySelector('[data-mk-captcha-row]');
        if (!img || !row) return;
        img.onclick = loadCaptcha;   // 点图换一题（每次重新绑定，避免叠加监听）
        const hide = () => { state.captchaToken = ''; row.classList.add('hidden'); };
        try {
            const r = await fetch(cfg.urls?.captcha || '/admin/marketplace/captcha', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            const j = await r.json();
            if (j.code === 0 && j.data && j.data.image) {
                state.captchaToken = j.data.form_token || '';
                img.src = j.data.image;
                row.classList.remove('hidden');
            } else {
                // ⚠️ 市场端**没启用**验证码 / 服务不可用 → **不显示这一行**（前端不挡登录）
                hide();
            }
        } catch (e) {
            console.warn('[marketplace] 取验证码失败', e);
            hide();
        }
    }

    /** CSRF 失败（419 / 报文里带 CSRF）→ 给中文提示，别把英文原文甩给用户。 */
    function csrfErrorText(msg) {
        const s = String(msg || '');
        return /csrf/i.test(s) ? '登录态已过期，请刷新页面后重试' : s;
    }

    const state = {
        category: '',
        price: 'all',
        type: 'all',
        showLocal: false,
        // ★ 「已购插件」视图 —— 只显示市场买过的插件（换数据源）
        showOwned: false,
        keyword: '',
        user: null,
        // ⚠️ 市场是否可用（false = 市场不可达 → 表格降级成「本地插件」）；市场地址写死在引擎仓 ⇒ 没有「未配置」这个状态，只有「不可达」
        marketAvailable: true,
        marketError: '',
        // 市场站点级信息(站点地址 / 注册地址 / 插件分类 / 开发者主页前缀)—— boot 时异步拉,见 fetchMarketConfig()
        marketConfig: { site_url: '', register_url: '', categories: [], my_addons_url: '', developer_url_prefix: '' },
        // ★ 市场用户信息（**实时**的已购插件数）—— 会员信息弹窗用
        profile: null,
        // ★ profile 拉取失败的原因：'' = 正常 · 'expired' = 市场登录失效 · 'unreachable' = 市场连不上 —— 有了它，「会员信息」弹窗才能说清显示的是实时数据还是上次登录的旧快照
        profileError: '',
        // ★ 图形验证码的 form_token（市场端出题时给的）—— 提交时拼成 `<key>:<字符>`
        captchaToken: '',
    };

    /* ★ 点「本地安装」时**没登录** → 先弹登录窗，登录成功后**自动接着开上传窗**（别让用户再点一次按钮）。
     *   ⚠️ 本地安装也要登录市场账号：本地包只给「本体」，依赖一律从市场装。 */
    let pendingUploadAfterLogin = false;
    /* ★ 「安装 / 升级」时没登录 → 弹登录窗，登录成功后**自动接着装**（{kind:'install'|'upgrade', name, version}）。 */
    let pendingActionAfterLogin = null;
    // 运行态（mod ↔ 视图 partial 共享）统一挂 window.__market
    window.__market = window.__market || {};
    window.__market.state = state;

    /* ★ 给「上传窗」一个「请弹登录窗」的入口 —— 上传窗自己也会校验登录态（未登录时它不该直接开）→ 走这个钩子弹登录窗，登录成功后自动接着开上传窗（与 browse.js 内部同一条路径）。
     *   ⚠️ 别再弹「本地安装插件需要先登录市场账号」的 toast —— 那个提示是多余的（用户点「本地安装」本来就知道要装插件），直接弹登录窗即可。 */
    window.__market = window.__market || {};
    window.__market.requestLogin = function () {
        pendingUploadAfterLogin = true;
        openLoginModal();
    };

    /* ★ 「市场登录已失效」的**统一入口** —— 上传窗（另一个 mod 文件）也走这一条。
     *   ⚠️ 三个入口（会员信息 / 已购插件 / 本地安装）必须**同一个反应**：清会话 + 弹市场登录窗 —— 否则用户看着「我还登录着」，点别的功能却被弹登录窗。
     */
    window.__market.onAuthExpired = function () {
        handleMarketAuthExpired();
    };

    /* ---------- 数据源：Tabulator 自带 ajaxURLGenerator ----------
       服务端已支持 query params: token(请求头 X-Token) / show=market|local / category=<name> / price=all|free|paid / type=ext|app / kw=<keyword>；★ type 原来在前端用 setFilter 二次过滤，而分页是 remote 模式（每页只拿 20 行）→ 分页器的「共 N 条 / M 页」用的是服务端的 total，切类型后纹丝不动；setFilter 只筛当前页那 20 行 → 翻页会漏行。现在 type 走服务端过滤，前端不再做任何客户端过滤。⚠️ 不要新加 query param 到 url —— 服务端没认,会被忽略。 */
    const marketDataURL = cfg.ajaxURL || '/admin/marketplace/market/list';
    // ★ 「已购插件」视图的另一个数据源（已购清单端点）—— 返回形状与 market/list 同构（code / data / total / page / last_page）→ 前端只是换个 URL
    const ownedDataURL  = cfg.urls?.owned || '/admin/marketplace/my-addons';
    const baseURL = () => (state.showOwned ? ownedDataURL : marketDataURL);
    let allRows = [];   // 当前 ajax 拉到的这一页数据
    let serverTotal = 0;         // 服务端返的真实 total(供 paginationCounter 显示用)

    /* ---------- Tabulator 表实例 ---------- */
    let table = null;
    let tableReady = false;   // tableBuilt 事件之后才 true;syncTable 在此之前 gate 住
    let pendingSync = null;   // tableReady 之前调到的 syncTable,先 hold promise resolver

    /* ---------- 给当前表注入最小容器高度(只 scope 当前表格,不动其他 Tabulator 实例) ----------
       即便没数据(placeholder 状态),table 容器也保持 ~480px 高度,不被 placeholder 仅一小条挤出；带数据时由 row 自身决定高度。CSS selector scope 在 #addons-market-table 下避免污染 admin 其他 Tabulator。*/
    const _rowHeightStyle = document.createElement('style');
    _rowHeightStyle.textContent = `
        #addons-market-table { display: block; min-height: 320px; }
        #addons-market-table .tabulator { min-height: 320px; }
        #addons-market-table .tabulator-tableholder { min-height: 320px; }
    `;
    document.head.appendChild(_rowHeightStyle);

    /**
     * 客户端二次过滤 —— 已删除：分页是 remote 模式，setFilter 只筛当前页那 20 行 → 翻页会漏行；现在 show / category / price / type / kw 全部由服务端过滤（见 ajaxURLGenerator）。
     */

    /**
     * 顶部提示条 —— 市场不可用时提示「已降级为本地模式」，而不是让用户对着一个空表格猜是不是插件全没了。
     */
    function renderMarketBanner() {
        const el = $('[data-mk-market-banner]');
        if (!el) return;
        if (state.marketAvailable) {
            el.classList.add('hidden');
            el.innerHTML = '';
            return;
        }
        const msg = state.marketError || '市场服务不可用，当前仅显示本地插件。';
        el.classList.remove('hidden');
        el.innerHTML = `
            <div class="flex items-start gap-2.5 rounded border border-amber-200 dark:border-amber-500/30 bg-amber-50 dark:bg-amber-500/10 px-3.5 py-2.5">
                <i class="ti ti-alert-triangle mt-0.5 shrink-0 text-amber-600 text-base"></i>
                <div class="min-w-0">
                    <p class="text-xs font-medium text-amber-800 dark:text-amber-200">市场服务不可用 —— 已切换为「本地插件」模式</p>
                    <p class="mt-0.5 text-[11px] leading-relaxed text-amber-700 dark:text-amber-300">${esc(msg)} 本地插件的启用 / 禁用 / 卸载 / 配置与 <b>本地 ZIP 安装</b> 均不受影响。</p>
                </div>
            </div>`;
    }

    /* ---------- 空状态（Tabulator placeholder）----------
     * ⚠️ **Tabulator 的 placeholder 是「表里没有行」时显示的内容 —— 不是加载态。** 这里原来写死 `'加载中...'` → 一个本地插件都没有时表里 0 行 → 「加载中...」就永远挂在表中间。★ 现在 **placeholder 只管空态**（拉完还是 0 行 → 按当前筛选维度给文案）；加载中 / 加载失败都走 Tabulator 自带的 alert 遮罩 —— 别自己再写一份「加载中…」，否则和自带遮罩叠成**两个**加载提示。
     */
    const placeholderEl = document.createElement('div');
    placeholderEl.className = 'space-y-1 py-6 text-center';

    /** 写 placeholder 文案（placeholder 是常驻 DOM 节点，改内容即可，不用重建表） */
    function setPlaceholder(html) {
        placeholderEl.innerHTML = html;
    }

    /** 空态文案 —— 按当前筛选维度给不同说法，别把「没插件」和「没搜到」混成一句 */
    function emptyStateHtml() {
        // 本地维度（本地插件 chip / 市场不可用降级）→ 0 行 = 本地一个插件都没有
        if (state.showLocal || !state.marketAvailable) {
            // ⚠️ 本地视图下也能选类型 → 0 行未必是「一个插件都没有」，也可能是「这个类型下没有」—— 两种说法要分开（否则用户以为插件被卸载了）
            if (state.marketAvailable && state.type !== 'all') {
                return `<p class="text-sm font-semibold text-fg">该类型下暂无本地插件</p>
                        <p class="text-xs text-muted">点「全部」看看其它类型</p>`;
            }
            return `<p class="text-sm font-semibold text-fg">暂无本地插件</p>
                    <p class="text-xs text-muted">点右上角「本地安装」上传插件包，或到市场安装</p>`;
        }
        if (state.keyword) {
            return `<p class="text-sm font-semibold text-fg">没有匹配的插件</p>
                    <p class="text-xs text-muted">换个关键词试试</p>`;
        }
        // ★ 已购视图 → 0 行 = 一个都没买过（说清楚，别让用户以为坏了）
        if (state.showOwned) {
            return `<p class="text-sm font-semibold text-fg">还没有已购插件</p>
                    <p class="text-xs text-muted">在市场购买插件后，这里会列出你买过的插件及其状态</p>`;
        }
        // 类型分段是**服务端**过滤（type=ext|app）→ 0 行时也走这里
        if (state.type !== 'all') {
            return `<p class="text-sm font-semibold text-fg">该类型下暂无插件</p>
                    <p class="text-xs text-muted">点「全部」看看其它类型</p>`;
        }
        if (state.category) {
            return `<p class="text-sm font-semibold text-fg">该分类下暂无插件</p>
                    <p class="text-xs text-muted">点右上角「刷新」重新拉取</p>`;
        }
        return `<p class="text-sm font-semibold text-fg">市场暂无插件</p>
                <p class="text-xs text-muted">点右上角「刷新」重新拉取</p>`;
    }

    /** 触发 Tabulator 重拉：ajaxURLGenerator 重算 URL（show / category / price 从 state 注入 query）；★ 等 tableBuilt 之后再 setData，否则 Tabulator 抛「Table Not Initialized」。 */
    async function syncTable() {
        if (!table) return;
        if (!tableReady) {
            // hold:把 syncTable 的执行体延迟到 tableBuilt 之后再跑
            return new Promise((resolve) => { pendingSync = async () => { await syncTableCore(); resolve(); }; });
        }
        return syncTableCore();
    }

    async function syncTableCore() {
        if (!table || !tableReady) return;
        // 表格要重绘 → 当前展开的版本下拉挂在 body 上、位置会失效 → 先收起
        closeVersionDrop();
        const show = state.showLocal ? 'local' : 'market';
        cfg._show     = show;
        cfg._category = state.category || '';
        cfg._price    = state.price    || 'all';
        // ★ 切 filter / tab / show 都重置到 page 1 —— remote 分页不会自动重置，否则从 page 3 切到只剩 1 页的 filter，Tabulator 还在请求 page 3 → 0 rows
        cfg._page = 1;
        // ★ 主动把 baseURL 喂给 setData() 触发 ajaxURLGenerator；不要依赖实例化时的 ajaxURL 配置 —— 那个会让「new Tabulator()」和「syncTable」都发请求（首次双发）
        await table.setData(baseURL());
        cfg._page = null;   // 清掉 —— 之后用户翻页由 _params.page 自然接管
        renderTabs();
    }

    /* ---------- Session(localStorage) ---------- */
    function loadSession() {
        try { state.user = JSON.parse(localStorage.getItem(SESSION_KEY)) || null; }
        catch { state.user = null; }
    }
    function saveSession() {
        localStorage.setItem(SESSION_KEY, JSON.stringify(state.user));
        // ★ 同步 window.__config.marketAuth —— 它原本只是页面加载时从 localStorage 取的一次性快照，页内登录成功后没人更新它 → 之后 getAuth() 拿到的还是空 token → 安装 / 本地安装发出去的凭据是空的（后端判「未登录」→ 401）
        // ⚠️ 凭据取顶层（市场的 /login 响应把 token 放在顶层，userinfo 里没有 token）—— 取错层 → marketAuth 停在空 → 表现成「本地安装弹登录、已购插件没数据」
        const { token } = readCredentials(state.user);
        if (token) {
            window.__config = window.__config || {};
            window.__config.marketAuth = {
                token,
            };
        }
    }
    function clearSession() {
        // ⚠️ 存储层的清理（localStorage + window.__config.marketAuth）走 session.js 的那一份 —— 原来这里是另一份实现，两处各写一遍 → 改一处漏一处
        clearStoredSession();
        state.user = null;
    }

    function renderAccountBtn() {
        const btn = $('[data-mk-account-label]');
        /* ⚠️ 未登录时的文案**沿用服务端渲染的那句** —— 原来这里硬编码「登陆会员账号」→ 服务端给「会员信息」、JS 又改成「登陆会员账号」→ 两处口径打架。
         *   ⚠️ 首次调用时把原句存下来，后续登录/登出只换 username，不动这句。 */
        if (!btn) return;
        if (!btn.dataset.defaultLabel) {
            btn.dataset.defaultLabel = (btn.textContent || '').trim();
        }
        btn.textContent = state.user?.username || btn.dataset.defaultLabel;
    }

    /* ---------- 登录失效的**两个层次**（★ 别混）----------
     * A 层 = **后台管理员会话**（admin session；默认 8 小时**滑动**过期，勾了「记住我」按 30 天）→ admin.auth 中间件返 `{code: 401}` → 跳后台登录页；B 层 = **市场账号登录**（localStorage 里的 uid/token）→ 市场端 401/403 → `{auth_expired: true}` → 清会话 + 弹市场登录窗。⚠️ 原来只有 B 层有反应、且只有「已购插件」那一条路走得到：「会员信息」把失败**默默吞掉**、回落旧快照 → 用户看着「我还登录着」，点别的功能却被弹登录窗 → 交互对不上；A 层在这页**完全没处理** → 表格空 + 「拉取市场列表失败」。
     */
    function handleAdminSessionExpired() {
        window.Admin?.notify?.warn('后台登录已过期,请重新登录');
        // ⚠️ 跳后台登录页（带回跳地址）—— 本页跑在后台壳的 iframe 里，所以只换 iframe 的 location，壳页不动。
        window.location.href = cfg.adminLoginUrl || '/admin/login';
    }

    /** 市场账号登录失效 → 清会话 + 弹市场登录窗（三个入口共用这一条路）。 */
    function handleMarketAuthExpired() {
        window.dispatchEvent(new CustomEvent('market:reauth-required'));
    }

    /* ---------- 选中态右上角的「叉叉」（★ ）----------
     * 「本地插件」/「已购插件」选中后右上角出现一个小叉叉；**点叉叉 = 退出选中**（等价于再点一次按钮本身）。⚠️ 显隐用 `hidden` **切换**（classList.toggle）—— 叉叉是「外层 span 只挂 hidden + 内层 span 挂 flex」两层结构，所以同一元素上不会同时出现 `hidden` 与 `flex` 两个 display 类（不靠产物里的先后顺序）。
     */
    function renderClearBadges() {
        const on = { local: !!state.showLocal, owned: !!state.showOwned };
        $$('[data-mk-clear]').forEach((el) => {
            el.classList.toggle('hidden', !on[el.dataset.mkClear]);
        });
    }

    /* ---------- 「已购插件」按钮---------- *
     * 未登录市场账号 → **不显示**（没账号就没有「已购」这回事）。已登录 → 显示；激活时按钮换成 primary 底色。⚠️ 显隐用 `hidden` **切换**（classList.toggle），激活底色用 la-btn-* **切换** —— **不要整个替换 className**（会把 la-btn-default 一类的组件类一起换掉）。
     */
    function renderOwnedBtn() {
        const btn = $('[data-mk-owned]');
        if (btn) {
            const logged  = !!state.user;
            const active  = logged && state.showOwned;
            btn.classList.toggle('hidden', !logged);
            btn.classList.toggle('la-btn-primary', active);
            btn.classList.toggle('la-btn-default', !active);
        }
        renderClearBadges();
    }

    /* ---------- 市场站点级信息（一个接口拿全） ----------
     * `GET /admin/marketplace/market/config` → { site_url, register_url, categories[] }。⚠️ 这三样都是**市场侧才知道**、后台页面又要**同时**用到的（register_url → 登录弹窗的「立即注册 ↗」；categories → 顶部一级页签），拆成多个接口 = 多条链路，所以合成一个；值**不写死在前端** —— 现在**只认市场给的**：市场没给 / 不可达 → 一律空串（不显示「立即注册」这一行），**不做本地兜底**；⚠️ **懒加载**：不塞进首屏渲染期（跨主机时要等一次市场 HTTP，超时 5s → 拖住页面）。
     */
    let marketConfigPromise = null;

    function fetchMarketConfig() {
        if (!marketConfigPromise) {
            marketConfigPromise = fetch(cfg.urls?.marketConfig || '/admin/marketplace/market/config', {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            })
                .then((r) => (r && r.ok) ? r.json() : null)
                .then((j) => {
                    const d = (j && j.data) ? j.data : (j || null);
                    if (!d) return { site_url: '', register_url: '', categories: [], my_addons_url: '', developer_url_prefix: '' };
                    return {
                        site_url:     String(d.site_url || ''),
                        register_url: String(d.register_url || ''),
                        categories:   Array.isArray(d.categories) ? d.categories : [],
                        // ★ 「已购插件」列表页的**绝对地址**（市场给的）—— 会员信息弹窗点数字就跳它
                        my_addons_url: String(d.my_addons_url || ''),
                        // ★ 开发者个人主页的地址前缀（形如 https://中心站/u/）—— 「开发者」列点它 → 跳 center web 的开发者个人主页
                        developer_url_prefix: String(d.developer_url_prefix || ''),
                    };
                })
                .catch(() => ({ site_url: '', register_url: '', categories: [], my_addons_url: '', developer_url_prefix: '' }));
        }
        return marketConfigPromise;
    }

    /* ---------- 市场用户信息（**实时**的已购插件数） ----------
     * ⚠️ 为什么不能只读 `/login` 那次返回的 owned_count：登录响应被存进浏览器 localStorage ⇒ 后台后来手工开通 / 屏蔽 / 过期了授权，弹窗仍显示**登录那一刻**的数字。⇒ 每次开弹窗都重新问一次市场（uid + token 由市场端验签）。
     */
    async function fetchProfile() {
        const auth = getAuth();
        if (!auth.token) {
            state.profile = null;
            state.profileError = '';
            return null;
        }
        try {
            const r = await fetch(cfg.urls?.userinfo || '/admin/marketplace/user', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ token: auth.token }),
                credentials: 'same-origin',
            });
            const j = await r.json();
            const d = (j && j.data) ? j.data : null;
            state.profile = d || null;

            // ⚠️ 三种失败要分开（原来一律 state.profile = null → 弹窗回落旧快照 → 用户以为还登录着）：① 市场 token 失效（data.auth_expired）→ 清市场会话 + 弹市场登录窗；② 后台会话失效（code=401，admin.auth 中间件返的）→ 跳后台登录页；③ 市场连不上 → 不是登录失效 → 保留旧快照，但弹窗里要说明这是上次的数据
            if (d && d.auth_expired) {
                state.profileError = 'expired';
                handleMarketAuthExpired();
            } else if (j && j.code === 401) {
                state.profileError = 'expired';
                handleAdminSessionExpired();
            } else if (!d) {
                state.profileError = 'unreachable';
            } else {
                state.profileError = '';
            }

            return state.profile;
        } catch (e) {
            state.profile = null;
            // 网络 / 市场不可达 —— **不等于**登录失效：旧快照还能看，但要说明它是旧的。
            state.profileError = 'unreachable';
            return null;
        }
    }

    /* ---------- 弹窗 helpers(走 __addonsDynamicModal) ---------- */

    /**
     * 登录窗**开着就别再开一次** —— 重开会把用户已经填的账号密码冲掉（「登录失效」可能连着来两次：表格 401 + 会员信息 401）；也顺带解决「弹窗闪两次」的观感问题。
     */
    let loginModalOpen = false;

    /** ⚠️ 「市场会话过期」的被动提示只弹一次（用户主动点安装那条路不受限）—— 否则用户关掉弹窗后，表格每次刷新都会再拿到 auth_expired → 反复弹窗把页面挡住。 */
    let marketReauthPrompted = false;

    async function openLoginModal() {
        if (!window.__addonsDynamicModal) return;
        if (loginModalOpen) return;
        // ⚠️ **市场不可用 → 不弹登录窗** —— 市场账号只在市场那边有意义 → 市场挂了还弹登录框，用户登了也是白登。
        if (!state.marketAvailable) {
            window.Admin?.notify?.error(state.marketError || '市场服务不可用，无法登录会员账号。');
            return;
        }
        loginModalOpen = true;

        /* ★ **必须先等市场配置** —— 「立即注册」的地址是**市场给的**（market/config 端点）。
         *   配置是**懒加载**的（首屏不 await 它，免得跨主机时拖住渲染）→ 页面刚打开就撞上「登录失效」时配置还没到 → 弹窗里「立即注册」那一行会**整行不见**。这里 await 一下（promise 有缓存 → 不会多发请求）。 */
        let mcfg = state.marketConfig;
        try {
            mcfg = await fetchMarketConfig();
            state.marketConfig = mcfg;
        } catch (e) {
            /* 兜底：`fetchMarketConfig()` 自带 catch（不会 reject）→ 这里只是保险。失败就沿用已有配置（可能没有注册链接），但**照样把窗开出来** —— 不能把登录入口卡死。 */
            console.warn('[marketplace] 市场配置拉取失败', e);
        }

        // 注册链接 = **市场自己给的**（market/config 端点）→ 市场没给就不显示这一行，**不做本地兜底**。
        const regUrl = mcfg.register_url || '';
        /* ★ 登录弹窗的 placeholder —— 把英文占位符中文化并**指定**了文案：账号 = 请输入用户名、邮箱或手机号；密码 = 请输入密码。
         *   ★ 密码 label **去掉「(≥ 6 位)」** —— 恢复成「密码」，长度约束交给**提交时的校验提示**。 */
        window.__addonsDynamicModal.open({
            title: '登陆会员账号',
            size: 'sm',
            html: `
                <div class="space-y-4 p-5">
                    <div>
                        <label class="block text-xs font-medium text-fg mb-1.5">账号</label>
                        <input data-mk-input="account" class="la-input" placeholder="请输入用户名、邮箱或手机号" autocomplete="username">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-fg mb-1.5">密码</label>
                        <input data-mk-input="password" type="password" class="la-input" placeholder="请输入密码" autocomplete="current-password">
                    </div>
                    <div data-mk-captcha-row class="hidden">
                        <label class="block text-xs font-medium text-fg mb-1.5">验证码</label>
                        <div class="flex items-center gap-2">
                            <input data-mk-input="captcha" class="la-input" placeholder="请输入图中字符" autocomplete="off" maxlength="8">
                            <img data-mk-captcha-img src="" alt="点击刷新验证码" title="点击刷新" class="h-10 w-32 shrink-0 cursor-pointer rounded border border-line bg-white object-contain">
                        </div>
                    </div>
                    <button type="button" data-mk-login-submit class="la-btn-primary w-full">登 录</button>
                    ${regUrl ? `
                    <div class="flex items-center justify-center gap-1 border-t border-line pt-3 text-xs text-muted">
                        <span>还没有会员账号？</span>
                        <a href="${esc(regUrl)}" target="_blank" rel="noopener" class="font-medium text-primary transition hover:underline">立即注册 ↗</a>
                    </div>` : ''}
                </div>`,
            /* 关闭时放开「再开一次」—— 用户可能关掉重开、或登完再登另一个账号。 */
            onClose: () => { loginModalOpen = false; },
        });

        // ★ 图形验证码 —— 市场端出题（图片是 data URI 内联），点图可换一题
        loadCaptcha();

        // ★ 回车即登录 —— 监听挂在弹窗体上（keydown 冒泡到它），窗里没有登录按钮时不拦（同一个弹窗体被别的弹窗复用）
        const modalBody = document.getElementById('addons-dynamic-modal-body');
        if (modalBody && !modalBody.dataset.mkEnterBound) {
            modalBody.dataset.mkEnterBound = '1';
            modalBody.addEventListener('keydown', (e) => {
                if (e.key !== 'Enter') return;
                // ⚠️ 中文输入法**选词**时按回车 = 确认候选词，不是提交（isComposing）
                if (e.isComposing) return;
                const btn = modalBody.querySelector('[data-mk-login-submit]');
                if (!btn) return;
                e.preventDefault();
                btn.click();
            });
        }
    }

    function openInfoModal() {
        const u = state.user;
        if (!u || !window.__addonsDynamicModal) return;
        const ui = u.userinfo || u;  // 兼容登录返 userinfo 嵌套
        // ★ 头像 / 昵称取实时的（state.profile = /user 的返回）→ 回落登录快照；快照是登录那一刻的，用户登录后换了头像弹窗仍显示旧的
        const p  = state.profile || {};
        const nickname = p.nickname || p.account || ui.nickname || ui.account || u.username || '—';
        const avatar   = p.avatar || ui.avatar || '';
        const initial  = nickname.slice(0, 1).toUpperCase();
        // ★ 数字取**实时**的（state.profile 由 fetchProfile 刷新）→ 回落登录快照
        const ownedCount = Number(
            (state.profile && state.profile.owned_count != null) ? state.profile.owned_count : (u.owned_count || 0)
        );
        // ★ 链接取市场 /config 给的绝对地址 → 回落 userinfo → 再回落登录快照；不管数量是几都渲染成链接（用户要求），地址为空才退化成纯文本
        const marketUrl = String(
            (state.marketConfig && state.marketConfig.my_addons_url)
            || (state.profile && state.profile.my_addons_url)
            || u.market_my_addons_url
            || ''
        );
        // 头像:有 URL 用 img,无 URL 用首字母 fallback(bg-primary-soft + text-primary)
        const avatarBlock = avatar
            ? `<img src="${esc(avatar)}" class="h-14 w-14 shrink-0 rounded-full object-cover" referrerpolicy="no-referrer" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">`
            : ''
        const fallbackBlock = `<span class="${avatar ? 'hidden' : 'flex'} h-14 w-14 shrink-0 items-center justify-center rounded-full bg-primary-soft text-lg font-bold text-primary">${esc(initial)}</span>`;
        // 已购插件数:有 market_url → <a target=_blank>;无 → 纯文本
        const ownedCell = marketUrl
            ? `<a href="${esc(marketUrl)}" target="_blank" rel="noopener" class="text-xs font-semibold text-primary transition hover:underline" title="新标签打开">${ownedCount} 款 ↗</a>`
            : `<span class="text-xs font-semibold text-fg">${ownedCount} 款</span>`;
        window.__addonsDynamicModal.open({
            title: '会员信息',
            size: 'sm',
            html: `
                <div class="p-5">
                    <div class="flex items-center gap-3">
                        ${avatarBlock}${fallbackBlock}
                        <div class="min-w-0">
                            <p class="truncate text-base font-bold text-fg">${esc(nickname)}</p>
                        </div>
                    </div>
                    <dl class="mt-4 rounded-card bg-surface-2/60 p-4">
                        <div>
                            <dt class="text-[11px] text-faint">已购插件</dt>
                            <dd class="mt-0.5">${ownedCell}</dd>
                        </div>
                    </dl>
                    ${state.profileError === 'unreachable' ? `
                    <p class="mt-3 rounded bg-amber-50 dark:bg-amber-500/10 px-3 py-2 text-[11px] text-amber-700 dark:text-amber-300">
                        连不上市场服务，以下显示的是上次登录时的信息，不是实时数据。
                    </p>` : ''}
                    <div class="mt-4 flex justify-end gap-2 border-t border-line pt-4">
                        <button type="button" data-mk-cancel class="la-btn-default">关闭</button>
                        <button type="button" data-mk-logout-btn class="la-btn-danger px-3.5 py-1.5 text-xs">登出</button>
                    </div>
                </div>`,
        });
    }

    /* ---------- 需要登录市场账号 ---------- *
     * ★ **不要再弹「安装 / 升级插件需要先登录市场账号」的 toast** —— 弹登录窗本身已经说明了「要先登录」，再加一条 toast 只是把同一件事说两遍 → 与「本地安装」同一套（直接弹登录窗，不带 toast）；★ 顺带把**原动作记下来**：登录成功后**自动接着装**，否则用户登录完还得再点一次「安装 / 升级」。
     */
    function requireLogin(action) {
        if (state.user) return true;
        pendingActionAfterLogin = action || null;
        openLoginModal();
        return false;
    }

    /* ---------- 操作列 splitBtn(主按钮 + 版本下拉 popover) ---------- */
    function splitBtn(p, tip, attr, icon) {
        // ★ v3.x: versions 是 object[] {version, min_system_version, allowed, reason, requires, compatible}；兼容老 shape(string[])：发现 string 时按 allowed=true 归一化
        const allVersions = Array.isArray(p.versions) ? p.versions : [];
        const norm = allVersions.map((v) =>
            typeof v === 'string'
                ? { version: v, min_system_version: '', allowed: true, reason: null, compatible: '' }
                : {
                    version:       String(v.version || ''),
                    min_system_version: String(v.min_system_version || ''),
                    // ⚠️ 一个布尔 + 一个原因 —— 「这个版本能不能用在我这儿」由市场端算好（平台版本 ∧ 权限 ∧ 授权区间 ∧ 升级来源），前端不自己比版本
                    allowed:       v.allowed !== false,
                    reason:        v.reason || null,
                    // ⚠️ 升级来源约束**原文** —— 只作展示/排查用，判定在上面那个 allowed 里
                    compatible:    String(v.compatible || ''),
                }
        );

        const isFreshInstall = !p.installed_version;
        const pickable = isFreshInstall
            ? norm
            : norm.filter((v) => v.version !== p.installed_version);

        // ⚠️ **未登录市场账号 → 不给版本下拉** —— 后台的安装/升级一律要凭据（`/download` 要登录），未登录时给一排锁着的版本只会让人以为能选。按钮点了会弹登录窗（requireLogin）。
        const anon = !state.user;

        // 主按钮取第一个 allowed 的版本;一个都没有 → 主按钮也 disable（未登录 → 行顶层 = 当前发布版）
        const firstAllowed = pickable.find((v) => v.allowed);
        const primaryVer  = anon
            ? (p.version || '')
            : (firstAllowed ? firstAllowed.version : (pickable[0]?.version || ''));
        const primaryDis  = !anon && !firstAllowed;

        const items = pickable.map((v) => {
            if (v.allowed) {
                return `<li><button type="button" ${attr}="${esc(p.name)}" data-mk-version="${esc(v.version)}" class="block w-full px-3 py-1.5 text-left text-xs text-fg transition hover:bg-surface-2">${esc(v.version)}</button></li>`;
            }
            // disallowed：按钮 disabled + 锁 + reason，版本号再淡一档（与允许行形成视觉差）；⚠️ 原因一句话说清（没买 / 授权过期 / 系统版本不够 / 不能从当前版本升上来）—— 市场端给的原文
            return `<li>
                <button type="button" disabled aria-disabled="true"
                    ${attr}="${esc(p.name)}" data-mk-version="${esc(v.version)}"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-xs text-fg opacity-40 cursor-not-allowed">
                    <span class="inline-flex items-center gap-1.5 text-faint">
                        <i class="ti ti-lock size-3"></i>
                        ${esc(v.version)}
                    </span>
                    <span class="ml-2 text-[10px] text-amber-600">${esc(v.reason || '不可用')}</span>
                </button>
            </li>`;
        }).join('');

        // ★ 按钮调小；主按钮带 data-mk-version + disabled（点了也派发不了，doInstall 里再校验）；版本下拉宽度由 min-width 兜底 + 随内容伸缩（原来固定一个宽下限 → 只有一个版本号时面板里空荡荡的）
        // ★ 展开/收起不再靠 CSS 的「group-hover:block」（<ul> 挂在按钮组里 → 被祖先的 overflow:hidden 裁掉）→ 改成 JS 驱动：悬停/聚焦 → 复制一份 <ul> 挂到 body 上定位，离开 → 摘掉副本；⚠️ <ul> 上不能再留「group-hover:block」「group-focus-within:block」（留着会就地展开 = 一块错位的白板）
        return `<span class="group relative inline-flex" data-mk-drop>
            <button type="button" ${attr}="${esc(p.name)}" data-mk-version="${esc(primaryVer)}"
                ${primaryDis ? 'disabled aria-disabled="true"' : ''}
                class="la-btn-primary la-btn-sm size-7 p-0 rounded-r-none ${primaryDis ? 'opacity-40 cursor-not-allowed' : ''}"
                data-tip="${esc(tip)}" aria-label="${esc(tip)}"><i class="ti ti-${icon} text-sm"></i></button>
            ${anon ? '' : `<button type="button" data-mk-drop-trigger aria-haspopup="true" aria-expanded="false" aria-label="选择版本"
                class="la-btn-primary la-btn-sm size-7 p-0 rounded-l-none border-l border-white/25">
                <i class="ti ti-chevron-down text-sm"></i>
            </button>
            <ul data-mk-drop-menu class="absolute right-0 top-full z-50 hidden min-w-[6rem] w-max rounded-card border border-line bg-surface py-1 shadow-lg">${items}</ul>`}
        </span>`;
    }

    // ★ 操作列按钮只留图标，功能说明走 data-tip 悬浮提示（框架 tip.js：hover / focus 即出）；⚠️ 别再挂原生 title（浏览器自带那个有 ~1s 延迟，且会和 data-tip 叠成两个）；⚠️ 图标名取自框架固定图标集 —— 集外的图标渲染成空白
    const opBtn = (tip, attr, cls, icon) =>
        `<button type="button" ${attr} class="la-btn la-btn-sm size-7 p-0 ${cls}"
            data-tip="${esc(tip)}" aria-label="${esc(tip)}"><i class="ti ti-${icon} text-sm"></i></button>`;

    /* ---------- 「购买」按钮：付费插件 + 当前市场账号**没有权限** ----------
     * 判据（两个都要）：① price > 0 —— **免费的除外**；② owned = false —— 当前市场账号**没有该插件的权限**（没买过 / 未登录市场账号）。行为：不给「安装」（那等于把付费包的下载权限打开），改给「购买」—— 点击**新标签打开前台插件详情页**（市场协议字段 `addon_url`）；⚠️ addon_url 可能是**相对路径**（市场端只开 API 端时）→ 浏览器按当前页 origin 解析 → 永远落在「有 web 的那一台」；没有 addon_url → **不给死链**，回落「安装」。
     */
    function purchaseBtn(p) {
        if (p.is_local_only) return '';
        if (Number(p.price) <= 0) return '';   // 免费插件 → 照旧「安装」
        if (p.owned) return '';                // 已购（有权）→ 照旧「安装」
        if (!p.addon_url) return '';           // 没有详情页地址 → 回落「安装」
        return `<a href="${esc(p.addon_url)}" target="_blank" rel="noopener noreferrer"
                   class="la-btn la-btn-sm size-7 p-0 la-btn-warn"
                   data-tip="购买插件" aria-label="购买插件"><i class="ti ti-shopping-cart text-sm"></i></a>`;
    }

    function opsButtons(p) {
        const isLocal = !!p.is_local_only;
        if (!p.installed_version && !isLocal) {
            // ★ 付费且**没有权限** → 给「购买」（跳前台详情页），不给「安装」。
            const buyBtn = purchaseBtn(p);
            if (buyBtn) return buyBtn;
            // ★ 没有安装权限 → **不渲染安装按钮**（装插件 = 下载插件包）
            if (!canRule(permRule.install)) return '';
            return splitBtn(p, '安装插件', 'data-mk-install', 'download');
        }
        // ⚠️ 没有 config.php 的插件不显示「配置」按钮（点了也是一张空页）；standalone 的插件也不显示（自带配置页 → 一个插件只留一个入口）
        // ⚠️ 中性描边（la-btn-default，与「依赖」同档）—— 一行里只留「安装/升级」一个实心主色，配置/依赖退到次要档，全靠图标区分；别再给它换成实心蓝/黄（同行两支同色系的主色会互相抢）
        const configBtn = (p.has_config && canRule(permRule.config))
            ? opBtn('插件配置', `data-mk-config="${esc(p.name)}"`, 'la-btn-default hover:bg-surface-2', 'settings')
            : '';
        // ★ 没有卸载权限 → 不给「卸载」按钮；⚠️ system 插件不给「卸载」—— 它是框架的一部分（addon.json 里 system:true），引擎恒装载它，真去卸 → addon:uninstall 返失败 → 物理删掉它的目录（安装向导被删 = 站点再也装不了）
        const uninstallBtn = (canRule(permRule.uninstall) && !p.is_system)
            ? opBtn('卸载插件', `data-mk-uninstall="${esc(p.name)}"`, 'la-btn-danger', 'trash')
            : '';
        // ★ 已装插件若声明了依赖（addon.json 的 requires 段）或能力依赖（ability_requires 段）→ 加「依赖」按钮；没依赖就不给按钮（不给一个点了只会说「没有依赖」的空按钮），两个 count 都由服务端随行下发
        const hasDeps = Number(p.dependency_count) > 0 || Number(p.ability_dependency_count) > 0;
        // ⚠️ **天蓝色**（la-btn-info，与工具条「本地安装」同色）—— 别再挂 hover 底色类：那是 Tailwind utility，而 la-btn-* 在 components 层 → utility 赢 → hover 态被压回灰色。
        const depsBtn = (hasDeps && canRule(permRule.view))
            ? opBtn('插件依赖', `data-mk-deps="${esc(p.name)}"`, 'la-btn-info', 'puzzle')
            : '';
        if (isUpgradable(p)) {
            // ★ 升级 = 下载新版本包 → 没有升级权限就不给「升级」按钮
            const upgradeBtn = canRule(permRule.upgrade)
                ? splitBtn(p, '升级插件', 'data-mk-upgrade', 'refresh')
                : '';
            return upgradeBtn + depsBtn + configBtn + uninstallBtn;
        }
        return depsBtn + configBtn + uninstallBtn;
    }

    /* ---------- 8 列定义(对齐原型) ----------
     * ★ 列顺序调整为 —— 插件 / 类型 / 开发者 / 下载 / 价格 / 版本 / 状态 / 操作
     */
    // ★ 价格文字跟着表格字号走（去掉写死的小字号）；价格不要 font-weight（与其它列正文一样是常规字重）；颜色 —— 付费=删除按钮那个红，免费不变（绿），已购与免费同色（绿）
    const priceLabel = (p) => Number(p.price) === 0
        ? '<span class="text-emerald-600">免费</span>'
        : (p.owned
            ? '<span class="text-emerald-600">已购</span>'
            : `<span class="text-red-500">¥${p.price}</span>`);

    /* ---------- 开发者个人主页地址----------
     * 地址 = 市场站点级信息里的 `developer_url_prefix` + 行的 `author_username`。⚠️ 两个缺一 → 退化成纯文本（**不渲染死链**）；**本地独有插件 / 开发者取自 addon.json 的行 → 一律不可点击**（名字是插件自己声明的，市场的开发者主页对它没有意义）；⚠️ `state.marketConfig` 是**异步**到的 —— 表可能先渲染完 → 到达后要 redraw 一次。
     */
    const developerUrl = (p) => {
        if (!p) return '';
        // ★ 本地声明的开发者（市场没有对应条目）→ 不给链接
        if (p.author_local || p.is_local_only) return '';
        const prefix = String((state.marketConfig && state.marketConfig.developer_url_prefix) || '');
        const username = String(p.author_username || '');
        if (!prefix || !username) return '';
        return prefix + encodeURIComponent(username);
    };

    /* ---------- 开发者的**显示名**----------
     * **只取市场协议字段 `author`**（= 开发者主体名）—— ⚠️ **不兜底**其它来源（账号昵称 / 账号用户名）：开发者名称以**开发者主体**为准；`author_username` 只用于**拼个人主页链接**，不参与显示；名称为空 → 显示 '-'（占位，不是兜底取别的来源）。
     */
    const developerName = (p) => {
        const owner = String((p && p.author) || '').trim();
        return owner || '-';
    };

    const COLUMNS = [
        {
            // ★ 没有 width → 弹性列（宽屏吃掉全部剩余宽度）；minWidth 300 → 260：窄屏多收 40px。
            title: '插件', field: 'title', minWidth: 260, headerSort: false, hozAlign: 'left',
            formatter: (cell) => {
                const p = cell.getData();
                const isLocal = !!p.is_local_only;
                // ⚠️ 插件名链到站点前台的插件详情页，地址由市场协议字段 addon_url 带来（市场端给的就是绝对地址）；⚠️ 不是后台详情页（后台没有插件详情页了）；target=_blank：新开浏览器标签（后台表格跑在 iframe 里，同标签打开会顶掉后台壳）；本地独有插件（is_local_only）没有市场条目 → 纯文本
                // ★ 标题不再带「打开外部链接」图标（只是不要图标，链接保留）；去掉 title 提示 —— 鼠标悬停不再冒这个 tooltip（链接本身与 target=_blank 行为不变）
                const title = (isLocal || !p.addon_url)
                    ? esc(p.title || p.name)
                    : `<a href="${esc(p.addon_url)}" target="_blank" rel="noopener noreferrer"`
                      + ` class="inline-flex items-center gap-1 font-medium text-fg transition hover:text-primary"`
                      + `>${esc(p.title || p.name)}</a>`;
                const icon = esc(p.icon || firstChar(p.title || p.name));
                // ⚠️ 渐变必须是白名单内的 class —— 白名单外的 class 不在 CSS 产物里 → 方块没背景色 + 白字 → 白底白字 = 隐形（见文件头注释）
                const gradient = GRADIENTS.has(p.gradient) ? p.gradient : DEFAULT_GRADIENT;
                // ⚠️ icon_url = 插件图标图片（市场协议新增字段）；icon = 标题首字母（老字段）—— 有图显示图（加载失败回落首文字方块），没图显示首文字方块
                const iconUrl = esc(p.icon_url || '');
                const iconBox = iconUrl
                    ? `<img src="${iconUrl}" alt="" referrerpolicy="no-referrer"
                              class="h-9 w-9 shrink-0 rounded bg-primary-soft object-cover"
                              onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                       <span class="hidden h-9 w-9 shrink-0 items-center justify-center rounded text-sm font-bold text-white ${gradient}">${icon}</span>`
                    : `<span class="flex h-9 w-9 shrink-0 items-center justify-center rounded text-sm font-bold text-white ${gradient}">${icon}</span>`;
                // ★ 标题与简介都左对齐 —— 框架默认把 Tabulator 单元格文字居中 → 文字块里的两行会居中；这里在文字块上显式写左对齐（子元素自己的声明压过继承来的居中）
                // ⚠️ 内容块要撑满宽度：单元格改成 flex 容器后它是 flex item → 不撑满会 shrink-to-fit（文字不截断、整列宽度失效）
                return `<div class="flex w-full items-center gap-3 py-1 text-left">
                    ${iconBox}
                    <div class="min-w-0 text-left">
                        <p class="truncate">${title}</p>
                        <p class="truncate text-xs text-faint" title="${esc(p.intro || '')}">${esc(p.intro || '')}</p>
                    </div>
                </div>`;
            },
        },
        {
            title: '类型', field: 'type', width: 80, headerSort: false,
            formatter: (cell) => {
                // ⚠️ 没有 type 的行（本地独有插件 —— 市场 catalog 里没有它）原来会落到 else 分支被误标成「应用」；类型是市场口径，市场不认识的插件无从归类 → 显示「未分类」
                const t = cell.getValue();
                // ★ 徽章字号放大一档（纵向内边距也放大）；徽章背景改成和按钮一样的中性色（浅灰底 + 一条细边）—— 原来按类型上色太重，现在只用文字颜色区分扩展 / 应用 / 未分类
                if (t === 'ext') {
                    return '<span class="inline-flex rounded-full border border-line bg-surface-2 px-2 py-1 text-xs font-medium text-violet-600">扩展</span>';
                }
                if (t === 'app') {
                    return '<span class="inline-flex rounded-full border border-line bg-surface-2 px-2 py-1 text-xs font-medium text-sky-600">应用</span>';
                }
                return '<span class="inline-flex rounded-full border border-line bg-surface-2 px-2 py-1 text-xs font-medium text-muted">未分类</span>';
            },
        },
        {
            // ★ 开发者可点 → 跳 center web 的开发者个人主页（地址前缀来自市场站点级信息 developer_url_prefix + 行的 author_username）
            title: '开发者', field: 'author', width: 100, headerSort: false, cssClass: 'text-muted',
            formatter: (cell) => {
                const p = cell.getData();
                // ★ 显示开发者的**中文名**（nickname 优先）
                const name = developerName(p);
                const url = developerUrl(p);
                if (!url) return esc(name);
                // ★ 开发者名字用黑色（text-fg = --foreground #0f172a，与表格正文同色）—— 原来用 text-primary（蓝色）看着像普通链接
                return `<a href="${esc(url)}" target="_blank" rel="noopener noreferrer"`
                    + ` class="text-fg transition hover:underline">${esc(name)}</a>`;
            },
        },
        // ★ 下载量列**支持排序** —— `headerSort:true` + 表的 `sortMode:'remote'`（远程分页的表，本地排序只会重排当前页 → 看起来「排序没生效」）。
        { title: '下载', field: 'downloads', width: 80, headerSort: true, cssClass: 'text-xs text-muted' },
        { title: '价格', field: 'price', width: 76, headerSort: false, formatter: (cell) => priceLabel(cell.getData()) },
        {
            // ★ 已安装 → 显示本地已装版本，不是市场最新版本；未安装 → 显示市场最新版本（要装的就是它）
            // ⚠️ 原来这一列直接渲染市场 catalog 的版本，本地已装版本全页一处都不显示 → 「本地 1.0.0 + 市场 1.0.1」看起来像「我 1.0.1、市场 1.0.1 却提示升级」；市场版本不丢：不一致时挂 title 提示
            title: '版本', field: 'version', width: 88, headerSort: false, cssClass: 'font-mono text-xs text-muted',
            formatter: (cell) => {
                const p = cell.getData();
                const local = p.installed_version || '';
                if (!local) return esc(p.version || '');              // 没装 → 市场最新
                if (!p.version || p.version === local) return esc(local); // 一致 → 就一个版本号
                return `<span title="已装 ${esc(local)}，市场最新 ${esc(p.version)}">${esc(local)}</span>`;
            },
        },
        {
            title: '状态', field: '_state', width: 68, hozAlign: 'center', headerSort: false,
            formatter: (cell) => {
                const p = cell.getData();
                // ★ system 插件不给启停开关 —— 它恒装载（引擎 systemAddons()，绕开 sys_addon），status=2 也拦不住它 → 给开关 = 点了以为关掉了、其实还在跑（静默失效）
                if (p.is_system) {
                    return '<span class="text-xs text-muted" title="系统插件：恒装载，不可启用 / 停用 / 卸载">系统</span>';
                }
                if (!p.installed_version && !p.is_local_only) {
                    // ★ 「本地没装」的插件 → 状态列统一留空（市场视图 / 已购视图都一样）—— 状态列的语义是启停开关，本地没装就没有开关可显示；⚠️ 原来市场视图显示「—」，现在一律留空
                    return '';
                }
                // ★ 没有启停权限 → **连开关都不渲染**（不给一个点了才 403 的开关）
                if (!canRule(permRule.status)) return '';
                return `<label class="relative inline-flex cursor-pointer items-center" title="${p.enabled ? '点击禁用' : '点击启用'}">
                    <input type="checkbox" data-mk-switch="${esc(p.name)}" ${p.enabled ? 'checked' : ''} class="peer sr-only">
                    <div class="h-5 w-9 rounded-full bg-line transition-colors after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow after:transition-all peer-checked:bg-primary peer-checked:after:translate-x-4"></div>
                </label>`;
            },
        },
        {
            // ★ 宽度不是定值 —— 初始 200 只是首帧兜底，渲染后由 syncOpsColumnWidth() 按本页实际按钮改写（一行最多 5 个按钮 → 152px + 28 内边距 = 180 < 200）
            title: '操作', field: '_ops', width: 200, minWidth: 88, hozAlign: 'right', headerSort: false,
            formatter: (cell) => {
                // ★ Tabulator cell 默认 overflow:hidden，绝对定位子元素（版本 dropdown）会被切掉；inline style.overflow=visible 是唯一不会被 tabulator.css 覆盖的写法，只对 _ops 列这么做
                cell.getElement().style.overflow = 'visible';
                // ★ 按钮组按内容自然宽度排布（图标按钮永不被压扁），右对齐靠外边距自动推开（取代原来的「撑满 + 右对齐」）；⚠️ 包裹层是列宽的测量基准（见 syncOpsColumnWidth）—— 别改回撑满
                return `<div data-mk-ops class="ml-auto flex w-max shrink-0 items-center justify-end gap-1">${opsButtons(cell.getData())}</div>`;
            },
        },
    ];

    /* ---------- 「操作」列宽度：按本页实际按钮自适应 ----------
     * 列宽 = 本页最宽一行的按钮组 + 28（单元格左右内边距）；腾出的宽度自动给「插件」列。⚠️ 量的是**按钮组的自然宽度**（与当前列宽无关）；旧写法量的是「渲染后按钮的宽度」—— 按钮是 flex item，列一窄就被压扁，量到的永远是**压扁后**的宽度 → 目标宽度只会更小 → **列只缩不涨**；⚠️ getDefinition() 是**活对象** —— 必须同时改它，否则窗口变宽时 fitColumns 会按老定义重排。
     */
    const OPS_CELL_PADDING = 28;   // 单元格左右内边距合计（tabulator-tailwind.css：10px 14px）
    const OPS_MIN_WIDTH = 88;      // 下限（2 个图标按钮 = 60 + 28；1 个按钮就按实测走）
    const OPS_MAX_WIDTH = 240;     // 上限（5 个图标按钮 = 152 + 28；再多就换成「两行按钮」）
    const OPS_SAFETY = 1;          // 余量：宁可多给 1px，也不让按钮正好卡满 → 被压 1px

    function syncOpsColumnWidth() {
        if (!table) return;
        const col = table.getColumn('_ops');
        if (!col) return;
        let need = 0;
        table.getRows().forEach((row) => {
            const cell = row.getCell('_ops');
            if (!cell) return;
            // ★ 量**包裹层的自然宽度**（= 按钮组的内容宽度）—— 它与当前列宽无关，量到的永远是真宽度。
            const wrap = cell.getElement().querySelector('[data-mk-ops]');
            if (!wrap) return;
            const w = wrap.getBoundingClientRect().width;
            if (w > 0) need = Math.max(need, Math.round(w));
        });
        if (!need) return;                                   // 本页一个按钮都没有 → 保持原宽
        const target = Math.min(OPS_MAX_WIDTH, Math.max(OPS_MIN_WIDTH, need + OPS_CELL_PADDING + OPS_SAFETY));
        const def = col.getDefinition();
        if (def.width === target) return;                    // 已经是这个宽度 → 不重排
        def.width = target;
        col.setWidth(target);
        // ★ 必须重跑一次 fitColumns —— 不跑的话「插件」列不会吃掉腾出来的宽度（表元素比容器窄 → 右侧留一条空白）
                // ⚠️ table.layoutRefresh 在 Tabulator 6 的实例上不存在（它在组件 wrapper 上）→ 直接调内部的 layout 模块；延到下一轮事件循环（renderComplete 里同步重排属于重入）
        setTimeout(() => {
            try {
                if (table.modules && table.modules.layout) table.modules.layout.layout();
                else table.redraw(true);
            } catch (e) {
                console.warn('[marketplace] 操作列宽度重排失败', e);
            }
        }, 0);
    }

    /* ---------- 渲染 tabs(原型风格) ---------- */
    function getCategories() {
        // ⚠️ 本地模式(市场不可用):没有市场分类 → 不渲染分类页签
        if (!state.marketAvailable) return [];
        // 分类只来自真实数据：① 市场站点级信息里的 categories ② 站点信息还没到时用当前已加载的行提取
        // ⚠️ 不做硬编码兜底（v3.46 移除 CATEGORIES_HARDCODED）—— 兜底出来的分类名在服务端过滤时必然 0 命中 → 用户点那个页签 → 表格整片空白，而市场里其实有插件；「分类为空」应该表现为没有分类页签，而不是点进去是空表
        const cfgCats = state.marketConfig.categories;
        if (Array.isArray(cfgCats) && cfgCats.length > 0) return cfgCats;
        // '本地' 是 mergeLocalOnlyAddons 给本地独有插件打的标记,不是市场分类 → 排除
        return Array.from(new Set(
            (allRows || [])
                .map((r) => r.category || r.category_name)
                .map((c) => String(c ?? '').trim())
                .filter((c) => c !== '' && c !== '本地')
        ));
    }

    function renderTabs() {
        const $tabs = $('[data-mk-tabs]');
        if (!$tabs) return;
        const cats = getCategories();
        const tabs = cats.length
            ? [{ key: '', label: '全部' }, ...cats.map((c) => ({ key: c, label: c }))]
            // 本地模式：只有一个「本地插件」页签，避免点分类页签点了没反应
            : [{ key: '', label: state.marketAvailable ? '全部' : '本地插件' }];
        $tabs.innerHTML = tabs.map((t) => {
            const on = !state.showLocal && state.category === t.key;
            // v3.9+: la-nav-item（三段式面板页签条，白底 active / 灰底 inactive，hover 加深）直接放 .la-panel-heading 内，与下方 body 视觉粘连
            return `<button type="button" role="tab" data-mk-tab="${esc(t.key)}"
                class="la-nav-item ${on ? 'is-active' : ''}">
                ${esc(t.label)}
            </button>`;
        }).join('');
    }

    function renderFilterPills() {
        // 价格 / 类型分段控件
        $$('[data-mk-price]').forEach((b) => {
            const on = !state.showLocal && b.dataset.mkPrice === state.price;
            b.className = 'rounded px-3.5 py-1.5 text-xs font-medium transition ' +
                (on ? 'bg-primary text-white shadow-sm' : 'text-muted hover:text-fg');
        });
        $$('[data-mk-type]').forEach((b) => {
            const on = b.dataset.mkType === state.type;
            b.className = 'rounded px-3.5 py-1.5 text-xs font-medium transition ' +
                (on ? 'bg-primary text-white shadow-sm' : 'text-muted hover:text-fg');
        });
        const localBtn = $('[data-mk-local]');
        if (localBtn) {
            // ⚠️ `relative` 必须留着 —— 右上角的叉叉靠它定位。
            localBtn.className = 'relative inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition ' +
                (state.showLocal
                    ? 'border-transparent bg-primary text-white shadow-sm'
                    : 'border-line bg-surface text-muted hover:text-fg');
        }
        renderClearBadges();
    }

    /* ---------- 安装 / 升级(原型 doInstall) ---------- */
    function busyBtn(btn, text) {
        if (!btn) return () => {};
        btn.disabled = true;
        // ⚠️ 用 innerHTML 存取 —— textContent 赋值会**连图标一起抹掉**（<i> 是元素，不是文本节点）
        const label = btn.innerHTML;
        btn.innerHTML = text;
        btn.classList.add('opacity-60');
        return () => { btn.disabled = false; btn.innerHTML = label; btn.classList.remove('opacity-60'); };
    }

    /* ---------- 安装流程（装 / 升级共用）----------
     * ★ **一个弹窗走完四态**（不是「一个弹窗接一个弹窗」）：点「安装」→ **立刻弹窗**（loading 态：正在读取插件依赖…）→ 后端要**下载插件包**才能读到包内 addon.json（慢）→ 必须让用户看见在等 → 有依赖 → 弹窗切到 deps 态（选装依赖）→ 用户确认 → 切到 progress 态；无依赖 → 直接切到 progress 态。⚠️ **不再有 toast 提示**（那条提示已变成弹窗自己的 loading 态）；弹窗**只有右上角一个 ✕**。
     */
    async function runInstallFlow(p, name, target, upgrade) {
        const dlg = A.installDialog;
        const label = p.title || p.name;

        // ① 立刻弹窗（loading 态）—— 后端拉包 peek addon.json 要时间；⚠️ 弹窗标题恒为「安装插件」，插件名只在下面的正文里
        dlg.showLoading({ message: `正在读取「${label}」的插件依赖…` });

        // ② 读依赖（权威来源 = 包内 addon.json，）
        let manifest = null;
        try {
            manifest = await dlg.fetchDependencies(name, target);
        } catch (e) {
            window.Admin?.notify?.warn('读取插件依赖失败，将直接尝试安装：' + e.message);
            manifest = null;
        }

        // 等待期间用户把弹窗关了（右上角 ✕）→ 取消本次安装
        if (!dlg.isOpen()) return;

        // ③ 有依赖 → 同一个弹窗切到「选装依赖」态；无依赖 → 直接进安装流程
        let deps = [];
        const depList = (manifest && manifest.dependencies) || [];
        if (manifest && manifest.has_dependencies && depList.length) {
            const picked = await dlg.showDependencies({
                activity: `${upgrade ? '升级「' : '安装「'}${label}」 v${target}`,
                description: '该版本需要以下依赖插件（勾选后会一并安装；取消勾选可只装本体，依赖稍后再补）：',
                dependencies: depList,
                confirmText: upgrade ? '确认升级' : '确认安装',
            });
            if (picked === null) return;   // 用户点了右上角 ✕ → 取消
            deps = picked;
        }

        if (upgrade) {
            return runUpgrade(p, name, target, deps);
        }
        return runInstall(p, name, target, deps, manifest);
    }

    /** 安装结果提示：依赖一并装了几个 / 缺哪些导致没启用 */
    function reportInstallResult(p, target, data) {
        const d = data || {};
        const installed = d.dependencies_installed || [];
        const missing = d.missing_dependencies || {};
        const missingKeys = Object.keys(missing);
        // ★ **能力依赖**（addon.json 的 `ability_requires` 段）—— 与插件依赖并列。
        const missingAbilities = d.missing_abilities || {};
        const missingAbilityKeys = Object.keys(missingAbilities);

        if (installed.length) {
            window.Admin?.notify?.success(
                `「${p.title || p.name}」v${target} 安装成功，已一并安装依赖：${installed.join('、')}`
            );
        } else {
            window.Admin?.notify?.success(`「${p.title || p.name}」v${target} 安装成功`);
        }

        if (missingKeys.length) {
            // ⚠️ 后端给的原因已经带展示名（「微信小程序 SDK（未启用）」）—— 别再把插件别名（wechat-mini）拼上去，用户看不懂别名
            window.Admin?.notify?.warn(
                '依赖未就绪，插件暂未启用：' +
                missingKeys.map((k) => `· ${missing[k] || k}`).join('；')
            );
        } else if (missingAbilityKeys.length) {
            window.Admin?.notify?.warn(
                '所需能力未就绪，插件暂未启用：' +
                missingAbilityKeys.map((k) => `· ${missingAbilities[k] || k}`).join('；')
            );
        } else if (d.enabled === false) {
            window.Admin?.notify?.warn('插件已安装但未启用，请在插件管理中手动启用。');
        }
    }

    /* ---------- 安装计划（进度弹窗的逐项清单）----------
     * ⚠️ 服务端**一次请求**就把「本体 + 依赖」全装完（内部递归装依赖），前端拿不到中间进度 → 要求「弹窗显示进度」⇒ 框架改成**每个插件一次请求**，弹窗据此逐条推进（真进度，不是假动画）。计划本身由共享库拼（install-dialog.js 的 buildPlan）—— 本地（离线）安装那条路复用同一份逻辑。
     */
    function buildInstallPlan(mainName, mainLabel, mainVersion, deps, manifest) {
        return A.installDialog.buildPlan({
            main: { key: mainName, label: mainLabel, version: mainVersion },
            deps: (manifest && manifest.dependencies) || [],
            picked: deps || [],
        });
    }

    /** 执行计划里的一个插件（一次请求）→ { ok, note, data }；失败抛异常（由驱动统一兜住）。 */
    async function executeInstallItem(item, plan) {
        if (item.action === 'skip') {
            return { ok: true, note: item.note || '已跳过' };
        }

        if (item.action === 'enable') {
            const r = await fetch(`${cfg.urls?.enable || '/admin/marketplace/enable'}?name=${encodeURIComponent(item.key)}`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            const j = await r.json();
            if (r.ok && (j.code === 0 || j.ok)) {
                notifyMenuRefresh();   // 启用成功 → 菜单变了 → 外壳刷新
                return { ok: true, note: '已启用' };
            }
            throw new Error((j && (j.message)) || `启用失败 (HTTP ${r.status})`);
        }

        const auth = getAuth();
        const r = await fetch(cfg.urls?.install || '/admin/marketplace/install', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...csrfHeaders(),
            },
            // ★ version：装哪个版本（依赖是版本的属性 —— 不传就装不了对应版本的依赖）
            // ★ deps：只有本体那一步带勾选名单 → 服务端负责把「已装未启用」的依赖启用掉；依赖项自己那一步一律 deps: [] —— 否则服务端的递归会把后面的依赖提前装掉，轮到它自己时又因「已存在」被拒
            body: JSON.stringify({
                name: item.key,
                version: item.version,
                deps: item.main ? plan.filter((x) => !x.main).map((x) => x.key) : [],
                token: auth.token,
            }),
            credentials: 'same-origin',
        });
        const j = await r.json();
        if (r.ok && (j.code === 0 || j.ok)) {
            const d = j.data || {};
            const missing = Object.keys(d.missing_dependencies || {});
            const missingAbilities = Object.keys(d.missing_abilities || {});
            notifyMenuRefresh();   // 装完顺带启用 → 菜单变了 → 外壳刷新
            return {
                ok: true,
                note: (missing.length || missingAbilities.length)
                    ? '已安装（依赖未就绪）'
                    : '已安装 v' + (d.version || item.version || ''),
                data: d,
            };
        }
        throw new Error((j && (j.message)) || `安装失败 (HTTP ${r.status})`);
    }

    async function runInstall(p, name, target, deps, manifest) {
        const done = busyBtn(root.querySelector(`[data-mk-install="${esc(name)}"]`), '安装中…');
        try {
            const plan = buildInstallPlan(name, p.title || p.name, target, deps, manifest);

            // ★ 进度弹窗：逐个插件推进
            const { results } = await A.installDialog.run({
                activity: `正在安装「${p.title || p.name}」`,
                // ⚠️ items 必须是完整的 plan（不能只传 {key,label}）—— execute / results 拿到的就是这里的对象，item.main 决定「本体那一步带勾选的依赖名单」，裁掉 → 依赖一个都不装
                items: plan,
                execute: (item) => executeInstallItem(item, plan),
                // ★ 装完还要在同一个弹窗里问「是否导入测试数据」→ 不能让 run() 的「1 秒后自动关窗」抢先关掉
                autoClose: false,
            });

            const mainRes = results.find((r) => r.item.main);
            if (mainRes && mainRes.ok) {
                reportInstallResult(p, target, mainRes.data);

                // ★ 装完问「该插件带测试数据，是否导入？」（演示种子默认不灌 —— 弱密码账号 / 假订单进客户库是事故不是功能）
                const demo = await A.installDialog.offerDemoData({
                    name: name,
                    label: p.title || p.name,
                });
                // 没有测试数据 → 弹窗还开着（autoClose 已被关掉）→ 这里自己关
                if (!demo || !demo.available) {
                    A.installDialog.close();
                }
            } else if (mainRes) {
                window.Admin?.notify?.error(mainRes.note || '安装失败');
                // ⚠️ 失败时**不关弹窗** —— 弹窗里是失败摘要（run() 失败本来就不自动关）
            }
            await syncTable();
        } catch (e) {
            window.Admin?.notify?.error('网络错误: ' + e.message);
        } finally {
            done();
        }
    }

    async function runUpgrade(p, name, target, deps) {
        const done = busyBtn(root.querySelector(`[data-mk-upgrade="${esc(name)}"]`), '升级中…');
        const auth = getAuth();
        try {
            // ★ 进度弹窗（与安装同款）：升级也是一次长耗时操作，同样要看得见进度
            const { results } = await A.installDialog.run({
                activity: `正在升级「${p.title || p.name}」`,
                items: [{ key: name, label: p.title || p.name }],
                execute: async () => {
                    // 走 framework AddonLifecycleService 升级；⚠️ 插件名走 query（?name=），不拼进 path —— path 里的 {name} 会撞字面量路径
                    const r = await fetch(`${cfg.urls?.upgrade || '/admin/marketplace/upgrade'}?name=${encodeURIComponent(name)}`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            ...csrfHeaders(),
                        },
                        // ★ deps:新版本可能新增依赖 —— 用户勾选的先装上再升级
                        body: JSON.stringify({
                            to: target,
                            deps: deps || [],
                            token: auth.token,
                        }),
                        credentials: 'same-origin',
                    });
                    const j = await r.json();
                    if (r.ok && (j.code === 0 || j.ok)) {
                        return { ok: true, note: '已升级到 v' + target, data: j.data };
                    }
                    throw new Error((j && (j.message)) || `升级失败 (HTTP ${r.status})`);
                },
            });

            const res = results[0];
            if (res && res.ok) {
                const installed = (res.data && res.data.dependencies_installed) || [];
                window.Admin?.notify?.success(
                    installed.length
                        ? `「${p.title || p.name}」已升级到 v${target}，并安装依赖：${installed.join('、')}`
                        : `「${p.title || p.name}」已升级到 v${target}`
                );
                await syncTable();
                notifyMenuRefresh();   // 依赖顺带安装 / 启用 → 菜单变了 → 外壳刷新
            } else if (res) {
                window.Admin?.notify?.error(res.note || '升级失败');
            }
        } catch (e) {
            window.Admin?.notify?.error('网络错误: ' + e.message);
        } finally {
            done();
        }
    }

    async function doInstall(name, upgrade, version) {
        const p = (allRows || []).find((x) => x.name === name);
        if (!p) return;
        const target = version || p.version;
        if (!target) return;

        // ★ v3.x 防御深度 —— 即便 devtools 改了 disabled / 强 click，frontend 再校验一次 versions[i].allowed（数据源是 marketplace 后端 /list 权威返回）
        // ⚠️ 这只是提示层 —— 真正的闸门在引擎（→ 市场端 /valid）那一道，绕不过去
        if (Array.isArray(p.versions)) {
            const v = p.versions.find((x) => (typeof x === 'string' ? x : x.version) === target);
            if (v && typeof v === 'object' && v.allowed === false) {
                window.Admin?.notify?.error(v.reason || `版本 v${target} 不可用`);
                return;
            }
        }

        // ★ 没登录 → 直接弹登录窗（不再多弹一条 toast），并把「装 / 升哪个版本」记下来 → 登录成功后自动接着做
        if (!requireLogin({ kind: upgrade ? 'upgrade' : 'install', name: name, version: target })) return;

        const label = p.title || p.name;

        // ★ v3.57: 付费插件二次确认 —— 原来是浏览器原生 confirm()（样式不统一、卡页面），现在并进安装弹窗 → 整个安装流程只有一个弹窗
        // ⚠️ 正常路径走不到这里（付费且没有权限的插件，操作列给的是「购买」按钮）→ 这段是兜底：万一有别的入口绕过了按钮，至少还有一次确认
        if (Number(p.price) > 0 && !p.owned && !p.is_local_only) {
            const go = await A.installDialog.showConfirm({
                activity: `${upgrade ? '升级「' : '安装「'}${label}」 v${target}`,
                description: `「${label}」为付费插件（¥${p.price}），购买后即可安装。继续？`,
                confirmText: '继续安装',
            });
            if (!go) return;   // 用户点了右上角 ✕ → 取消
            p.owned = true;  // 兜底置 owned(无真实支付链路)
        }

        // ★ v3.57: 依赖处理并进安装弹窗 —— 点「安装」立刻弹窗 → 读依赖 → 有依赖则弹窗内勾选 → 确认后弹窗切到进度态
        return runInstallFlow(p, name, target, upgrade);
    }

    /* ---------- 配置弹窗（走**通用弹窗** Admin.modal，iframe 模式） ----------
     * ⚠️ 为什么不用 __addonsDynamicModal（片段注入）：片段模式下弹窗内容与插件管理页**同一个 document** → 配置页自己的 mod（证书 / 图片 / 文件上传）**不会被加载** → 上传按钮点了没反应。iframe 模式把整页配置页装进弹窗 → mod 正常加载。标题**不带插件名**（表格行里已经能看到插件名）；`?modal=1` 让页内也隐去标题条。
     */
    function openConfig(name) {
        // ⚠️ 插件名走 query（?name=），不拼进 path
        const url = `${cfg.urls?.configPage || '/admin/marketplace/config'}?name=${encodeURIComponent(name)}&modal=1`;
        window.Admin?.modal?.open({
            url,
            title: '插件配置',
            size: 'lg',         // 48rem —— 表单单列，够用不浪费
            height: '80%',
        });
    }

    /* ---------- 「依赖」弹窗 ----------
     * 「已安装插件声明了哪些依赖」—— 依赖清单来自**本地** addon.json 的 `requires` 段（服务端端点 installedDependencies）。依赖的**中文显示名**由服务端解析（顺序：本地 manifest → 市场 catalog → 英文插件名），所以「市场不可用 → 中文就还是英文」这条口径**只在一个地方实现**（后端），前端不自己猜名字。
     */
    async function openDependencies(name) {
        const p = (allRows || []).find((x) => x.name === name);
        const label = p ? (p.title || p.name) : name;
        const auth = getAuth();

        // ⚠️ 先弹「读取中」—— 依赖的中文名可能要回市场查（跨主机最多等 5s），干等会让用户以为按钮坏了
        window.__addonsDynamicModal?.open({
            title: '依赖插件',
            size: 'sm',
            html: `<div class="p-5"><p class="text-xs text-muted">正在读取「${esc(label)}」的依赖…</p></div>`,
        });

        let j = null;
        try {
            // ⚠️ **凭据走请求头**（`X-Token`）—— 不塞 query（query 会进 nginx access log / 浏览器历史 / Referer）
            const url = `${cfg.urls?.installedDependencies || '/admin/marketplace/installed-dependencies'}`
                + `?name=${encodeURIComponent(name)}`;
            const r = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(auth.token ? { 'X-Token': auth.token } : {}),
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            j = await r.json();
        } catch (e) {
            j = null;
        }

        const d = (j && j.code === 0) ? (j.data || {}) : null;
        if (!d) {
            window.__addonsDynamicModal?.close();
            window.Admin?.notify?.error((j && (j.message)) || '读取依赖失败');
            return;
        }

        const deps = d.dependencies || [];
        const rows = deps.map((dep) => {
            const state    = dep.enabled ? '已启用' : (dep.installed ? '已安装未启用' : '未安装');
            const stateCls = dep.enabled ? 'text-emerald-600' : (dep.installed ? 'text-amber-600' : 'text-faint');
            const ver      = dep.installed_version ? ' · 已装 v' + esc(dep.installed_version) : '';
            return `<div class="flex items-start justify-between gap-3 border-b border-line py-2.5 last:border-b-0">
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-fg">${esc(dep.title)}</p>
                    <p class="mt-0.5 truncate text-[11px] text-faint">${esc(dep.name)}${ver}</p>
                </div>
                <div class="shrink-0 text-right">
                    <p class="font-mono text-xs text-muted">${esc(dep.version_range || '不限版本')}</p>
                    <p class="mt-0.5 text-[11px] ${stateCls}">${state}</p>
                </div>
            </div>`;
        }).join('');

        /* ★ 依赖行**必须套一层容器** —— `last:border-b-0` 命中的是**父元素的最后一个子元素**。
         *   之前依赖行和底部按钮栏是同级兄弟 → `last:` 落到了**按钮栏**身上 → 最后一条依赖行的 border-bottom 留着 → 加上按钮栏自己的 border-t → **两条线叠在一起**。套一层容器后 `last:` 落在**最后一条依赖行** → 只剩按钮栏那一条线。
         */

        /* ★ 能力依赖（`ability_requires` 段）—— 与插件依赖并列。
         *   「能力名」由服务端按框架的能力目录（config/abilities.php）解析成中文名。 */
        const abilityRows = (d.ability_dependencies || []).map((ab) => {
            const state    = ab.satisfied ? '已满足' : (ab.provided ? '版本不满足' : '未提供');
            const stateCls = ab.satisfied ? 'text-emerald-600' : 'text-amber-600';
            const by = (ab.providers || []).length ? ' · 由 ' + esc((ab.providers || []).join('、')) + ' 提供' : '';
            const ver = ab.version ? ' v' + esc(ab.version) : '';
            return `<div class="flex items-start justify-between gap-3 border-b border-line py-2.5 last:border-b-0">
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-fg">${esc(ab.title || ab.name)}</p>
                    <p class="mt-0.5 truncate text-[11px] text-faint">${esc(ab.name)}${by}${ver}</p>
                </div>
                <div class="shrink-0 text-right">
                    <p class="font-mono text-xs text-muted">${esc(ab.version_range || '不限版本')}</p>
                    <p class="mt-0.5 text-[11px] ${stateCls}">${state}</p>
                </div>
            </div>`;
        }).join('');

        window.__addonsDynamicModal?.open({
            title: '依赖插件',
            size: 'sm',
            // ⚠️ 没有依赖就不显示标题，也不显示占位文案（原来会挂一行「该插件没有声明依赖插件。」）；两段都空时给一句空态说明 —— 否则弹窗正文全空，看着像坏掉
            html: `
                <div class="p-5">
                    ${rows ? `
                    <p class="mb-3 text-sm font-semibold text-fg">插件依赖</p>
                    <div data-mk-deps-list>${rows}</div>` : ''}
                    ${abilityRows ? `
                    <p class="mb-3 ${rows ? 'mt-5' : ''} text-sm font-semibold text-fg">服务依赖</p>
                    <div data-mk-ability-deps-list>${abilityRows}</div>` : ''}
                    ${!rows && !abilityRows ? '<p class="text-xs text-faint">该插件没有声明依赖。</p>' : ''}
                </div>`,
        });
    }

    /* ---------- 卸载（走**卸载弹窗**）----------
     * ★ 卸载插件**也增加弹窗处理操作** —— 原来是两次原生 confirm()（一次问「卸不卸」、一次问「删不删表」），样式不可控、连弹两次容易手滑删表，而且卸载是长耗时操作 → 期间页面毫无反馈。点「确认卸载」后要**进入「卸载处理中」态**（像安装中那样），否则用户还能点「取消」。→ 弹窗自己管三态（确认 / 处理中 / 结果）：处理中时**整个面板换成转圈面板、「取消」按钮直接拿掉**，ESC / ✕ 也锁住 → 操作期间关不掉、也取消不了；卸载请求由弹窗的 onConfirm 回调驱动 → 失败后弹窗回到可操作态，再点「重试卸载」会**真的重新发一次请求**。
     */
    async function runUninstall(name, label, purge, purgeConfig, force = false) {
        try {
            const r = await fetch(`${cfg.urls?.uninstall || '/admin/marketplace/uninstall'}?name=${encodeURIComponent(name)}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                // ★ purge_config = 是否连插件配置（sys_addon_config）一起清（⚠️ 不传时后端默认 true，与旧行为一致）
        // ★ force = 有依赖方时用户点「继续」才带（不带就被引擎的反向保护拦下）
                body: JSON.stringify({ purge_tables: !!purge, purge_config: purgeConfig !== false, force: !!force }),
                credentials: 'same-origin',
            });
            const j = await r.json();
            if (r.ok && (j.code === 0 || j.ok)) {
                window.Admin?.notify?.success(`「${label}」已卸载`);
                await syncTable();
                notifyMenuRefresh();   // 卸载会删菜单行 → 菜单变了 → 外壳刷新
                return { ok: true };
            }
            const msg = j?.message || `卸载失败 (HTTP ${r.status})`;
            window.Admin?.notify?.error(msg);
            return { ok: false, message: msg };
        } catch (e) {
            const msg = '网络错误: ' + e.message;
            window.Admin?.notify?.error(msg);
            return { ok: false, message: msg };
        }
    }

    /* ---------- 「有插件依赖它」提示窗 ----------
     * 禁用 / 卸载时若存在依赖关系，**只是弹窗提示** —— 用户点「继续」就照常操作（带 force）。⚠️ 服务端仍是权威：不带 force 时引擎命令照样拦；依赖清单与引擎的反向保护是同一份 `dependents()`。
     */
    let dependentsPromptResolve = null;

    async function fetchDependents(name) {
        try {
            const url = `${cfg.urls?.dependents || '/admin/marketplace/dependents'}?name=${encodeURIComponent(name)}`;
            const r = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            const j = await r.json();
            return (j && j.code === 0) ? (j.data || null) : null;
        } catch (e) {
            return null;   // 读不到 → 不拦
        }
    }

    /** 统一确认弹窗（Admin.confirm）；框架没加载时退回原生 confirm。 */
    function askConfirm(text) {
        return window.Admin && window.Admin.confirm
            ? window.Admin.confirm(text)
            : Promise.resolve(window.confirm(text));
    }

    /** 弹窗问一次「继续还是取消」；true = 继续。 */
    function promptDependents(label, verb, data) {
        return new Promise((resolve) => {
            const modal = window.__addonsDynamicModal;
            const lead = fill(t('dependents', verb === 'uninstall' ? 'uninstallLead' : 'disableLead'), { label: esc(label) });
            const names = (items) => (items || []).map((it) => esc(it.title || it.name)).join('、');
            const pluginNames = names(data.dependents);
            const abilityNames = names(data.ability_dependents);

            // 兜底：没有弹窗基座 → 统一确认弹窗（再没有才原生 confirm），功能不卡死
            if (!modal) {
                resolve(askConfirm(`${lead}\n${pluginNames}${abilityNames ? '\n' + abilityNames : ''}`));
                return;
            }
            const done = (v) => {
                if (!dependentsPromptResolve) return;
                dependentsPromptResolve = null;
                resolve(v);
            };
            dependentsPromptResolve = done;
            modal.open({
                title: t('dependents', 'title'),
                size: 'sm',
                html: `
                    <div class="p-5 space-y-4">
                        <div class="flex items-start gap-3 rounded border border-amber-200 dark:border-amber-500/30 bg-amber-50 dark:bg-amber-500/10 px-4 py-3">
                            <span class="mt-0.5 text-amber-600 text-lg leading-none">!</span>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">${lead}</p>
                                ${pluginNames ? `<p class="mt-2 text-xs font-medium text-amber-900 dark:text-amber-200">${t('dependents', 'plugins')}</p><p class="mt-0.5 text-xs text-amber-700 dark:text-amber-300">${pluginNames}</p>` : ''}
                                ${abilityNames ? `<p class="mt-2 text-xs font-medium text-amber-900 dark:text-amber-200">${t('dependents', 'abilities')}</p><p class="mt-0.5 text-xs text-amber-700 dark:text-amber-300">${abilityNames}</p>` : ''}
                            </div>
                        </div>
                        <div class="flex justify-end gap-2 border-t border-line pt-3">
                            <button type="button" data-mk-cancel class="la-btn-default px-3.5 py-1.5 text-xs">${t('dependents', 'cancel')}</button>
                            <button type="button" data-mk-dependents-go class="la-btn-danger px-3.5 py-1.5 text-xs">${t('dependents', 'continue')}</button>
                        </div>
                    </div>`,
                // 关窗（✕ / ESC / 取消）→ 视为「不操作」
                onClose: function () { done(false); },
            });
        });
    }

    /**
     * 禁用 / 卸载前的依赖方确认。
     * @returns {Promise<boolean|null>} false = 没依赖方（照常操作）· true = 有依赖方且用户点「继续」（带 force）· null = 用户取消
     */
    async function confirmDependents(name, label, verb) {
        const d = await fetchDependents(name);
        if (!d || !d.has_dependents) return false;
        return (await promptDependents(label, verb, d)) ? true : null;
    }

    /* ---------- 「先禁用再卸载」提示窗----------
     * ★ **点「卸载」时先判断插件是不是还启用着** —— 还启用着就**先提示先禁用**，不要等到「弹完卸载窗、执行卸载时」再替用户把插件禁掉。返回 true = 用户同意「现在禁用」；false = 取消 / 关窗。
     */
    let disablePromptResolve = null;

    function promptDisableFirst(label) {
        return new Promise((resolve) => {
            const modal = window.__addonsDynamicModal;
            // 兜底：没有弹窗基座 → 统一确认弹窗（再没有才原生 confirm），功能不卡死
            if (!modal) {
                resolve(askConfirm(`「${label}」当前处于启用状态，卸载前需要先禁用。是否现在禁用？`));
                return;
            }
            const done = (v) => {
                if (!disablePromptResolve) return;
                disablePromptResolve = null;
                resolve(v);
            };
            disablePromptResolve = done;
            modal.open({
                title: '请先禁用插件',
                size: 'sm',
                html: `
                    <div class="p-5 space-y-4">
                        <div class="flex items-start gap-3 rounded border border-amber-200 dark:border-amber-500/30 bg-amber-50 dark:bg-amber-500/10 px-4 py-3">
                            <span class="mt-0.5 text-amber-600 text-lg leading-none">!</span>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">「${esc(label)}」当前处于<b>启用</b>状态</p>
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">卸载前需要先禁用该插件。</p>
                            </div>
                        </div>
                        <div class="flex justify-end gap-2 border-t border-line pt-3">
                            <button type="button" data-mk-cancel class="la-btn-default px-3.5 py-1.5 text-xs">取消</button>
                            <button type="button" data-mk-disable-first class="la-btn-primary px-3.5 py-1.5 text-xs">现在禁用</button>
                        </div>
                    </div>`,
                // 关窗（✕ / ESC / 取消）→ 视为「不卸载」
                onClose: function () { done(false); },
            });
        });
    }

    /* ---------- 卸载前的「这个插件到底有什么」★ ----------
     * 卸载弹窗要**按插件的实际情况**给勾选项：配置（sys_addon_config）—— 该插件有没有配置项；数据表 —— 该插件实际拥有哪些表。⚠️ 判定走服务端（`GET /admin/marketplace/uninstall-info`）—— 表名与引擎卸载时删的是**同一份逻辑**，所以「弹窗说能删」==「卸载真会删」。
     */
    async function fetchUninstallInfo(name) {
        try {
            const url = `${cfg.urls?.uninstallInfo || '/admin/marketplace/uninstall-info'}?name=${encodeURIComponent(name)}`;
            const r = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            const j = await r.json();
            return (j && j.data) ? j.data : null;
        } catch (e) {
            // 取不到 → 弹窗里就不给勾选项（保守：别让用户以为能删）
            return null;
        }
    }

    async function doUninstall(name) {
        const p = (allRows || []).find((x) => x.name === name);
        if (!p) return;
        // ⚠️ 用**展示名** —— yunstep / pay 这种别名用户看不懂。
        const label = p.title || name;

        // ⚠️ system 插件拒绝卸载（纵深防御）—— 按钮已经不给了，这里再拦一道：万一别处（控制台脚本 / 旧页面缓存）触发了，不能让它走到「物理删目录」那一步
        if (p.is_system) {
            window.Admin?.notify?.error(`「${label}」是系统插件，不能卸载`);
            return;
        }

        // ★ 有插件依赖它 → 只是弹窗提示，点「继续」照常操作；结论（force）贯穿「先禁用」与「真卸载」→ 只弹一次。
        const force = await confirmDependents(name, label, 'uninstall');
        if (force === null) return;                // 用户取消 → 到此为止

        /* ★ **点「卸载」时先判断插件是不是还启用着** —— 还启用着 → 先弹「请先禁用」提示（可一键禁用）→ 禁用成功才进卸载弹窗。
         *   ⚠️ 卸载流程**不再**替用户偷偷 disable —— 禁用必须是用户自己确认的**独立一步**，而不是「弹完窗、执行卸载时」顺带做掉。
         */
        if (p.enabled) {
            const go = await promptDisableFirst(label);
            if (!go) return;                       // 用户取消 → 到此为止，不弹卸载窗
            const disabled = await toggleEnabled(name, false, force);
            if (!disabled) return;                 // 禁用失败 → 不进卸载流程
        }

        const dlg = window.__addonsUninstallDialog;

        // 兜底（页面没引弹窗基座）→ 退回原生 confirm，功能不卡死
        if (!dlg) {
            if (!(await askConfirm(`确认要卸载插件「${label}」？`))) return;
            await runUninstall(name, label, false);
            return;
        }

        // ★ 这个插件**有没有配置 / 有哪些表** → 弹窗按实际情况给勾选项
        const info = await fetchUninstallInfo(name);

        dlg.open({
            title: '卸载插件',
            pluginLabel: label,
            pluginName: name,
            description: '将删除：插件代码、菜单项、addons 表记录。',
            confirmText: '确认卸载',
            configCount: info?.config_count || 0,
            tables: info?.tables || [],
            onConfirm: ({ purge, purgeConfig }) => runUninstall(name, label, purge, purgeConfig, force),
        });
    }

    /* ---------- 通知外壳刷新菜单 ---------- */
    // 启停 / 安装 / 卸载插件都会改菜单（插件菜单随 sys_addon.status 显隐），而左侧菜单与顶部 Ctrl+K 菜单搜索都住在父窗口（后台壳）里，壳只在启动时拉一次菜单 → 不通知就是陈旧的菜单
        // 子页 → 父窗口走 pat:* postMessage 协议（父端：admin/shell/tabs.js 的 bindMessageBus → 'pat:menu-refresh' → emit('menu:refresh') → admin/shell/shell.js 重拉菜单 + 重绘侧栏 + 刷新搜索结果）
    const notifyMenuRefresh = () => {
        if (!window.parent || window.parent === window) return;  // 独立打开（不在 iframe 里）→ 没有外壳可通知
        try {
            window.parent.postMessage({ ns: 'pat', type: 'pat:menu-refresh' }, window.location.origin);
        } catch (e) { /* 跨源等异常静默 */ }
    };

    /* ---------- enable / disable(toggle 走 framework lifecycle) ---------- */
    // ⚠️⚠️ 必须有在途锁 + 事后重拉，否则会出现「明明启用了，页面却显示未启用」—— addon:enable 一次要 ~1 秒，这段时间开关是乐观更新的 → 用户看不到真实状态再点一下就发出第二个请求（enable → disable），两个请求抢同一行 DB 的写 → 最终状态不确定
        // 修法：① 每个插件一个在途锁，锁定期内的点击直接忽略 ② 请求结束（无论成败）一律 syncTable() 重拉 —— 以服务端为准
    const togglePending = new Set();

    async function toggleEnabled(name, enabled, force = false) {
        if (togglePending.has(name)) {
            return false;   // 上一次还没回来 → 忽略这次点击（避免 enable/disable 抢写）
        }
        togglePending.add(name);

        const action = enabled ? 'enable' : 'disable';
        try {
            // ⚠️ 插件名走 query（?name=），不拼进 path —— path 里的 {name} 会撞字面量路径（框架自带插件就叫 install → 与 POST /install 撞名 → 静默 404）
            const url = `${cfg.urls?.[action] || '/admin/marketplace/' + action}?name=${encodeURIComponent(name)}`;
            const r = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                // ★ force：有依赖方时用户点「继续」才带（不带就被引擎的反向保护拦下）
                body: JSON.stringify({ force: !!force }),
                credentials: 'same-origin',
            });
            const j = await r.json();
            if (r.ok && (j.code === 0 || j.ok)) {
                const row = (allRows || []).find((x) => x.name === name);
                window.Admin?.notify?.success(`「${row?.title || name}」已${enabled ? '启用' : '禁用'}`);
                // 菜单变了 → 让外壳（左侧菜单 + 顶部菜单搜索）跟着刷新
                notifyMenuRefresh();
                return true;   // ★ 调用方要靠返回值决定「要不要继续下一步」
            } else {
                window.Admin?.notify?.error(j?.message || `${enabled ? '启用' : '禁用'}失败 (HTTP ${r.status})`);
                return false;
            }
        } catch (e) {
            window.Admin?.notify?.error('网络错误: ' + e.message);
            return false;
        } finally {
            togglePending.delete(name);
            // ★ 事后以服务端为准重拉一次 —— 乐观值可能与服务端真实状态不一致（并发点击 / 请求失败 / 服务端拒绝），不重拉就会出现「明明启用了，插件管理里却显示未启用」
            syncTable();
        }
    }

    /* ---------- 事件委托(原型风格) ---------- */
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        const d = btn.dataset;

        /* ★ 点右上角的「叉叉」= **退出选中**（而不是切换到另一个视图）。
         * ⚠️ 必须**先于** `d.mkLocal` / `d.mkOwned` 两个分支判断 —— 叉叉在按钮**里面**，不拦住的话会一路冒泡到按钮的切换逻辑（结果虽然也是退出，但「已购插件」在未登录时会被登录弹窗拦下 → 点了叉叉反而弹登录窗，很怪）。
         */
        const clearEl = e.target.closest('[data-mk-clear]');
        if (clearEl) {
            e.preventDefault();
            e.stopPropagation();
            const which = clearEl.dataset.mkClear;
            if (which === 'local') {
                state.showLocal = false;
            } else if (which === 'owned') {
                state.showOwned = false;
            }
            renderTabs();
            renderFilterPills();
            renderOwnedBtn();
            syncTable();
            return;
        }

        // 搜索框的清空按钮 —— 清内容 + 立刻重查（不等 debounce）+ 焦点回输入框；⚠️ 标记挂在外层 span（显隐靠它），按钮自己不带 data-* → 只能 closest 找，不能读 btn.dataset
        if (e.target.closest('[data-mk-search-clear]')) {
            e.preventDefault();
            const input = $('[data-mk-search]');
            if (!input) return;
            clearTimeout(searchTimer);
            input.value = '';
            $('[data-mk-search-clear]')?.classList.add('hidden');
            state.keyword = '';
            input.focus();
            syncTable();
            return;
        }

        // 关闭弹窗
        if (d.mkCancel !== undefined && btn.closest('#addons-dynamic-modal')) {
            window.__addonsDynamicModal?.close();
            return;
        }

        // ★ 「先禁用再卸载」提示窗的「现在禁用」按钮
        // ⚠️ 先 resolve 再关窗 —— 关窗会触发 onClose → done(false)，顺序反了的话「同意禁用」会被「关窗 = 取消」冲掉
        if (d.mkDisableFirst !== undefined) {
            e.preventDefault();
            const done = disablePromptResolve;
            if (done) done(true);
            window.__addonsDynamicModal?.close();
            return;
        }

        // ★ 「有插件依赖它」提示窗的「继续操作」按钮（同上：先 resolve 再关窗）
        if (d.mkDependentsGo !== undefined) {
            e.preventDefault();
            const done = dependentsPromptResolve;
            if (done) done(true);
            window.__addonsDynamicModal?.close();
            return;
        }

        // 本地安装：走 v2.16+ upload-modal（已存在的 __addonsUploadModal）
        // ★ 本地安装也要先登录市场账号 —— 本地 ZIP 只提供「本体」，依赖一律从市场装（没账号装不了依赖 / 也没有购买权限）；未登录 → 先弹登录窗，登录成功后自动接着开上传窗；⚠️ modal 内部自己校验 admin 登录态（未登录跳 /admin/login）
        if (d.mkUpload !== undefined) {
            // ⚠️ 市场不可用 → 直接开上传窗（离线装）—— 市场还活着时弹登录窗是合理的（付费依赖要凭据）；市场挂了还弹 → 用户登不上去（要登的就是它）→ 永远进不了上传窗，本地安装被市场卡死；离线时后端会自己判断能不能装
            if (!state.user && state.marketAvailable) {
                // ★ 不再弹「需要先登录市场账号」的提示 —— 那个 toast 是多余的（用户点「本地安装」本来就知道要装插件）→ 直接弹登录窗，登录成功后自动接着开上传窗
                pendingUploadAfterLogin = true;
                openLoginModal();
                return;
            }
            window.__addonsUploadModal?.open();
            return;
        }

        // ★ 「已购插件」按钮 —— 只显示市场买过的插件（换数据源）
        if (d.mkOwned !== undefined) {
            if (!state.user) {
                // 没登录市场账号 → 没有「已购」这回事 → 直接弹登录窗
                openLoginModal();
                return;
            }
            state.showOwned = !state.showOwned;
            // 与「本地插件」互斥（两个都是视图开关，不能同时开）
            if (state.showOwned) {
                state.showLocal = false;
                // 分类页签复位到「全部」—— 已购清单可能一个分类都不落在当前页签上
                state.category = '';
            }
            renderTabs();
            renderFilterPills();
            renderOwnedBtn();
            syncTable();
            return;
        }

        // 市场账号
        if (d.mkAccount !== undefined) {
            if (state.user) {
                // ★ 打开前先刷一次「已购插件数」—— 弹窗里的数字要是实时的（后台手工开通授权后，登录快照里的旧数字不会自己变）
                fetchProfile().then(() => openInfoModal());
            } else openLoginModal();
            return;
        }

        // 登录提交
        if (d.mkLoginSubmit !== undefined) {
            const acctEl = document.querySelector('[data-mk-input="account"]');
            const pwdEl  = document.querySelector('[data-mk-input="password"]');
            const capEl  = document.querySelector('[data-mk-input="captcha"]');
            const account = (acctEl?.value || '').trim();
            const password = pwdEl?.value || '';
            if (!account || password.length < 6) {
                window.Admin?.notify?.error('请输入账号和至少 6 位密码');
                return;
            }
            // ⚠️ 图形验证码 —— 市场端出题自己验，token 形如 <key>:<字符>；⚠️ 只有市场端真的出了题才要求填（state.captchaToken 为空 = 市场端没启用验证码）
            const captchaAnswer = (capEl?.value || '').trim();
            if (state.captchaToken && !captchaAnswer) {
                window.Admin?.notify?.error('请输入验证码');
                return;
            }
            const captchaToken = state.captchaToken ? (state.captchaToken + ':' + captchaAnswer) : '';
            fetch(cfg.urls?.login || '/admin/marketplace/login', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ account, password, captcha_token: captchaToken }),
                credentials: 'same-origin',
            })
            .then((r) => r.json())
            .then((j) => {
                if (j.code === 0 && j.data) {
                    state.user = j.data;
                    saveSession();
                    // ★ 登录成功 → 「会话过期只提示一次」那道闸复位（下次再过期还能正常提示）
                    marketReauthPrompted = false;
                    renderAccountBtn();
                    // ★ 登录后「已购插件」按钮才出现
                    renderOwnedBtn();
                    // ★★ 登录后必须同步 window.__config.marketAuth —— getAuth() 读的是它（不是 localStorage）；页面渲染时它由 blade 从 localStorage 灌一次，登录发生在页面渲染之后 → 不同步的话表格 / 安装请求仍带「登录前」的身份（token=''）→ 市场端按游客判 → 有授权的插件仍显示「购买」
                    window.__config = window.__config || {};
            window.__config.marketAuth = {
                        token: j.data.token || ''
                    };
                    // ★ 登录后**立刻重拉表格** —— 否则屏幕上还是「登录前」的行（owned=false）。
                    const syncP = syncTable();
                    // ★ 顺带刷一次市场用户信息（已购插件数 / 已购插件页地址）
                    fetchProfile();
                    window.__addonsDynamicModal?.close('success');
                    window.Admin?.notify?.success('欢迎 ' + (state.user.username || ''));
                    // ★ 登录前点了「本地安装」→ 登录成功后**自动接着开上传窗**
                    if (pendingUploadAfterLogin) {
                        pendingUploadAfterLogin = false;
                        window.__addonsUploadModal?.open();
                    }
                    // ★ 登录前点了「安装 / 升级」→ 登录成功后自动接着装
        // ⚠️ 等表格重拉完再装 —— 行数据（owned / price）要拿登录后那份，否则付费插件会拿登录前的 owned=false 白白多走一次「二次确认」
                    if (pendingActionAfterLogin) {
                        const act = pendingActionAfterLogin;
                        pendingActionAfterLogin = null;
                        Promise.resolve(syncP)
                            .then(() => doInstall(act.name, act.kind === 'upgrade', act.version))
                            .catch(() => { /* doInstall 内部已提示，失败不外抛 */ });
                    }
                } else {
                    // ★ CSRF 失败（419）→ 中文提示，别把 Laravel 的英文原文 "CSRF token mismatch." 直接甩给用户
                    window.Admin?.notify?.error(csrfErrorText(j.message || '登录失败'));
                    // ★ 验证码**一次性消费**（答对也作废）→ 失败后换一题并清空输入
                    if (capEl) capEl.value = '';
                    loadCaptcha();
                }
            })
            .catch((err) => {
                const raw = String(err?.message || '');
                window.Admin?.notify?.error(
                    /csrf/i.test(raw) ? '登录态已过期，请刷新页面后重试' : ('登录网络错误: ' + raw)
                );
            });
            return;
        }

        // 登出
        if (d.mkLogoutBtn !== undefined) {
            // ⚠️ 带上 token —— 服务端据此吊销这枚会话（市场 token 落库可吊销，只清 localStorage 的话泄漏出去的 token 还能用到过期为止）
            const logoutAuth = getAuth();
            fetch(cfg.urls?.logout || '/admin/marketplace/logout', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ token: logoutAuth.token || '' }),
                credentials: 'same-origin',
            })
            .then((r) => r.json().catch(() => null).then((j) => ({ ok: r.ok && j && j.code === 0, j })))
            .catch(() => ({ ok: false, j: null }))
            .then((res) => {
                // ⚠️ 吊销失败 → 如实报错，且不清本地会话 —— 吊销由市场端做（框架只转发）→ 市场不可达时这枚会话仍然有效；清掉 localStorage 就等于「假登出」（可重试才是真的）
                if (!res.ok) {
                    window.Admin?.notify?.error(
                        (res.j?.message || '市场登出失败') + '（这枚会话仍有效，可稍后重试）'
                    );
                    return;
                }
                clearSession();
                renderAccountBtn();
                // ★ 登出 → 「已购插件」按钮隐藏 + 退出已购视图
                state.showOwned = false;
                renderOwnedBtn();
                // ★ 登出也要清 window.__config.marketAuth —— 否则已登出的身份还在 getAuth() 里继续用（同源问题）
                window.__config = window.__config || {};
            window.__config.marketAuth = { token: '' };
                state.profile = null;
                syncTable();
                window.__addonsDynamicModal?.close();
                window.Admin?.notify?.info('已登出会员账号');
            });
            return;
        }

        // 筛选:tab(服务端 filter —— 切 category 后必须重拉)
        if (d.mkTab !== undefined) {
            state.showLocal = false;
            state.category = d.mkTab || '';
            renderTabs();
            renderFilterPills();
            syncTable();
            return;
        }

        // 筛选:价格(服务端 filter —— 切 price 后必须重拉)
        if (d.mkPrice !== undefined) {
            state.showLocal = false;
            state.price = d.mkPrice;
            state.category = '';
            renderTabs();
            renderFilterPills();
            syncTable();
            return;
        }

        // 筛选：类型（★ 改为服务端过滤）—— 原来只跑客户端 setFilter → 分页器的「共 N 条 / M 页」用的是服务端的 total，切类型后分页数纹丝不动，而且翻页只筛得到当前页那 20 行；现在 type 跟着 show/category/price 一起发给服务端
        // ⚠️ 不再把 showLocal 置回 false ——「本地插件」视图下选类型不切回市场插件；只有「分类」/「是否免费」这两个市场维度才会切回市场插件（见上面两个分支）
        if (d.mkType !== undefined) {
            state.type = d.mkType;
            state.category = '';
            renderTabs();
            renderFilterPills();
            syncTable();
            return;
        }

        // 筛选：本地插件 chip（toggle，服务端维度 show=local|market）
        // ⚠️ 维度模型：分类 / 是否免费 = 市场维度（进本地视图时清掉）；类型 = 正交维度（本地/市场都能选，不清）；⚠️ 价格必须清 —— 本地视图下价格分段不高亮（renderFilterPills 里 !state.showLocal 才算激活）→ 留着它 = 服务端在按一个用户看不见的条件筛列表
        if (d.mkLocal !== undefined) {
            state.showLocal = !state.showLocal;
            if (state.showLocal) {
                state.category = '';
                state.price = 'all';
                // ★ 与「已购插件」视图互斥
                state.showOwned = false;
                renderOwnedBtn();
            }
            renderTabs();
            renderFilterPills();
            syncTable();   // ← 必须 syncTable 触发 ajaxURLGenerator 重算 show=local,否则只跑客户端 setFilter 拿不到本地独有插件
            return;
        }

        // 刷新
        if (d.mkRefresh !== undefined) {
            // ★ 图标转圈 —— 与 crud-table.js 的 refresh 动作同一套写法（图标 id 保持框架标准写法）。
            const icon = document.getElementById(btn.dataset.crudRefreshIcon || 'la-table-refresh-icon');
            if (icon) {
                icon.style.transition = 'transform .6s ease';
                icon.style.transform = 'rotate(360deg)';
                setTimeout(() => { icon.style.transform = ''; }, 700);
            }
            syncTable().then(() => window.Admin?.notify?.success('列表已刷新'));
            return;
        }

        // 行内操作
        if (d.mkInstall) { closeVersionDrop(); doInstall(d.mkInstall, false, d.mkVersion); }
        else if (d.mkUpgrade) { closeVersionDrop(); doInstall(d.mkUpgrade, true, d.mkVersion); }
        else if (d.mkConfig) openConfig(d.mkConfig);
        else if (d.mkDeps) openDependencies(d.mkDeps);          // ★ 依赖清单
        else if (d.mkUninstall) doUninstall(d.mkUninstall);
    });

    // 状态开关(change 事件,不重渲整行)
    document.addEventListener('change', async (e) => {
        const sw = e.target.closest('[data-mk-switch]');
        if (!sw) return;
        const name = sw.dataset.mkSwitch;
        const prev = (allRows || []).find((x) => x.name === name);

        // ★ 上一次请求还在飞 → 忽略这次点击；浏览器已经把 checkbox 翻了 → 不拨回去界面就是错的，而 syncTable() 还没跑
        if (togglePending.has(name)) {
            sw.checked = prev ? !!prev.enabled : false;
            return;
        }

        // ★ 禁用前：有插件依赖它 → 弹窗提示，点「继续」才照禁（带 force）；取消 → 开关拨回原状（浏览器已经把它翻成「关」了）
        let force = false;
        if (!sw.checked) {
            const go = await confirmDependents(name, prev?.title || name, 'disable');
            if (go === null) {
                sw.checked = true;
                return;
            }
            force = go;
        }

        // 乐观更新（事后会被 syncTable() 用服务端数据覆盖）
        if (prev) prev.enabled = sw.checked;
        toggleEnabled(name, sw.checked, force);
    });

    // 搜索框(300ms debounce) + 清空按钮(有内容才出现,点了立刻清空并重查)
    let searchTimer;
    const searchEl = $('[data-mk-search]');
    const searchClearEl = $('[data-mk-search-clear]');
    const syncSearchClear = () => searchClearEl?.classList.toggle('hidden', !searchEl?.value);
    if (searchEl) {
        searchEl.addEventListener('input', function () {
            clearTimeout(searchTimer);
            const v = this.value;
            syncSearchClear();
            searchTimer = setTimeout(() => { state.keyword = v; syncTable(); }, 300);
        });
    }

    // token 失效 → 清会话回登录 modal
    window.addEventListener('market:reauth-required', () => {
        window.Admin?.notify?.warn('会员账号登录已过期,请重新登录');
        clearSession();
        renderAccountBtn();
        // ★ 也要刷新「已购插件」按钮 —— 原来漏了 → 清了会话但按钮还在；顺带退出已购视图（没登录就没「已购」这回事）
        state.showOwned = false;
        renderOwnedBtn();
        // ⚠️ 同一次页面访问里只弹一次 —— 用户把弹窗关掉后，下一次表格刷新（筛选 / 搜索 / 翻页）又会拿到 auth_expired → 又弹一次；⚠️ 用户主动点「安装 / 升级 / 本地安装」那条路（requireLogin）不受此闸限制
        if (marketReauthPrompted) return;
        marketReauthPrompted = true;
        openLoginModal();
    });

    /* ---------- 启动 ---------- */
    const tableEl = document.getElementById('addons-market-table');
    if (tableEl) {
        /*
     * ★ 表格 URL 的拼法 —— 凭据不进 URL。Tabulator 的 ajaxURLGenerator 是在默认 loader 内部调用的，一旦用 ajaxRequestFunc 顶掉默认 loader，生成器就得自己调（否则 URL 少了全部 query）；⚠️ 所以生成器提成具名函数 buildTableUrl，两处共用。
     */
        const buildTableUrl = (url, _config, _params) => {
            const show = cfg._show || 'market';
            const kw = (state.keyword || '').trim();
            // ★ syncTableCore() 显式设 cfg._page = 1，确保切 filter 后重置；用户点分页时 Tabulator 自带 _params.page 生效（可能为 2/3…）
            const page = cfg._page != null ? cfg._page : (_params.page || 1);
            const size = _params.size || 20;
            // ★ 排序条件（下载量列）—— Tabulator 远程排序把条件放在 params.sort = [{field, dir}]；表是远程分页（每页只拿 20 行）→ 排序必须走服务端，否则本地排序只重排当前页 → 点一下「看着没反应」
            const sort = Array.isArray(_params.sort) ? _params.sort[0] : null;
            const sortField = (sort && sort.field) ? String(sort.field) : '';
            const sortDir = (sort && sort.dir) ? String(sort.dir) : '';
            const qs = [
                'show='     + encodeURIComponent(show),
                'category=' + encodeURIComponent(cfg._category || ''),
                'price='    + encodeURIComponent(cfg._price    || 'all'),
                // ★ 类型也走服务端 → 分页数(total / last_page)随之变化
                'type='     + encodeURIComponent(state.type === 'all' ? '' : (state.type || '')),
                'kw='       + encodeURIComponent(kw),
                // ★ 排序条件随请求发给服务端（字段过服务端白名单）
                'sort[0][field]=' + encodeURIComponent(sortField),
                'sort[0][dir]='   + encodeURIComponent(sortDir),
                'page='     + encodeURIComponent(page),
                'size='     + encodeURIComponent(size),
                '_pjax=1',
            ].join('&');
                return url + (url.includes('?') ? '&' : '?') + qs;
        };

        table = new Tabulator(tableEl, {
            columns: COLUMNS,
            // ★ 不要 ajaxURL：Tabulator 实例化时若配 ajaxURL 会立即 fetch 一次，跟下面的 syncTable() 重叠 → 首次进入两次 ajax；把首次 fetch 完全交给 syncTableCore() 走 setData(baseURL) 触发，这样首次只会发一个请求
            ajaxURLGenerator: buildTableUrl,
            /*
     * ★ 凭据走请求头（X-Token）—— 不塞 query（塞 query 会进 nginx access log / 浏览器历史 / Referer）；⚠️ 不能用 ajaxConfig：它在 Tabulator 初始化时就被快照了 → 页内登录后 token 变了、头里还是登录前那把 → 表格永远按游客判；ajaxRequestFunc 每个请求都调一次 → 拿到的永远是当前 token。
     */
            ajaxRequestFunc: (url, config, params) => {
                const finalUrl = buildTableUrl(url, config, params);
                const token = getAuth().token || '';

                return fetch(finalUrl, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(token ? { 'X-Token': token } : {}),
                    },
                    credentials: 'same-origin',
                }).then((r) => {
                    if (!r.ok) throw new Error('Ajax Load Error - Connection Error: ' + r.status);
                    return r.json();
                });
            },
            ajaxResponse: (url, _params, response) => {
                // ⚠️ 统一信封：列表载荷在 response.data 里 {rows:[…], total, page, last_page, per_page, market_available, …}；Tabulator 远程分页读的是 {data: 行数组, last_page, per_page, total} —— 信封的 data 是对象 → 不能直接把 response 返给它，要自己拼一个
        // ⚠️ 判据顺序很重要：① auth_expired 必须先于 code 判据（认证过期响应是 code=0，落进通用分支就永远不会触发重新登录）② market_available=false（市场不可达）→ 服务端已降级返本地插件行，这里照常渲染 + 顶部提示条，不能当错误处理
                const payload = (response && response.code !== undefined && response.data && typeof response.data === 'object')
                    ? response.data
                    : (response || {});
                // ① 市场登录失效（市场端说你的会话过期）→ 清会话 + 弹市场登录窗
        // ⚠️ 本地插件行照常渲染 —— 市场会话过期 ≠ 本地插件不可用；原来一律 allRows = [] → 表格被清空 + 弹窗挡着 → 用户连本地插件都点不到
                if (payload.auth_expired && payload.reauth_action === 'clear_session_and_relogin') {
                    handleMarketAuthExpired();
                    const rows = Array.isArray(payload.rows) ? payload.rows : [];
                    allRows = rows;
                    state.marketAvailable = payload.market_available !== false;
                    state.marketError = payload.market_error || '';
                    renderMarketBanner();
                    return {
                        data: rows,
                        last_page: payload.last_page || 1,
                        per_page: payload.per_page || rows.length || 0,
                        total: Number(payload.total ?? rows.length),
                        current_page: payload.page || 1,
                    };
                }
                // ② 后台管理员会话失效（admin.auth 中间件返 {code: 401}，HTTP 恒 200）
        // ⚠️ 原来落进下面的通用失败分支 → 「拉取市场列表失败」+ 空表，用户只看到「已购插件没数据」，不知道是自己后台掉线了
                if (response && response.code === 401) {
                    handleAdminSessionExpired();
                    allRows = [];
                    return { data: [], last_page: 1 };
                }
                if (response && (response.code === 1 || response.code === 0)) {
                    const rows = Array.isArray(payload) ? payload : (payload.rows || []);
                    allRows = rows;
                    // ★ 缓存服务端真实 total —— 给自定义 paginationCounter 用（'rows' 默认值会算 last_page * size = 60，不是真实 51）
                    serverTotal = Number(payload.total || rows.length);
                    // 市场可用性(服务端降级时为 false)
                    state.marketAvailable = payload.market_available !== false;
                    state.marketError = payload.market_error || '';
                    renderMarketBanner();
                    return {
                        data: rows,
                        last_page: payload.last_page || 1,
                        per_page: payload.per_page || rows.length || 0,
                        total: serverTotal,
                        current_page: payload.page || 1,
                    };
                }
                window.Admin?.notify?.error(response?.message || '拉取市场列表失败');
                allRows = [];
                return { data: [], last_page: 1 };
            },
            layout: 'fitColumns',
            pagination: true,
            paginationMode: 'remote',    // 服务端分页(后端返 total / last_page)
            // ★ 远程排序 —— 表是服务端分页（每页只拿 20 行），Tabulator 默认的 'local' 排序只重排当前页 → 点「下载」列头看着没反应；'remote' 会把排序条件随请求发给服务端（见 ajaxURLGenerator）
            sortMode: 'remote',
            paginationSize: 20,
            paginationSizeSelector: [10, 20, 50, 100],
            // ★ 分页与框架列表页同款：Tabulator 默认英文 → 这里给中文 locale；框架那套在 resources/js/admin/crud/crud-table.js 的 zhLangs()，但 mod 与框架 lib 不同模块图（import 不到）→ 照抄一份
            locale: 'zh-cn',
            langs: {
                'zh-cn': {
                    // ⚠️ 加载 / 出错文案在 data 段 —— Tabulator 6 的加载态走 alert 模块，文案取 langs[locale].data.loading（默认英文 "Loading"）→ 中文站要显示「加载中」
                    data: { loading: '加载中…', error: '加载失败，点右上角「刷新」重试' },
                    pagination: {
                        page_size: '每页',
                        page_title: '前往页面',
                        first: '首页', first_title: '首页',
                        prev: '上一页', prev_title: '上一页',
                        next: '下一页', next_title: '下一页',
                        last: '末页', last_title: '末页',
                    },
                },
            },
            paginationCounter: function (pageSize, currentRow, currentPage, totalPages, totalRows) {
                // ★ 与框架 crud-table.js 同一套算法与文案（显示 第 from - to 条，共 N 条）：total 用 closure serverTotal（服务端返的真实数，不靠 last_page × size 推）；currentRow 是当前页首行的 1-based 序号（remote 模式）—— 别再加 1
                const total = serverTotal || totalRows || 0;
                const from  = total > 0 && currentRow > 0 ? currentRow : 0;
                const to    = Math.max(from, Math.min(from + pageSize - 1, total));
                return `<span>显示 ${from} - ${to} 共 ${total} 条</span>`;
            },
            ajaxParams: { page: 'page', size: 'size' },   // 把 Tabulator 分页参数映射到 ?page=&size=
            // ★ placeholder = 「表里没有行」时的内容 → 给一个常驻节点，由下面的 dataLoading / dataLoaded 事件改它的内容（加载态 / 空态分开）
                                        // ⚠️ 别写死成 '加载中...' —— 那是「空表」不是「在加载」，本地一个插件都没有时就会永远显示「加载中...」
            placeholder: placeholderEl,
        });
        // ★ placeholder 只管空态 —— 加载中 / 加载失败都走 Tabulator 自带的 alert 遮罩（框架其它表也是这个口径：crud-table.js 的 placeholder 只有「暂无数据」）
        // ⚠️ 别再自己写「加载中…」→ 和自带遮罩叠成两个加载提示；⚠️ 加载中要把空态文案藏起来 —— 否则遮罩上叠着「暂无插件」，看着像「加载完了但一个插件都没有」
        const hidePlaceholder = (hide) => { placeholderEl.style.display = hide ? 'none' : ''; };
        table.on('dataLoading', () => hidePlaceholder(true));
        table.on('dataLoaded', () => { hidePlaceholder(false); setPlaceholder(emptyStateHtml()); });
        table.on('dataLoadError', () => { hidePlaceholder(true); setPlaceholder(''); });   // 错误提示由自带 alert 负责
        // ★ v3.x 关键修复：Tabulator 的 setData/setFilter 必须等 tableBuilt 事件，否则报「Table Not Initialized」+ verticalFillMode null uncaught；syncTable() 内部会判断 tableReady，未就绪就 hold 住
        table.on('tableBuilt', () => {
            tableReady = true;
            if (pendingSync) {
                const p = pendingSync; pendingSync = null; p();
            }
        });
        // ★ 「操作」列宽度按本页实际按钮自适应（renderComplete = 行渲染完、DOM 已就绪）
        table.on('renderComplete', () => syncOpsColumnWidth());
    }

    loadSession();
    renderAccountBtn();
    // ★ 「已购插件」按钮（未登录时隐藏）
    renderOwnedBtn();
    // ★ 已登录市场账号 → 拉一次市场用户信息（实时「已购插件数」）
    if (state.user) fetchProfile();
    renderTabs();        // 首屏还没有分类 → 只渲染「全部」;站点信息到达后重渲
    renderFilterPills(); // ★ 价格/类型/本地 分段控件默认 active 态(初始 render)
    renderMarketBanner();// ★ 市场不可用时的顶部提示条(首屏)
    // ★ 拉市场站点级信息(站点地址 / 注册地址 / 插件分类)—— 一个接口拿全；不 await（首屏不等它，跨主机时最多 5s，不能拖住页面渲染）；到达后重渲页签(分类在里面)—— 注册链接在登录弹窗里用，那里会 await 这个 promise
    fetchMarketConfig().then((mcfg) => {
        state.marketConfig = mcfg;
        renderTabs();
        // ★ 站点信息是异步到的 —— 表可能已经渲染完，「开发者」列的链接靠 developer_url_prefix 拼 → 到达后重画一次行
        try { table?.redraw(true); } catch (e) { /* 表还没建好 → 首次渲染时就会带上 */ }
    });
    // ⚠️ 本地安装成功后 upload-modal 会调 window.__market.reload() 刷新表格 —— 这个钩子以前从来没定义过 → 装完插件表格不刷新（用户以为没装上）
    window.__market = window.__market || {};
    window.__market.reload = () => { syncTable(); notifyMenuRefresh(); };
    // ★ 通用弹窗里的配置表单保存成功 → shared/overlay/modal.js 派发 pat:table-refresh → 重拉表格（配置项数量变了，表格里的「已配置」列要跟着更新）
    document.addEventListener('pat:table-refresh', () => { syncTable(); });
    await syncTable();   // 第一次拉数据(tableReady gate 在 syncTable 内部)
}

// core.js boot 走 mod.default[action],这里用 export default 对齐 user.js / article.js 模式
export default { index };
