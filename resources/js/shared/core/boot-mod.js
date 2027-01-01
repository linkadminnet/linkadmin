/*!
 * shared/core/boot-mod.js —— 两端 boot() 的公共尾段：模块名 → mod URL → 动态 import → 调 action
 * ⚠️ 两端只差四处：mod 根目录、是否追加 `&_=<时间戳>`、日志前缀、回调拿到的宿主对象（Admin / Web）。
 */
import { assetVersion, assetUrl } from "./url.js";

/**
 * 加载并派发一个业务 mod。
 * @param {object}  o
 * @param {string}  o.name       模块名（相对名 → 拼 modsBase；`/` 或 `http` 开头 = 绝对路径，原样用）
 * @param {string}  [o.action]   mod 默认导出的方法名（默认 index）
 * @param {string}  o.modsBase   相对名的根目录（`/static/admin/mods/` · `/static/web/mods/`）
 * @param {boolean} [o.cacheBust] 相对名是否再追加 `&_=<页面加载时间戳>`（web 端绕开启发式缓存）
 * @param {object}  o.host       传给 mod 方法的宿主对象（Admin / Web）
 * @param {string}  o.logPrefix  console 前缀（`[Admin]` / `[Web]`）
 */
export function bootMod({ name, action = "index", modsBase, cacheBust = false, host, logPrefix }) {
    // cache-busting 版本号：页面级配置 window.__config.asset.version
    const v = assetVersion();

    let url;
    if (name.startsWith("/") || name.startsWith("http")) {
        // ⚠️ /addons/** 的 mod 不在 AssetVersion::SCAN_DIRS 里 → ?v= 不随其改动变化
        url = name.endsWith(".js") ? name : name + ".js";
        url += (url.includes("?") ? "&" : "?") + "v=" + v;
    } else {
        url = modsBase + name + ".js?v=" + v + (cacheBust ? "&_=" + Date.now() : "");
    }

    // ★ CDN：/static/ 与 /addons/ 的路径换 CDN 域名（服务端 asset() 由 CdnUrlGenerator 负责）
    url = assetUrl(url);

    // ⚠️ ESM 动态 import() 的 base 是模块自身 URL → 站点绝对路径在 Vite dev 下打到 5173 → 404，必须拼 origin
    if (url.startsWith("/") && !url.startsWith("//")) {
        url = (window.location.origin || "") + url;
    }

    const dispatch = (mod) => {
        const module = mod.default || {};
        const fn = module[action];
        if (typeof fn !== "function") {
            console.warn(`${logPrefix} Module "${name}" has no method "${action}"`);
            return;
        }
        try {
            fn(host);
        } catch (e) {
            console.error(`${logPrefix} Error in module "${name}.${action}":`, e);
        }
    };

    import(url).then(dispatch).catch((err) => {
        console.error(`${logPrefix} Failed to load module "${url}":`, err);
    });
}
