/*!
 * build/addon-css/build.mjs —— 插件级 Tailwind 构建器：用框架的 node_modules（tailwindcss + vite，插件不必自带任何依赖）把每个插件声明的 CSS 入口（addon.json 的 styles 段）编译成独立产物，落到 addons/<name>/public/<area>/css/。
 * 用法：node build/addon-css/build.mjs --all | <插件名> [--watch]；⚠️ 改框架 token（resources/css/theme/*.css）后必须重编全部插件 —— @reference 是编译期取值，token 变了插件产物不会自动跟着变。
 */

import { build } from "vite";
import tailwindcss from "@tailwindcss/vite";
import { Scanner } from "@tailwindcss/oxide";
import { sourceHash, splitSourceGlob as splitSourceGlobImpl } from "./source-hash.mjs";
import { createHash } from "node:crypto";
import {
    copyFileSync,
    existsSync,
    mkdirSync,
    readFileSync,
    readdirSync,
    renameSync,
    rmSync,
    statSync,
    writeFileSync,
} from "node:fs";
import { basename, dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";

/** 框架仓根目录 —— process.argv[1] = 被执行的脚本的**逻辑路径** → 从它往上两级 = 仓根（脚本落在 build/addon-css/，两级上溯正好回仓根） */
const ROOT = resolve(dirname(resolve(process.argv[1] ?? fileURLToPath(import.meta.url))), "../..");
const ADDONS_DIR = join(ROOT, "addons");

/**
 * ★ 产物文件名开关 —— 与框架的 vite.config.js 同一套读法、同一个默认值（=0 默认带内容 hash / =1 固定名；读法：命令行环境变量 → 根 .env → 默认 0）；⚠️ 两边必须与框架一致 —— 框架产物与插件产物的命名模式要一起切，否则插件 CSS 的破缓存口径与框架对不上。
 */
const FIXED_ASSET_NAMES = (() => {
    if (process.env.VITE_FIXED_ASSET_NAMES !== undefined) {
        return /^(1|true|yes|on)$/i.test(process.env.VITE_FIXED_ASSET_NAMES);
    }

    try {
        const m = readFileSync(join(ROOT, ".env"), "utf8").match(/^\s*VITE_FIXED_ASSET_NAMES\s*=\s*(.*)$/m);

        if (m) {
            return /^(1|true|yes|on)$/i.test(m[1].trim().replace(/^["']|["']$/g, ""));
        }
    } catch {
        // 没有 .env → 走默认值
    }

    return false; // 默认 = 带内容 hash（与 .env.example 一致）
})();

// ── 参数 ────────────────────────────────────────────────────
const argv = process.argv.slice(2);
const watch = argv.includes("--watch");
const names = argv.filter((a) => !a.startsWith("--"));

// ── 扫描插件声明的 styles ───────────────────────────────────
/**
 * ⚠️ 多仓拆分后插件目录是软链，而 readdirSync(..., {withFileTypes:true}) 给的是 lstat 语义 → 软链的 isDirectory() 恒 false → 插件被整个跳过 → 产物缺失 → 样式静默失效；这里改用 statSync（跟随软链）判断。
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

/**
 * @typedef {{ name: string, area: string, input: string, outDir: string }} StyleEntry
 * @returns {StyleEntry[]}
 */
function collectEntries() {
    /** @type {StyleEntry[]} */
    const out = [];

    for (const dir of readdirSync(ADDONS_DIR, { withFileTypes: true })) {
        const name = dir.name;

        if (!isDirectory(name)) continue;

        const manifestPath = join(ADDONS_DIR, name, "addon.json");
        if (!existsSync(manifestPath)) continue;

        let manifest;
        try {
            manifest = JSON.parse(readFileSync(manifestPath, "utf-8"));
        } catch (e) {
            console.error(`[addon-css] ${name}/addon.json 解析失败：${e.message}`);
            continue;
        }

        const styles = manifest.styles;
        if (!styles || typeof styles !== "object") continue;

        for (const [area, rel] of Object.entries(styles)) {
            if (!rel) continue;
            const input = join(ADDONS_DIR, name, rel);
            if (!existsSync(input)) {
                console.error(`[addon-css] ${name} 的 ${area} 入口不存在：${rel}`);
                continue;
            }
            out.push({
                name,
                area,
                input,
                // 产物：addons/<name>/public/<area>/css/app.css
                outDir: join(ADDONS_DIR, name, "public", area),
            });
        }
    }

    return out;
}

// ── 编译一个入口 ───────────────────────────────────────────
/**
 * 把插件 CSS 里的「框架设计 token」@reference 改写成**绝对路径** —— 多仓拆分后 addons/<name> 是软链，Tailwind 解析 @reference 用的是真实路径 → 4 层上跳指空 → 编译直接失败；改成绝对路径后布局怎么变都指得准，插件侧的约定一行不用改。
 * ⚠️ 只改「框架 token」这一类引用；插件自己仓内的相对引用（@source 等）保持原样 —— 它们的 base 是插件自己的 CSS 文件目录，与软链无关。
 */
function rewriteFrameworkThemeRef(area) {
    const themeFile = join(ROOT, "resources/css/theme", `${area}.css`);

    return {
        name: "addon-css:rewrite-framework-theme-ref",
        // ⚠️ 必须 pre —— vite:css（跑 postcss）在 normal 段，要赶在它把 @reference 交给 Tailwind 之前改掉
        enforce: "pre",
        transform(code, id) {
            if (!id.endsWith(".css") || !code.includes("@reference")) return null;

            const out = code.replace(
                /@reference\s+(["'])([^"']*resources\/css\/theme\/[\w-]+\.css)\1/g,
                (full, q) => `@reference ${q}${themeFile}${q}`
            );

            return out === code ? null : { code: out, map: null };
        },
    };
}

/**
 * @param {StyleEntry} entry
 */
async function compileOne(entry) {
    const rel = relative(ROOT, entry.input);

    // 编译前清掉上一轮的产物（带 hash 模式下文件名每次都变 → 旧产物会堆积）
    cleanOldArtifacts(entry);

    await build({
        // 不读根 vite.config.js —— 那是框架的入口表，插件编译要的是**独立**的一次构建
        configFile: false,
        root: ROOT,
        logLevel: "warn",
        plugins: [rewriteFrameworkThemeRef(entry.area), tailwindcss()],
        // ⚠️ 必须 false —— vite 默认把 public/ 整份拷进 outDir（插件 outDir 是 addons/<n>/public/<area>/ → 路径一层套一层 ENAMETOOLONG）
        publicDir: false,
        build: {
            outDir: entry.outDir,
            // ⚠️ 必须 false —— 这个目录是插件的 public/，里面有手写 css / js / 图片，清空会把它们全删了
            emptyOutDir: false,
            cssMinify: true,
            sourcemap: false,
            write: true,
            rollupOptions: {
                input: { "css/app": entry.input },
                output: {
                    // ★ 产物文件名跟框架**同一个开关**（=0 默认带内容 hash → 路径变即内容变；=1 固定名 → 破缓存靠 ?v=<AddonAssetVersion>，见 App\Common\Support\Asset\AddonAssetVersion）
                    assetFileNames: FIXED_ASSET_NAMES ? "[name][extname]" : "[name]-[hash][extname]",
                    entryFileNames: "[name].js",
                },
            },
        },
    });

    const artifact = findArtifact(entry);

    if (!artifact) {
        console.error(`[addon-css] ${entry.name}/${entry.area} 没编出产物`);
        return;
    }

    dedupeAgainstFramework(artifact, entry.area);

    // ⚠️ 必须**去重之后**再定名 —— 见 renameArtifactToContentHash()
    const finalArtifact = renameArtifactToContentHash(artifact);

    writeArtifactManifest(entry, finalArtifact);
    syncToPublic(entry, finalArtifact);

    const size = existsSync(finalArtifact) ? readFileSync(finalArtifact).length : 0;
    console.log(
        `[addon-css] ${entry.name}/${entry.area}  ${rel}  →  ` +
            `${relative(ROOT, finalArtifact)}  (${(size / 1024).toFixed(1)} KB)`
    );
}

/** 编译**前**清掉上一轮的产物（带 hash 模式下文件名每次都变 → 旧产物堆积在插件目录里，emptyOutDir: false 不能清）；只删 css/app*.css —— 那是产物，同目录的手写 css 不动 */
function cleanOldArtifacts(entry) {
    const cssDir = join(entry.outDir, "css");

    if (!existsSync(cssDir)) {
        return;
    }

    for (const f of readdirSync(cssDir)) {
        if (!/^app.*\.css$/.test(f)) {
            continue;
        }

        try {
            rmSync(join(cssDir, f), { force: true });
        } catch {
            // 删不掉 → 下面的 findArtifact 仍会挑最新的那个
        }
    }
}

/** 找出本次编出来的产物文件（固定名 css/app.css / 带 hash css/app-<hash>.css）；⚠️ 编译前已清过旧产物 → 这里最多只剩一个 app*.css */
function findArtifact(entry) {
    const cssDir = join(entry.outDir, "css");

    if (!existsSync(cssDir)) {
        return null;
    }

    const files = readdirSync(cssDir)
        .filter((f) => /^app.*\.css$/.test(f))
        .sort();

    if (!files.length) {
        return null;
    }

    // 带 hash 的优先（`app-<hash>.css` 排在 `app.css` 后面 → 取最后一个）
    return join(cssDir, files[files.length - 1]);
}

/**
 * 写产物清单 css/manifest.json（真实文件名 + 框架产物指纹）—— 带 hash 模式下真实文件名编译期才知道，运行时靠清单解析；固定名模式也写一份 → 运行时只有一条解析路径。
 * ⚠️ 插件产物里有一部分 utility 借自框架产物（去重时剔掉了）→ 框架产物一改那些类可能两边都没有 → 页面静默走样 ⇒ 记下编它时那份框架产物的内容指纹，守门脚本能看出「插件产物过期了」。
 */
function writeArtifactManifest(entry, artifact) {
    const file = basename(artifact);
    const manifestPath = join(entry.outDir, "css/manifest.json");

    const frameworkFile = resolveFrameworkCss(entry.area);
    const framework = frameworkFile && existsSync(frameworkFile) ? contentHash(frameworkFile) : "";
    const source = sourceHash(entry.input);

    try {
        writeFileSync(
            manifestPath,
            JSON.stringify({ "app.css": file, framework: framework, source: source }, null, 2) + "\n"
        );
    } catch (e) {
        console.warn(`[addon-css] ${entry.name}/${entry.area} 写 manifest 失败：${e.message}`);
    }
}

/**
 * 文件内容指纹（sha256 前 8 位 hex —— 与产物命名同一套口径）。
 *
 * @param {string} path
 * @returns {string}
 */
function contentHash(path) {
    return createHash("sha256").update(readFileSync(path)).digest("hex").slice(0, 8);
}

/**
 * 把产物改名成「**最终内容**的 hash」—— Rollup 给的名字带的是去重前内容的 hash，而 dedupeAgainstFramework() 在之后改写了文件内容 → 文件名与内容对不上 → 框架 CSS 一变就「路径不变、内容变了」，破缓存保证失效。
 * ⚠️ 固定名模式（VITE_FIXED_ASSET_NAMES=1）不改名（名字固定，靠 ?v= 破缓存）；hash 规则：sha256 前 8 位 hex（落在 [A-Za-z0-9_-] 内，与框架产物的命名规则兼容）。
 */
function renameArtifactToContentHash(artifact) {
    if (FIXED_ASSET_NAMES) {
        return artifact;
    }

    const hash = createHash("sha256").update(readFileSync(artifact)).digest("hex").slice(0, 8);
    const target = join(dirname(artifact), `app-${hash}.css`);

    if (target === artifact) {
        return artifact;
    }

    try {
        rmSync(target, { force: true }); // 上一轮同名残留
        renameSync(artifact, target);
    } catch (e) {
        console.warn(`[addon-css] 产物改名失败（保留原名）：${e.message}`);

        return artifact;
    }

    return target;
}

/**
 * 解析框架产物 CSS 的**真实路径**（public/static/build/entry/<area>.css）—— ⚠️ 框架 CSS 的文件名带内容 hash → 真实文件名只有编译期才知道，不能写死，必须从 manifest 解析；三级解析：manifest → entry/<area>-<hash>.css glob → entry/<area>.css。
 * @param {string} area  admin | web
 * @returns {string|null} 绝对路径；找不到返 null
 */
function resolveFrameworkCss(area) {
    const buildDir = join(ROOT, "public/static/build");

    // ① manifest（权威来源）
    const manifestPath = join(buildDir, "manifest.json");

    if (existsSync(manifestPath)) {
        try {
            const manifest = JSON.parse(readFileSync(manifestPath, "utf-8"));
            const file = manifest?.[`resources/css/${area}.css`]?.file;

            if (typeof file === "string" && file !== "") {
                const p = join(buildDir, file);

                if (existsSync(p)) {
                    return p;
                }
            }
        } catch (e) {
            console.warn(`[addon-css] 读 manifest 失败：${e.message}`);
        }
    }

    const entryDir = join(buildDir, "entry");

    if (!existsSync(entryDir)) {
        return null;
    }

    // ② glob 兜底（带 hash 但清单缺失）
    const re = new RegExp(`^${area}-[A-Za-z0-9_-]{8}\\.css$`);
    const hits = readdirSync(entryDir).filter((n) => re.test(n));

    if (hits.length) {
        hits.sort((a, b) => statSync(join(entryDir, b)).mtimeMs - statSync(join(entryDir, a)).mtimeMs);

        return join(entryDir, hits[0]);
    }

    // ③ 固定名
    const fixed = join(entryDir, `${area}.css`);

    return existsSync(fixed) ? fixed : null;
}

/**
 * 剔除插件产物里「框架产物已经有」的 utility 类 —— Tailwind 的 utility 类名是全局共享命名空间，拆成「框架一个产物 + 插件多个产物」后同名类跨产物竞争：跨产物时后加载的样式表整体靠后 → 插件的 plain 类压过框架的 variant 类 → 框架的响应式元素被永久隐藏。
 * ⚠️ 判据是「框架**源码**还在用」，不是「框架**产物**里有」（框架产物只是编译快照，类可能随页面改动消失 → 两边都没有 → 页面静默走样）⇒ 判据换成 frameworkOwnedClasses()；⚠️ 框架自己的组件类从来不是 Tailwind utility → 不在源码候选里 → 插件自己写的同名规则不再被剔掉。
 */
function dedupeAgainstFramework(artifact, area) {
    const framework = resolveFrameworkCss(area);
    if (!framework || !existsSync(artifact)) {
        return;
    }

    const known = frameworkOwnedClasses(area);

    let css = readFileSync(artifact, "utf-8");

    // ① 剥掉 base / theme 层（preflight 与 :root 主题变量由框架提供）
    const stripped = stripLayers(css, ["base", "theme"]);
    css = stripped.css;

    // ② 「选择器里的类全部已由框架提供」的规则 → **降权保留**（不删）
    const deduped = downgradeFrameworkOwnedRules(css, known);
    css = deduped.css;

    if (deduped.downgraded > 0 || stripped.count > 0) {
        writeFileSync(artifact, css);
        if (stripped.count > 0) {
            console.log(`[addon-css]   剥掉 base/theme 层 ${stripped.count} 块（preflight 与主题变量由框架提供）`);
        }
        if (deduped.downgraded > 0) {
            console.log(
                `[addon-css]   与框架重名的 utility ${deduped.downgraded} 条 → **降权保留**（:where 特指度 0，由框架那份生效；插件自带副本 → 不必与框架同步重编）`
            );
        }
    }
}

/**
 * 框架「真正依赖」的类名集合 —— = 框架产物里的类 ∩ 框架源码（@source 白名单 + safelist）里的候选；⚠️ 判据只用「框架产物里有」是不够的：框架产物是编译快照，框架改了页面 → 类从产物里消失 → 两边都没有 → 静默走样。
 * @param {string} area admin | web
 * @returns {Set<string>} 类名（**未转义**形态）
 */
function frameworkOwnedClasses(area) {
    const framework = resolveFrameworkCss(area);
    if (!framework || !existsSync(framework)) {
        return new Set();
    }

    const cssClasses = new Set();
    for (const m of readFileSync(framework, "utf-8").matchAll(/(?<![\w.-])\.((?:[\w-]|\\[^\s])+)/g)) {
        cssClasses.add(m[1].replace(/\\/g, ""));
    }

    const candidates = frameworkSourceCandidates(area);
    if (candidates === null) {
        // 扫不动 → 退回旧判据（「框架产物里有」就算框架已有）
        return cssClasses;
    }

    const owned = new Set();
    for (const c of cssClasses) {
        if (candidates.has(c)) {
            owned.add(c);
        }
    }

    return owned;
}

/**
 * 框架源码里出现的候选类名（用 Tailwind 自己的扫描器 → 与编译口径一致）—— 扫的是框架 resources/css/<area>.css 里的 @source 白名单 + @source inline(...) safelist；⚠️ safelist 是动态类的手维护白名单（框架 + 插件共享）→ 必须算进来源，否则动态类会被判成「框架不用了」→ 跨产物同名。
 * @param {string} area admin | web
 * @returns {Set<string>|null} null = 扫不动（调用方退回旧判据）
 */
function frameworkSourceCandidates(area) {
    const entry = join(ROOT, "resources/css", `${area}.css`);

    if (!existsSync(entry)) {
        return null;
    }

    const text = readFileSync(entry, "utf-8");
    const sources = [];

    for (const m of text.matchAll(/@source\s+"([^"]+)"/g)) {
        const { base, pattern } = splitSourceGlob(entry, m[1]);
        if (pattern) {
            sources.push({ base: base, pattern: pattern, negated: false });
        }
    }

    const candidates = new Set();

    try {
        for (const c of new Scanner({ sources: sources }).scan()) {
            candidates.add(c);
        }
    } catch (e) {
        console.warn(`[addon-css] 扫框架 ${area} 源码失败：${e.message} → 去重判据退回旧口径`);
        return null;
    }

    // `@source inline("...")` —— 动态类手维护白名单（框架 + 插件共享）
    for (const m of text.matchAll(/@source\s+inline\("([^"]*)"\)/g)) {
        for (const t of m[1].split(/\s+/)) {
            if (t) {
                candidates.add(t);
            }
        }
    }

    return candidates;
}

/** 把 `@source "相对路径"` 拆成扫描器要的 {base, pattern} —— ⚠️ 单文件（无通配）也要扫，漏掉它 → 框架候选集少一大截 → 误判「框架不用这个类」；实现见同目录 source-hash.mjs（守门脚本也要用同一份） */
const splitSourceGlob = splitSourceGlobImpl;

/**
 * 剥掉指定的 `@layer <name> { … }` 块（按花括号**递归**配对，不靠正则猜）。
 */
function stripLayers(css, names) {
    let count = 0;
    let out = "";
    let i = 0;
    const want = new Set(names);

    while (i < css.length) {
        const at = css.indexOf("@layer", i);
        if (at < 0) {
            out += css.slice(i);
            break;
        }
        const m = /^@layer\s+([a-z0-9_-]+)\s*\{/.exec(css.slice(at));
        if (!m) {
            out += css.slice(i, at + 6);
            i = at + 6;
            continue;
        }
        const braceStart = at + m[0].length - 1;
        const end = matchBrace(css, braceStart);
        if (want.has(m[1])) {
            count++;
            out += css.slice(i, at);
            i = end + 1;
            continue;
        }
        out += css.slice(i, at + m[0].length);
        i = at + m[0].length;
    }

    return { css: out, count };
}

/**
 * 找到与 `{`（位置 start）配对的 `}` 的下标。
 */
function matchBrace(css, start) {
    let depth = 0;
    for (let i = start; i < css.length; i++) {
        if (css[i] === "{") depth++;
        else if (css[i] === "}") {
            depth--;
            if (depth === 0) return i;
        }
    }
    return css.length - 1;
}

/**
 * 把「选择器里所有 class 都已由框架提供」的规则**降权保留**（而不是删掉）—— 删掉 → 插件从此借用框架那份 → 框架以后不再提供这个类 → 两边都没有 → 页面静默走样；降权（把类名包进 :where() → 特指度 0）→ 框架的规则永远赢 → 插件产物自足。
 * ⚠️ 必须按完整规则处理，不能从「点+类名」中间开始匹配：Tailwind 的嵌套选择器从中间匹配会把外壳一起吞掉 → CSS 结构撕裂 → 浏览器解析中断 → 后面的规则全丢。
 */
function downgradeFrameworkOwnedRules(css, known) {
    let downgraded = 0;

    /** ⚠️ 递归处理 @layer / @media / @supports 这类嵌套块：不进去的话整块被原样输出，里面的规则一个都查不到（第一次实现不递归 → 后台导航永久隐藏） */
    const process = (src) => {
        let out = "";
        let i = 0;

        while (i < src.length) {
            const brace = src.indexOf("{", i);
            if (brace < 0) {
                out += src.slice(i);
                break;
            }

            const prelude = src.slice(i, brace);
            const end = matchBrace(src, brace);
            const body = src.slice(brace + 1, end);
            const trimmed = prelude.trim();

            if (trimmed.startsWith("@")) {
                // 嵌套块 → 递归进去
                out += prelude + "{" + process(body) + "}";
            } else {
                // 叶子规则 → 判断选择器里的类是否全部已由框架提供
                // ⚠️ 类名统一成**未转义**形态 → 与 known 同一口径
                const classes = [...trimmed.matchAll(/\.((?:[\w-]|\\[^\s])+)/g)].map((x) =>
                    x[1].replace(/\\/g, "")
                );
                if (classes.length > 0 && classes.every((c) => known.has(c))) {
                    downgraded++;
                    out += downgradeSelector(prelude) + "{" + body + "}";
                } else {
                    out += prelude + "{" + body + "}";
                }
            }

            i = end + 1;
        }

        return out;
    };

    return { css: process(css), downgraded };
}

/**
 * 把选择器里的类名**包进 `:where()`** → 特指度降到 0；⚠️ 只对「整条规则的类都已被框架提供」的规则用 —— 这类规则是框架那条的同值副本，降权后由框架那条生效；混了插件自己独有的类的规则不动（降权会削弱它本来的优先级）。
 * @param {string} selector 选择器文本（可含逗号分隔的多个）
 * @returns {string}
 */
function downgradeSelector(selector) {
    return selector.replace(/\.((?:[\w-]|\\[^\s])+)/g, (m, cls) => `:where(.${cls})`);
}

/**
 * 把产物同步到 public/addons/<name>/<area>/css/<真实文件名>（页面真正加载的路径）—— dev 是软链（同一文件，跳过）；prod 是物理副本，而 addon:link 默认不覆盖已存在文件 → 只改插件 CSS 时光跑 publish 更新不了（页面继续吃旧 CSS，静默失效）→ 编译完直接同步。
 * ⚠️ 产物名带 hash 时旧的那份也要删 —— 否则目录里躺着上一轮与本轮的两份，运行时挑错。
 */
function syncToPublic(entry, artifact) {
    const targetDir = join(ROOT, "public/addons", entry.name, entry.area, "css");
    const file = basename(artifact);
    const target = join(targetDir, file);

    // 软链形态：源与目标是同一个文件
    try {
        if (existsSync(target) && statSync(target).ino === statSync(artifact).ino) {
            return;
        }
    } catch {
        // stat 失败 → 继续走复制
    }

    try {
        if (!existsSync(join(ROOT, "public/addons", entry.name))) {
            return; // 该插件还没 publish 过 → 页面本来就拿不到它的资源
        }
        mkdirSync(targetDir, { recursive: true });

        // 清掉上一轮的产物（文件名每次都变 → 旧的会堆积，且运行时可能挑错）
        for (const f of readdirSync(targetDir)) {
            if (/^app.*\.css$/.test(f) && f !== file) {
                rmSync(join(targetDir, f), { force: true });
            }
        }

        copyFileSync(artifact, target);

        // 清单也一起同步（运行时靠它解析真实文件名）
        const srcManifest = join(entry.outDir, "css/manifest.json");

        if (existsSync(srcManifest)) {
            copyFileSync(srcManifest, join(targetDir, "manifest.json"));
        }
    } catch (e) {
        console.warn(`[addon-css] ${entry.name}/${entry.area} 同步到 public/ 失败：${e.message}`);
    }
}

// ── 主流程 ──────────────────────────────────────────────────
const entries = collectEntries().filter((e) => names.length === 0 || names.includes(e.name));

if (entries.length === 0) {
    if (names.length) {
        console.error(`[addon-css] 没有匹配的插件：${names.join(", ")}`);
    } else {
        console.log('[addon-css] 没有插件声明 styles 段（addon.json 的 "styles"）');
    }
    process.exit(0);
}

console.log(`[addon-css] 待编译 ${entries.length} 个入口（${watch ? "watch" : "build"}）`);

for (const entry of entries) {
    await compileOne(entry);
}

if (watch) {
    console.log("[addon-css] watch 模式：改动插件视图后重跑本命令（或用 npm run dev 里的 tailwind watch）");
}
