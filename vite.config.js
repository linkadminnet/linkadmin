/*!
 * vite.config.js — linkadmin 资源编译入口（preline Vite 接管）
 * ⚠️ dist/ 是**纯构建期产物**（gitignore）→ 缺它时 prelineDistGuard 显式报错（否则 Tailwind 少扫一类 class → 样式静默不对）
 */

import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import { fixedAssetNamesPlugin } from './build/vite/fixed-asset-names.mjs';
import { securityGuard } from './vite-plugin-security-guard.js';

let _viteEnv = null;
const viteEnv = () => (_viteEnv ??= loadEnv('production', process.cwd(), 'VITE_'));

/**
 * ⚠️ 固定名模式下，**CDN 侧必须把 `assets/` 的 TTL 降到 3600**
 */
const FIXED_ASSET_NAMES = /^(1|true|yes|on)$/i.test(
    process.env.VITE_FIXED_ASSET_NAMES
    ?? viteEnv().VITE_FIXED_ASSET_NAMES
    ?? ''
);

/**
 * @returns {{value: string, from: string}}
 */
function assetNamesSwitchSource() {
    if (process.env.VITE_FIXED_ASSET_NAMES !== undefined) {
        return { value: process.env.VITE_FIXED_ASSET_NAMES, from: '命令行环境变量' };
    }

    const fromFile = viteEnv().VITE_FIXED_ASSET_NAMES;

    if (fromFile !== undefined && fromFile !== '') {
        return { value: fromFile, from: '.env' };
    }

    return { value: '(未设置)', from: '默认值' };
}

/**
 * 递归收集目录下所有文件（相对路径排序，保证哈希稳定）。
 */
function listFilesRecursive(dir, base = dir) {
    const out = [];

    for (const name of readdirSync(dir).sort()) {
        const full = join(dir, name);

        if (statSync(full).isDirectory()) {
            out.push(...listFilesRecursive(full, base));
        } else {
            out.push(relative(base, full));
        }
    }

    return out;
}

/**
 * ⚠️ 必须**递归**扫整个产物目录：产物分 entry/（入口产物）与 assets/（共享 chunk）
 */
function buildHashPlugin() {
    // ⚠️ 产物目录**从 Vite 解析后的 config 取**（写死的话，`--outDir <别处>` 会算出另一个目录的哈希 → Laravel 侧 `?v=` 失配）
    let outDir = 'public/static/build';

    return {
        name: 'linkadmin:build-hash',
        apply: 'build',

        configResolved(config) {
            if (config.build?.outDir) {
                outDir = resolve(config.root, config.build.outDir);
            }
        },

        closeBundle() {
            const manifestPath = join(outDir, 'manifest.json');

            // ⚠️ **构建失败时 Vite 不产出 manifest** —— 再抛一次会把真正的构建错误盖掉（实测报的是 ENOENT manifest，真因被吞）→ 缺 manifest 就安静跳过
            if (!existsSync(manifestPath)) {
                return;
            }

            const manifest = JSON.parse(readFileSync(manifestPath, 'utf-8'));

            // ⚠️ 共享 chunk 的 `name` 是 **Rollup 的兜底名**（会随 import 顺序漂移，而文件名已定死成 common-*）→ 归一成「文件名去掉 hash 段」，与 file 字段自洽（name 纯属元数据）
            for (const [key, entry] of Object.entries(manifest)) {
                if (!key.startsWith('_') || !entry || typeof entry.file !== 'string') continue;
                const file = entry.file.split('/').pop() || '';
                const m = /^(.+)-[A-Za-z0-9_-]{8}(\.[^.]+)$/.exec(file);
                entry.name = m ? m[1] : file.replace(/\.[^.]+$/, '');
            }

            // ⚠️ **哈希要覆盖最终 manifest 的字节**（含归一后的 name，不含 __buildHash 自身）→ 这一项用「归一后的 JSON 串」代替读盘，算完只写一次
            const normalizedManifest = JSON.stringify(manifest, null, 2);

            let files;
            try {
                files = listFilesRecursive(outDir);
            } catch {
                return; // 没有产物目录，交给 Vite 自己的报错
            }

            const hash = createHash('sha256');
            for (const name of files) {
                hash.update(name);
                hash.update(name === 'manifest.json' ? Buffer.from(normalizedManifest) : readFileSync(join(outDir, name)));
            }

            manifest.__buildHash = hash.digest('hex').slice(0, 16);
            // Laravel 的 Vite 类只认 chunk 映射，额外字段会被忽略 —— 安全。
            writeFileSync(manifestPath, JSON.stringify(manifest, null, 2));
        },
    };
}

/**
 * 构建开始前把「产物文件名模式」**大声说出来**（产物文件名是入库产物的一部分，它变了就是入库产物变了）
 */
function assetNamesModePlugin() {
    return {
        name: 'linkadmin:asset-names-mode',

        configResolved(config) {
            if (config.command !== 'build') {
                return;
            }

            const src = assetNamesSwitchSource();

            const mode = FIXED_ASSET_NAMES
                ? '固定名（entry/admin-app.js + assets/common.js，靠 URL 上的 ?v= 破缓存）'
                : '带内容 hash（entry/admin-app-xxxxxxxx.js + assets/common-xxxxxxxx.js）—— 路径变即内容变';

            console.log(`\n[linkadmin] 产物文件名模式：${mode}`);
            console.log(`[linkadmin] 开关 VITE_FIXED_ASSET_NAMES=${src.value}（来源：${src.from}）`);
        },
    };
}

/**
 * ⚠️ dist/ 是**构建期产物**（已 gitignore）→ 全新 clone / CI 上没有它 → 显式报错，别让 Tailwind 少扫一类 class
 */
function prelineDistGuard() {
    const REQUIRED = [
        'resources/js/ext/preline/dist/index.js',   // admin 端全量包（app.js 的 ?url import）
        'resources/js/ext/preline/dist/web.js',     // web 端瘦包（app.js 的 ?url import）
    ];

    return {
        name: 'linkadmin:preline-dist-guard',

        configResolved(config) {
            const missing = REQUIRED.filter((rel) => !existsSync(resolve(config.root, rel)));

            if (missing.length) {
                throw new Error(
                    '\n[linkadmin] 缺少 preline 构建产物（resources/js/ext/preline/dist/）：\n'
                    + missing.map((p) => '  · ' + p).join('\n')
                    + '\n\n→ 先跑：npm run build:preline'
                    + '\n   （首次还需 cd resources/js/ext/preline && npm install）\n'
                );
            }
        },
    };
}

// vite 安全网关：拦掉利用 import.meta.glob 求值机制的 RCE 请求（dev server 曾在本机被公网利用过 —— 一条 URL 就能在 node 侧执行任意命令）
// 开关：.env / .env.development 里写 SECURITY_GUARD=off 可临时关掉，默认开启。
const securityGuardOff =
    process.env.SECURITY_GUARD === 'off' ||
    loadEnv('development', process.cwd(), 'SECURITY_').SECURITY_GUARD === 'off';

export default defineConfig({
    /**
     * ⚠️ preline 的 dist/*.js 按「静态资源」原样拷贝：它经 `?url` import 被烘死进 bundle 的字面量里、运行时用 `<script>` 单独加载 → 被 Vite 当模块处理就会被 esbuild 压缩 → 入库产物每次构建都在变
     */
    assetsInclude: ['**/ext/preline/dist/*.js'],

    // ⚠️ **vite 7 会解析出 `client` + `ssr` 两个环境**（实测 resolveConfig 两个都在），本仓只配了顶层 `build.outDir` → 两者共用同一产物目录且都是 `emptyOutDir: true` → 并行构建 ssr 会把 client 的产物连同 manifest 一起清空
    //    当前 vite 7.3.6 实测**只构建 client** → 这段是防御性配置（给 ssr 单独一个 outDir，它本来就不产出任何东西）
    environments: {
        ssr: {
            build: {
                outDir: 'public/static/build-ssr',
                emptyOutDir: false,
            },
        },
    },

    plugins: [
        // ⚠️ 安全网关必须排在最前：configureServer 里插的中间件才排在 vite 内部中间件（模块 transform）之前，恶意 JS 根本没机会被求值
        ...(securityGuardOff ? [] : [securityGuard()]),
        prelineDistGuard(),

        assetNamesModePlugin(),

        laravel({
            input: [
                'resources/css/admin.css',
                'resources/css/web.css',
                'resources/js/admin/app.js',
                'resources/js/admin/shell-entry.js',
                'resources/js/web/app.js',
            ],

            refresh: true,

            // ★ 构建产物目录 = public/<buildDirectory>。laravel-vite-plugin 用它推导 outDir（public/static/build）、dev 模式的 manifest 落位与 base URL
            //   Laravel 侧必须同步：AppServiceProvider::boot() 里 Vite::useBuildDirectory('static/build') —— 两处不对齐，@vite 找不到 manifest（ViteManifestNotFoundException）
            buildDirectory: 'static/build',
        }),

        tailwindcss(),

        // ⚠️ 必须排在 buildHashPlugin **之前** —— closeBundle 按插件数组顺序跑，而 __buildHash 要对**改写后**的最终产物求哈希
        ...(FIXED_ASSET_NAMES ? [fixedAssetNamesPlugin()] : []),

        buildHashPlugin(),
    ],

    build: {
        // ⚠️ 必须与上面 laravel() 的 buildDirectory 保持一致（public/ + 'static/build' = public/static/build）
        outDir: 'public/static/build',
        emptyOutDir: true,
        // 关键：manifest 直接输出到 public/static/build/manifest.json（不带 .vite 子目录），Laravel Vite plugin 默认找这个路径
        manifest: 'manifest.json',
        sourcemap: false,

        rollupOptions: {
            output: {
                // ── 产物分两个目录，按「被谁引用」区分 ──────────────────────────
                // entry/ = 入口产物（HTML 经 @vite 引用，URL 由 manifest 指向）· assets/ = 共享 chunk（common）+ preline UMD（被 bundle 内部引用）
                // ⚠️ 文件名策略统一：带 hash 模式（默认）全带 hash → 路径变即内容变 → CDN 可给 1 年 immutable；固定名模式全固定名 + ?v= → CDN 只能给 3600（?v= 对 OSS/COS 无效）

                // admin/app.js 和 web/app.js 的 chunk name 都是 "app"，直接用 [name] 会撞成 app.js + app2.js（编号依赖入口顺序）
                // → 按 facadeModuleId 显式指定
                entryFileNames: (chunk) => {
                    const src = (chunk.facadeModuleId || '').replace(/\\/g, '/');
                    // 固定名模式不加 hash（那时靠 URL 上的 ?v= 破缓存）
                    const h = FIXED_ASSET_NAMES ? '' : '-[hash]';
                    if (src.endsWith('/resources/js/admin/app.js')) return `entry/admin-app${h}.js`;
                    // 后台壳页入口（admin::shell）—— app.js + shell.js 的启动链
                    if (src.endsWith('/resources/js/admin/shell-entry.js')) return `entry/admin-shell${h}.js`;
                    if (src.endsWith('/resources/js/web/app.js'))  return `entry/web-app${h}.js`;
                    // ⚠️ CSS 入口**不要**在这里指定名字：Vite 会把 CSS 入口同时当 chunk 和 asset 各走一遍命名规则，两处同名 → 撞车 → 自动加 "2" 后缀（admin2.css）
                    //    CSS 的最终文件名由下面的 assetFileNames 决定
                    return `entry/[name]${h}.js`;
                },

                // 共享 chunk（common）带 hash。⚠️ 名字**必须显式定** —— Rollup 的兜底名 = chunk 内最后执行的模块 basename（会随 import 顺序漂移；本仓曾是 editors/loader.js → 叫 loader，纯属误导）→ 所有**静态共享** chunk（非入口、非动态）统一叫 common
                // ⚠️ 它**必须**带 hash：被 entry/admin-app.js 以相对路径导入（相对路径不带 query → 「入口改了 hash 连带 common 改名」那条链就断了，固定名模式下浏览器继续用缓存里的旧 chunk）→ 固定名模式由 build/vite/fixed-asset-names.mjs 兜底改写；**不用 manualChunks**（会把整个 resources/js/lib/ 强塞进一块，含 admin 专属的 tabulator/fieldlist/selectpage → web 页白下载）
                chunkFileNames: (chunk) => {
                    // 动态 import 的 chunk 保留自己的名字（语义化，如按需加载的编辑器）
                    const name = chunk.isDynamicEntry ? chunk.name : 'common';
                    return `assets/${name}-[hash].js`;
                },

                // asset：CSS 落 entry/（入口产物），其余落 assets/ —— 都带 hash。
                // ⚠️ preline 必须留 hash（`?url` import 把它的路径字面量烘进 bundle，运行时改不了）· CSS 落 entry/ 是因为它由 manifest 指向、与 JS 入口产物同属「入口产物」（内部全是 data: URI，不引用别的产物 → 带 hash 安全）
                assetFileNames: (asset) => {
                    const orig = asset.originalFileName || '';
                    if (orig.endsWith('.css')) {
                        return FIXED_ASSET_NAMES ? 'entry/[name][extname]' : 'entry/[name]-[hash][extname]';
                    }
                    return 'assets/[name]-[hash][extname]';
                },
            },
        },
    },

    server: {
        // 用 127.0.0.1（而不是 0.0.0.0）—— Laravel @vite 输出 URL 时直接用 server.host，0.0.0.0 在 Chrome headless / 部分浏览器无法访问
        host: '127.0.0.1',
        port: 5173,
        strictPort: false,
        cors: true,  // Laravel 从 8765 端口拉资源需要 CORS
    },
});