#!/usr/bin/env node
/*!
 * build/check-asset-names.mjs —— 产物文件名体检（框架 + 插件）
 * ⚠️ 入库产物的文件名必须与「当前开关」一致，否则 @vite 生成的 URL 与实际文件对不上 → 页面 404 / 白屏
 */

import { execFileSync } from "node:child_process";
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";

/** 框架仓根目录（脚本落在 build/ → 往上一级正好是仓根） */
const ROOT = resolve(dirname(resolve(process.argv[1] ?? fileURLToPath(import.meta.url))), "..");

const DEFAULT_BUILD_DIR = "public/static/build";

/** 插件产物约定：`<插件>/public/<area>/css/app.css` —— 只有这一个文件名 */
const ADDON_CSS_NAME = "app.css";

/** 产物文件名里的 hash 段：固定 8 位 + 贪婪前缀 → 只拆最后一段，preline-5.0.0.min.js 这种真名不会误判 */
const HASHED_NAME = /^(.+)-([A-Za-z0-9_-]{8})(\.[^.]+)$/;

const argv = process.argv.slice(2);
const arg = (name) => {
    const hit = argv.find((a) => a.startsWith(`--${name}=`));
    return hit ? hit.slice(name.length + 3) : null;
};

const BUILD_DIR = arg("build") || DEFAULT_BUILD_DIR;
const SKIP_ADDONS = argv.includes("--no-addons");

/**
 * 当前开关（与 vite.config.js 同一套读法：命令行环境变量 → .env → 默认值）。⚠️ 两处读法必须一致 —— 不一致时编译出来的产物与体检的期望对不上。
 * @returns {{fixed: boolean, value: string, from: string}}
 */
function currentSwitch() {
    if (process.env.VITE_FIXED_ASSET_NAMES !== undefined) {
        const v = process.env.VITE_FIXED_ASSET_NAMES;

        return {
            fixed: /^(1|true|yes|on)$/i.test(v),
            value: v,
            from: "命令行环境变量",
        };
    }

    const p = join(ROOT, ".env");

    if (existsSync(p)) {
        const m = readFileSync(p, "utf8").match(/^\s*VITE_FIXED_ASSET_NAMES\s*=\s*(.*)$/m);

        if (m) {
            const v = m[1].trim().replace(/^["']|["']$/g, "");

            return { fixed: /^(1|true|yes|on)$/i.test(v), value: v, from: ".env" };
        }
    }

    // 默认 = 带内容 hash（与 .env.example 一致）
    return { fixed: false, value: "(未设置)", from: "默认值" };
}

/** 绝对路径 → 仓库根的相对路径（统一用 `/` 分隔，跨平台可比对） */
const rel = (abs) => {
    const r = relative(ROOT, abs).split(/[\\/]/).join("/");

    // 在仓库根之外（排查时用 --build=/tmp/xxx）→ 直接给绝对路径，别给一串 ../../
    return r.startsWith("..") ? abs : r;
};

/** 递归列目录下的全部文件（返回仓库根相对路径）。⚠️ 软链的 isDirectory() 恒 false（readdir 给的是 lstat 语义）→ 必须用 statSync 跟随软链判断 */
function listFiles(dir) {
    const out = [];

    let entries;

    try {
        entries = readdirSync(dir);
    } catch {
        return out;
    }

    for (const name of entries.sort()) {
        const full = join(dir, name);

        let st;

        try {
            st = statSync(full); 
        } catch {
            continue;
        }

        if (st.isDirectory()) {
            out.push(...listFiles(full));
        } else {
            out.push(rel(full));
        }
    }

    return out;
}

/** git HEAD 里入库的文件（相对仓库根）—— 入库产物的「事实来源」 */
function gitTrackedFiles(pathspec) {
    try {
        const out = execFileSync("git", ["ls-tree", "-r", "--name-only", "HEAD", "--", pathspec], {
            cwd: ROOT,
            encoding: "utf8",
            stdio: ["ignore", "pipe", "ignore"],
        });

        return out
            .split("\n")
            .map((s) => s.trim())
            .filter(Boolean);
    } catch {
        return null; // 不是 git 仓 / 没有 HEAD → 跳过对比
    }
}

function isHashedName(name) {
    return HASHED_NAME.test(name);
}

// ① + ② 框架产物
function checkBuild() {
    const abs = resolve(ROOT, BUILD_DIR);

    if (!existsSync(abs)) {
        console.error(`[check-asset-names] ❌ 产物目录不存在：${rel(abs)} —— 先跑 \`npm run build\``);
        return { errors: 1 };
    }

    const files = listFiles(abs);

    if (!files.length) {
        console.error(`[check-asset-names] ❌ 产物目录是空的：${rel(abs)}`);
        return { errors: 1 };
    }

    let errors = 0;

    // ① 产物与「当前开关」的模式是否一致
    const sw = currentSwitch();

    // ⚠️ 全部产物都受约束；manifest.json 是清单不带 hash → 排除
    const artifacts = files.filter((f) => !f.endsWith("/manifest.json"));
    const hashed = artifacts.filter((f) => isHashedName(f.slice(f.lastIndexOf("/") + 1)));
    const plain = artifacts.filter((f) => !isHashedName(f.slice(f.lastIndexOf("/") + 1)));

    console.log(
        `[check-asset-names] 产物文件名模式：${sw.fixed ? "固定名" : "带内容 hash"}` +
            `（开关 VITE_FIXED_ASSET_NAMES=${sw.value}，来源：${sw.from}）`
    );

    if (sw.fixed && hashed.length) {
        errors++;
        console.error("\n[check-asset-names] ❌ 开关是「固定名」，但产物里带了内容 hash：");
        hashed.forEach((f) => console.error(`    ${f}`));
        console.error(
            "    原因：编译时带了 VITE_FIXED_ASSET_NAMES=0（或 .env 写的是 0），" +
                "但体检读到的是「固定名」。\n" +
                "    修法：让两边一致 —— `.env` 与命令行用同一个值，然后重新 `npm run build`。\n"
        );
    }

    if (!sw.fixed && plain.length) {
        errors++;
        console.error("\n[check-asset-names] ❌ 开关是「带内容 hash」，但产物是固定名：");
        plain.forEach((f) => console.error(`    ${f}`));
        console.error(
            "    原因：编译时带了 VITE_FIXED_ASSET_NAMES=1（或 .env 写的是 1），" +
                "但体检读到的是「带 hash」。\n" +
                "    修法：让两边一致 —— `.env` 与命令行用同一个值，然后重新 `npm run build`。\n"
        );
    }

    // ② 与入库产物对比 → 文件名集合不一致 = 产物待提交
    const tracked = gitTrackedFiles(BUILD_DIR);

    if (tracked && tracked.length) {
        const now = new Set(files);
        const before = new Set(tracked);

        const added = files.filter((f) => !before.has(f));
        const removed = tracked.filter((f) => !now.has(f));

        if (added.length || removed.length) {
            console.log("\n[check-asset-names] ℹ️  产物文件名与入库（git HEAD）不一致 —— 产物有更新，待提交：");

            if (added.length) {
                console.log("    新增：");
                added.forEach((f) => console.log(`      + ${f}`));
            }

            if (removed.length) {
                console.log("    消失：");
                removed.forEach((f) => console.log(`      - ${f}`));
            }

            console.log("    （正常现象：内容变了但文件名固定 → 只有内容差异时这里不会出现差异）\n");
        }
    }

    return { errors };
}

// ③ 插件产物
/**
 * 插件侧产物约定（跟框架同一个开关）：=0 → app-<hash>.css + 同目录一份 manifest.json；=1 → app.css。
 * ⚠️ 声明了 styles 的插件必须有产物 → 缺了 = 插件样式静默失效
 */
function checkAddons() {
    const addonsDir = join(ROOT, "addons");

    if (!existsSync(addonsDir)) {
        return { errors: 0 };
    }

    const sw = currentSwitch();
    let errors = 0;

    for (const name of readdirSync(addonsDir).sort()) {
        const addonDir = join(addonsDir, name);
        const publicDir = join(addonDir, "public");

        if (!existsSync(publicDir)) {
            continue;
        }

        // 声明了 styles 的插件 → 逐个 area 查产物
        const declaredAreas = declaredStyleAreas(addonDir);

        for (const area of declaredAreas) {
            const cssDir = join(publicDir, area, "css");

            if (!existsSync(cssDir)) {
                errors++;
                console.error(
                    `\n[check-asset-names] ❌ 插件声明了 styles.${area}，但没有产物：` +
                        `\n    ${rel(join(cssDir, "app.css"))}` +
                        "\n    修法：跑 `npm run build:addons`（或 `npm run build:addon <插件名>`）。\n"
                );

                continue;
            }

            const artifacts = readdirSync(cssDir).filter((f) => /^app.*\.css$/.test(f));

            if (!artifacts.length) {
                errors++;
                console.error(
                    `\n[check-asset-names] ❌ 插件声明了 styles.${area}，但没有产物：` +
                        `\n    ${rel(cssDir)}` +
                        "\n    修法：跑 `npm run build:addons`（或 `npm run build:addon <插件名>`）。\n"
                );

                continue;
            }

            // 产物名必须与当前开关一致
            const hashed = artifacts.filter((f) => isHashedName(f));

            if (sw.fixed && hashed.length) {
                errors++;
                console.error(
                    `\n[check-asset-names] ❌ 开关是「固定名」，但插件产物带了内容 hash：` +
                        `\n    ${rel(join(cssDir, hashed[0]))}` +
                        "\n    修法：让 `.env` 与命令行一致，然后重新 `npm run build:addons`。\n"
                );
            }

            if (!sw.fixed && artifacts.length > 1) {
                errors++;
                console.error(
                    `\n[check-asset-names] ❌ 开关是「带内容 hash」，但插件产物目录里躺着多个：` +
                        `\n    ${artifacts.map((f) => rel(join(cssDir, f))).join("\n    ")}` +
                        "\n    原因：上一轮的旧产物没清掉（构建器会清，但手改/中断会漏）。" +
                        "\n    修法：删掉多余的，只留最新那个；或重跑 `npm run build:addons`。\n"
                );
            }
        }
    }

    return { errors };
}

function declaredStyleAreas(addonDir) {
    const manifest = join(addonDir, "addon.json");

    if (!existsSync(manifest)) {
        return [];
    }

    try {
        const data = JSON.parse(readFileSync(manifest, "utf8"));

        return Object.keys(data.styles || {});
    } catch {
        return [];
    }
}

const buildResult = checkBuild();
const addonResult = SKIP_ADDONS ? { errors: 0 } : checkAddons();
const errors = buildResult.errors + addonResult.errors;

if (errors) {
    console.error(`[check-asset-names] ❌ 产物文件名体检未通过（${errors} 项）—— 详见上面的原因。\n`);
    process.exit(1);
}

console.log(
    "[check-asset-names] ✅ 产物文件名体检通过" +
        `（与当前开关一致：${currentSwitch().fixed ? "固定名" : "带内容 hash"}）`
);
