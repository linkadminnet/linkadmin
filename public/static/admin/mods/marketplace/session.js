/*!
 * marketplace/session.js —— 市场账号会话：localStorage ⇄ window.__config.marketAuth。真源是 localStorage（服务端不知道）→ 必然是「页面加载时灌一次」的同步；改造前散在两个 blade 内联脚本 + browse.js 登录/登出两处回写 → 全仓 5 处写同一个对象，现在收在这里（import 即完成）。
 * ⚠️ marketAuth 是运行期状态，不是配置 —— 它由客户端改，不来自服务端 payload。
 */

/** localStorage 键名 —— 与 browse.js 内部用的是同一个。 */
export const SESSION_KEY = 'addons.market.session';

/** 从 localStorage 读会话（解析失败静默 → null）。 */
export function readSession() {
    try {
        const saved = localStorage.getItem(SESSION_KEY);
        if (!saved) return null;
        const s = JSON.parse(saved);
        return (s && typeof s === 'object') ? s : null;
    } catch (e) {
        return null;
    }
}

/**
 * 从会话里取 **token**。
 * ⚠️⚠️ **顶层优先** —— 市场 `/login` 的响应把凭据放在顶层（`{uid, token, owned_count, userinfo: {...}}`），而 `userinfo` 里只有 uid 没有 token。写成「优先取 userinfo」→ 页面一刷新（iframe 重载）marketAuth 就被清成空 →「本地安装」「已购插件」空列表。⚠️ 只认 token，没有 uid —— 市场端的身份只来自凭据，uid 是调用方自称的（可伪造）⇒ 一律不再传。
 */
export function readCredentials(s) {
    if (!s || typeof s !== 'object') return { token: '' };

    if (s.token) {
        return { token: s.token };
    }

    const u = s.userinfo || {};

    return { token: u.token || '' };
}

/**
 * 把会话灌进 `window.__config.marketAuth`。
 * ⚠️ 兼容两种存的形状：顶层 `{token}` 与 `{userinfo: {token}}`。
 */
export function syncAuth() {
    const { token } = readCredentials(readSession());

    window.__config = window.__config || {};
    window.__config.marketAuth = token
        ? { token }
        : { token: '' };

    return window.__config.marketAuth;
}

/** ★ import 本模块即完成同步 —— 调用方（browse.js / upload.js）读完就是最新值。 */
syncAuth();

/**
 * 清掉浏览器里那份市场会话（登出 / 登录失效）。
 * ⚠️ 顺带把 `window.__config.marketAuth` 一起清空 —— 否则「已登出」后 getAuth() 还能拿到旧 token。
 */
export function clearSession() {
    try {
        localStorage.removeItem(SESSION_KEY);
    } catch (e) {
        // 隐私模式下 removeItem 会抛 —— 忽略（内存里的 marketAuth 照样清）
    }

    syncAuth();
}
