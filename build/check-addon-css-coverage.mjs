/*!
 * build/check-addon-css-coverage.mjs —— 插件 CSS 产物是否与源码同步的守门：source 指纹对不上 = 失败（重编），framework 指纹对不上 = 只警告
 * 框架产物过期不再致命 —— 2026-12-12 起构建器把同名 utility 降权保留（类名包进 :where() → 特指度 0 → 框架那份永远赢，值又相同）→ 插件产物自足，不必与框架同步重编
 */

import { createHash } from "node:crypto";
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { sourceHash } from "./addon-css/source-hash.mjs";

// 框架仓根目录 —— 本脚本落在 `build/` → 上溯一级
const ROOT = resolve(dirname(resolve(process.argv[1] ?? fileURLToPath(import.meta.url))), "..");
const ADDONS_DIR = join(ROOT, "addons");

/**
 * 框架产物 CSS 的真实路径（文件名带内容 hash → 只能从 manifest 解析）。
 * @param {string} area admin | web
 * @returns {string|null}
 */
function resolveFrameworkCss(area) {
    const buildDir = join(ROOT, "public/static/build");
    const manifestPath = join(buildDir, "manifest.json");

    if (existsSync(manifestPath)) {
        try {
            const manifest = JSON.parse(readFileSync(manifestPath, "utf-8"));
            const file = manifest?.[`resources/css/${area}.css`]?.file;

            if (typeof file === "string" && file !== "" && existsSync(join(buildDir, file))) {
                return join(buildDir, file);
            }
        } catch {
            // 清单读不动 → 走下面的兜底
        }
    }

    const entryDir = join(buildDir, "entry");
    if (!existsSync(entryDir)) {
        return null;
    }

    const hits = readdirSync(entryDir).filter((n) => new RegExp(`^${area}-[A-Za-z0-9_-]{8}\\.css$`).test(n));
    hits.sort((a, b) => statSync(join(entryDir, b)).mtimeMs - statSync(join(entryDir, a)).mtimeMs);

    return hits.length ? join(entryDir, hits[0]) : null;
}

/**
 * @param {string} path
 * @returns {string} sha256 前 8 位 hex
 */
function contentHash(path) {
    return createHash("sha256").update(readFileSync(path)).digest("hex").slice(0, 8);
}

/**
 * 跟随软链判断目录 —— 多仓拆分后插件目录是软链
 * @param {string} name
 * @returns {boolean}
 */
function isDirectory(name) {
    try {
        return statSync(join(ADDONS_DIR, name)).isDirectory();
    } catch {
        return false;
    }
}

const only = process.argv.slice(2).filter((a) => !a.startsWith("--"));
const problems = [];
const warnings = [];

for (const name of readdirSync(ADDONS_DIR)) {
    if (only.length && !only.includes(name)) {
        continue;
    }
    if (!isDirectory(name)) {
        continue;
    }

    const manifestPath = join(ADDONS_DIR, name, "addon.json");
    if (!existsSync(manifestPath)) {
        continue;
    }

    let manifest;
    try {
        manifest = JSON.parse(readFileSync(manifestPath, "utf-8"));
    } catch {
        continue;
    }

    for (const area of Object.keys(manifest.styles ?? {})) {
        const cssDir = join(ADDONS_DIR, name, "public", area, "css");
        const artifactManifest = join(cssDir, "manifest.json");

        if (!existsSync(artifactManifest)) {
            problems.push({ name, area, reason: "没有产物清单（没编过 / 产物被清掉了）" });
            continue;
        }

        let recorded = {};
        try {
            recorded = JSON.parse(readFileSync(artifactManifest, "utf-8"));
        } catch {
            // 清单坏了 → 当成没有指纹
        }

        // ① 相对自己的源码：对不上 = 改了视图 / JS 但没重编 → 新类不在产物里 → 静默不生效
        const entry = join(ADDONS_DIR, name, manifest.styles[area]);
        const currentSource = existsSync(entry) ? sourceHash(entry) : "";

        if (recorded.source === undefined) {
            warnings.push({ name, area, reason: "产物清单里没有 source 指纹（旧产物，重编一次后就能被守住）" });
        } else if (currentSource && recorded.source !== currentSource) {
            problems.push({
                name,
                area,
                reason: `产物相对**自己的源码**过期：它是跟源码 ${recorded.source} 编的，现在源码是 ${currentSource} → 新加的类不在产物里 → 静默不生效`,
            });
        }

        // ② 相对框架产物：对不上只是「不一致」—— 插件产物自足（重名类降权保留）→ 不致命
        const frameworkFile = resolveFrameworkCss(area);

        if (!frameworkFile) {
            warnings.push({ name, area, reason: "找不到框架产物 CSS（框架没编？）" });
            continue;
        }

        const currentFramework = contentHash(frameworkFile);

        if (recorded.framework === undefined) {
            warnings.push({ name, area, reason: "产物清单里没有 framework 指纹（旧产物）" });
        } else if (recorded.framework !== currentFramework) {
            warnings.push({
                name,
                area,
                reason: `框架产物比插件产物新（插件产物编于框架产物 ${recorded.framework}，现在是 ${currentFramework}）→ 不影响正确性（插件自带副本），重编可保持一致`,
            });
        }
    }
}

for (const w of warnings) {
    console.log(`⚠️  ${w.name}/${w.area}  ${w.reason}`);
}

if (problems.length === 0) {
    console.log(`[addon-css] 插件产物与源码同步 ✓（${only.length ? only.join(" ") : "全部插件"}）`);
    process.exit(0);
}

console.log("\n[addon-css] 插件产物相对**自己的源码**过期 —— 新加的类不在产物里 → 静默不生效：\n");
for (const p of problems) {
    console.log(`  ${p.name}/${p.area}  ${p.reason}`);
}

console.log("\n修法：重编插件产物（框架仓根目录）");
console.log(`  node build/addon-css/build.mjs ${[...new Set(problems.map((p) => p.name))].join(" ")}`);
console.log("⚠️ 产物落在**插件仓**的工作树里 → 验完记得一起提交。");

process.exit(1);
