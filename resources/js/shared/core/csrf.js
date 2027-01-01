/*!
 * csrf.js —— CSRF token 的两个来源：csrf() 是页面快照（明文，session 一换就作废），xsrfHeaders() 是 cookie（加密串，永不过期）
 * ⚠️ 发请求一律用 csrfHeaders()；两个头不能一起发（服务端先看 X-CSRF-TOKEN，过期快照会把新 cookie 挡掉 → 419）
 */
import { config } from './config.js';

/**
 * 明文 CSRF token（页面快照）。
 * ⚠️ 会过期：session 换过（另一端登录 / 登出 / 一键登录）后这份快照就作废；长驻页面请改用 {@link csrfHeaders}。
 */
export function csrf() {
    const fromConfig = config.csrf;
    if (typeof fromConfig === 'string' && fromConfig) return fromConfig;

    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

/**
 * CSRF 头（只认 cookie）—— 长驻页面用这个，永不过期。
 * @returns {Record<string, string>} 有 cookie → `{ 'X-XSRF-TOKEN': … }`；没有 → `{}`
 */
export function xsrfHeaders() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    if (!match) return {};

    try {
        const token = decodeURIComponent(match[1]);
        return token ? { 'X-XSRF-TOKEN': token } : {};
    } catch (_) {
        return {};
    }
}

/**
 * ⚠️ 发请求用的 CSRF 头只给一个：两个一起发会让过期快照把新 cookie 挡掉。
 * @returns {Record<string, string>}
 */
export function csrfHeaders() {
    const xsrf = xsrfHeaders();
    if (Object.keys(xsrf).length) return xsrf;

    const token = csrf();
    return token ? { 'X-CSRF-TOKEN': token } : {};
}
