/*!
 * build/addon-css/source-hash.mjs —— 插件自己源码的指纹：清单记下编产物时那份源码的指纹 → 守门脚本判「产物相对源码过期」
 * ⚠️ 注释改动也会让指纹变 —— 那不是 bug：重编一次产物就一致了
 */

import { createHash } from "node:crypto";
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { dirname, relative, resolve } from "node:path";

/** `**` 段的占位符（用它，避免在正则里跟分隔符打架）。 */
const GLOBSTAR = "@@globstar@@";

/**
 * ⚠️ 单文件（无通配，如 `resources/js/ext/preline/dist/index.js`）也要算进去。
 * @param {string} cssFile `@source` 所在文件（相对路径以它为基准）
 * @param {string} glob
 * @returns {{base: string, pattern: string}}
 */
export function splitSourceGlob(cssFile, glob) {
    const parts = glob.split("/");
    let i = 0;
    while (i < parts.length && !/[*?[]/.test(parts[i])) {
        i++;
    }

    if (i === parts.length) {
        return {
            base: resolve(dirname(cssFile), parts.slice(0, -1).join("/") || "."),
            pattern: parts[parts.length - 1],
        };
    }

    return {
        base: resolve(dirname(cssFile), parts.slice(0, i).join("/") || "."),
        pattern: parts.slice(i).join("/"),
    };
}

/**
 * glob 模式 → 正则（`**` → 任意层级含零层，`*` → 单层任意字符）；⚠️ `**` 那一段要同时匹配本层文件与子目录里的文件 → 它自己吃掉分隔符，不能再多拼一个 `/`
 * @param {string} pattern
 * @returns {RegExp}
 */
function patternToRegExp(pattern) {
    const segs = pattern.split("/").map((s) => (s === "**" ? GLOBSTAR : s));
    let out = "^";

    for (let i = 0; i < segs.length; i++) {
        const seg = segs[i];

        if (seg === GLOBSTAR) {
            out += "(?:.*/)?";
            continue;
        }

        if (i > 0 && segs[i - 1] !== GLOBSTAR) {
            out += "/";
        }

        out += seg.replace(/[.+^${}()|[\]\\]/g, "\\$&").replace(/\*/g, "[^/]*").replace(/\?/g, ".");
    }

    return new RegExp(out + "$");
}

/**
 * @param {string} base
 * @param {string} pattern
 * @returns {string[]}
 */
export function expandGlob(base, pattern) {
    if (!existsSync(base)) {
        return [];
    }

    if (!/[*?[]/.test(pattern)) {
        const file = resolve(base, pattern);
        return existsSync(file) && statSync(file).isFile() ? [file] : [];
    }

    const re = patternToRegExp(pattern);
    const out = [];

    const walk = (dir) => {
        for (const name of readdirSync(dir)) {
            const path = resolve(dir, name);
            const stat = statSync(path);

            if (stat.isDirectory()) {
                walk(path);
                continue;
            }
            if (!stat.isFile()) {
                continue;
            }
            if (re.test(relative(base, path))) {
                out.push(path);
            }
        }
    };

    walk(base);

    return out.sort();
}

/**
 * @param {string} cssEntry 插件的 CSS 入口（绝对路径）
 * @returns {string[]}
 */
export function sourceFiles(cssEntry) {
    if (!existsSync(cssEntry)) {
        return [];
    }

    const text = readFileSync(cssEntry, "utf-8");
    const files = [];

    for (const m of text.matchAll(/@source\s+"([^"]+)"/g)) {
        const { base, pattern } = splitSourceGlob(cssEntry, m[1]);
        files.push(...expandGlob(base, pattern));
    }

    return [...new Set(files)].sort();
}

/**
 * ⚠️ 哈希的路径必须取「相对插件根」的 —— 取绝对路径的话，同一插件从不同构建根编出来的指纹会不一样 → 守门脚本误报「源码变了」
 * @param {string} cssEntry 插件的 CSS 入口（绝对路径）
 * @returns {string}
 */
export function sourceHash(cssEntry) {
    const hash = createHash("sha256");
    const pluginRoot = resolve(dirname(cssEntry), "..", "..");

    for (const file of sourceFiles(cssEntry)) {
        hash.update(relative(pluginRoot, file));
        hash.update(readFileSync(file));
    }

    return hash.digest("hex").slice(0, 8);
}
