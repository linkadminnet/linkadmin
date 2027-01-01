/*!
 * shared/core/preline.js —— preline UMD 动态注入 + autoInit（admin / web 共用）
 * ⚠️ 调用点必须排在所有 import 求值之后（vendor-globals 先 evaluate），否则 preline 永久禁用
 */
import { assetUrl } from "./url.js";

/**
 * 注入 preline UMD 并 autoInit；⚠️ 立即启动（不等语言包）—— preline 与语言包并行加载。
 * @param {string} url   preline 产物地址（admin 全量包 / web 瘦包）
 * @param {string} label 报错前缀（`[linkadmin]` / `[linkweb]`）
 */
export function injectPreline(url, label) {
    const load = () => {
        if (window.__prelineLoading) return window.__prelineLoading;
        window.__prelineLoading = new Promise((resolve, reject) => {
            const s = document.createElement("script");
            s.src = assetUrl(url);
            s.onload = () => resolve();
            s.onerror = () => reject(new Error(`${label} preline UMD load failed: ${url}`));
            document.head.appendChild(s);
        });
        return window.__prelineLoading;
    };

    const autoInit = () => {
        if (window.HSStaticMethods?.autoInit) {
            window.HSStaticMethods.autoInit();
        }
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => load().then(autoInit));
    } else {
        load().then(autoInit);
    }
}
