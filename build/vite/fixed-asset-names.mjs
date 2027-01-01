/*!
 * build/vite/fixed-asset-names.mjs —— 把 assets/ 下的产物改成固定文件名（hash 搬到 URL 的 ?v= 上）
 * ⚠️ 固定名 + ?v= 仍按路径被 CDN 缓存 → assets/ 的 TTL 必须降到 3600，否则 CDN 一直发旧 chunk
 */

import { existsSync, readFileSync, readdirSync, renameSync, writeFileSync } from "node:fs";
import { join, resolve } from "node:path";

/**
 * 文件名里的 hash 段：-<hash>.<ext>，hash 恒为 8 位（命名模板里自己定的）。
 * ⚠️ 用固定 8 位而不是 {8,} → {8,} 会把名字里自带一串长横线的文件误当成 hash → 被改名
 */
const HASHED_NAME = /^(.+)-([A-Za-z0-9_-]{8})(\.[^.]+)$/;

/**
 * @param {object}  options
 * @param {string}  [options.outDir]  产物根目录（留空 = 从 Vite 解析后的 config 取）
 */
export function fixedAssetNamesPlugin({ outDir = null } = {}) {
    // ⚠️ 产物目录从 Vite 解析后的 config 取，不写死 → 写死的话 vite build --outDir 会改到错的目录，固定名模式形同虚设
    let resolvedOutDir = outDir;

    return {
        name: "linkadmin:fixed-asset-names",
        apply: "build",

        configResolved(config) {
            if (!resolvedOutDir && config.build?.outDir) {
                resolvedOutDir = resolve(config.root, config.build.outDir);
            }
        },

        /**
 * 跑在所有产物写完之后（closeBundle），也跑在 buildHashPlugin 之前
 * —— 插件数组的顺序决定 closeBundle 的顺序，而 __buildHash 要对改写后的最终产物求哈希
 */
        closeBundle() {
            const root = resolvedOutDir || "public/static/build";
            const assetsDir = join(root, "assets");
            if (!existsSync(assetsDir)) return;

            // ① 重命名：X-<hash>.<ext> → X.<ext>，记下 hash
            const renames = [];

            for (const name of readdirSync(assetsDir)) {
                const m = HASHED_NAME.exec(name);
                if (!m) continue;

                const [, base, hash, ext] = m;
                const fixed = `${base}${ext}`;

                renameSync(join(assetsDir, name), join(assetsDir, fixed));
                renames.push({ old: name, fixed, hash });
            }

            if (!renames.length) return;

            // ② 改写产物里的引用：只替换文件名部分（目录前缀原样保留）→ 三种引用形态一次覆盖
            const rewrite = (text) => {
                for (const { old, fixed, hash } of renames) {
                    text = text.split(old).join(`${fixed}?v=${hash}`);
                }
                return text;
            };

            for (const dir of ["entry", "assets"]) {
                const d = join(root, dir);
                if (!existsSync(d)) continue;

                for (const name of readdirSync(d)) {
                    if (!/\.(js|mjs|css|html)$/.test(name)) continue;

                    const p = join(d, name);
                    writeFileSync(p, rewrite(readFileSync(p, "utf8")));
                }
            }

            // ③ manifest 同步（Laravel 的 preload 靠它）
            const manifestPath = join(root, "manifest.json");
            if (existsSync(manifestPath)) {
                writeFileSync(manifestPath, rewrite(readFileSync(manifestPath, "utf8")));
            }
        },
    };
}
