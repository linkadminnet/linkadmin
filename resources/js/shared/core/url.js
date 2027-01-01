/*!
 * url.js — 跨端公共：URL 处理工具集（fix / cdn / q / parse / build / assetUrl / assetVersion）
 *   fix('users') → '/users';cdn(path, base) → base + path;q('page') → '2' 或 null */

import { config } from './config.js';

/** 把相对路径补全成绝对路径;已是绝对 URL / 站点绝对路径 / addon 路径则原样。 */
export function fix(url, base = '') {
    if (!url) return url;
    if (/^(?:[a-z]+:)?\/\//i.test(url)) return url;  // 绝对 URL
    if (url.startsWith('/addons/')) return url;       // addon 路径
    if (url.startsWith('/')) return url;             // 站点绝对路径
    return (base ? base.replace(/\/+$/, '') + '/' : '/') + url;
}

/** 把相对路径补 CDN 域名;已是绝对 URL / data: URL 则原样。 */
export function cdn(url, cdnBase = '', domain = '') {
    const isAbs = /^(?:[a-z]+:)?\/\//i.test(url) || url.startsWith('data:');
    if (isAbs) return url;
    const u = (cdnBase || '') + url;
    return domain ? domain + u : u;
}

/** 读 query string 中指定 name 的值（兼容 `query(name, url)`）。 */
export function q(name, url) {
    url = url || window.location.href;
    name = String(name).replace(/[\[\]]/g, '\\$&');
    const m = new RegExp('[?&]' + name + '(?:=([^&#]*)|&|#|$)').exec(url);
    if (!m) return null;
    return m[1] ? decodeURIComponent(m[1].replace(/\+/g, ' ')) : '';
}

export function parse(str) {
    str = (str || window.location.search).replace(/^\?/, '');
    const out = {};
    new URLSearchParams(str).forEach((v, k) => { out[k] = v; });
    return out;
}

export function build(obj) {
    return new URLSearchParams(obj).toString();
}

/**
 * 读 asset version（缓存版本号，cache-bust 的 `?v=`）—— 唯一出口是页面级配置 window.__config.asset.version。
 */
export function assetVersion() {
    const cfg = config.asset;
    return (cfg && cfg.version) || '';
}

/**
 * 读 CDN 域名与目录清单；`paths` 与服务端 `config('cdn.paths')` 同源 —— 唯一出口是页面级配置 window.__config.asset。
 */
function cdnMeta() {
    const cfg = config.asset;
    return {
        base: ((cfg && cfg.base) || '').replace(/\/+$/, ''),
        paths: (cfg && Array.isArray(cfg.paths) ? cfg.paths : []).filter(Boolean),
    };
}

/** 把 public 相对路径拼成可访问 URL：命中 CDN 目录（/static/ 与 /addons/）→ 换 CDN 域名。
 *  ⚠️ 服务端 asset() 由 CdnUrlGenerator 换域名，前端拼的 URL 必须自己过这一道，否则 dynamic import 的 mod 与懒加载 vendor 会绕过 CDN。 */
export function assetUrl(path) {
    if (!path) return path;
    if (/^(?:[a-z]+:)?\/\//i.test(path)) return path;   // 绝对 URL

    const { base, paths } = cdnMeta();
    if (!base) return path;

    const seg = path.replace(/^\//, '').split('/')[0] || '';
    if (!paths.includes(seg)) return path;

    return base + (path.startsWith('/') ? path : '/' + path);
}
