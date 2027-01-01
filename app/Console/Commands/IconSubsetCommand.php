<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tabler 图标子集化生成器（框架全局 + 插件自有两套）。⚠️ 扫描只用于「报告漂移」，不再决定子集内容。 */
class IconSubsetCommand extends Command
{
    protected $signature = 'system:icons-subset
                            {--addon= : 生成某个插件的自有图标集（插件名，如 yunshop）}
                            {--addon-all : 生成全部插件的自有图标集}
                            {--dry-run : 只报告不写盘}
                            {--scan : 额外并入「扫描代码/数据库」的结果（应急）}
                            {--no-db : 不扫数据库}';

    protected $description = '生成 Tabler 图标子集（框架固定清单 / 插件自有图标集）';

    /** 框架自己扫的目录（[相对目录, 文件名后缀]）；⚠️ 只扫框架自己的代码，不扫 `addons/`（插件图标走插件自有图标集）。 */
    protected const FRAMEWORK_SCAN_TARGETS = [
        ['resources/views', '.blade.php'],
        ['resources/js', '.js'],
        ['resources/css', '.css'],
        ['app', '.php'],
        ['config', '.php'],
    ];

    /** 扫数据库时要看的 icon 类字段（表 => 列）；⚠️ 表可能不存在（插件没装 / 表被删）→ 逐表 try，缺了跳过。 */
    protected const DB_ICON_COLUMNS = [
        'center_badge' => ['icon'],
        'center_point_level' => ['icon'],
        'center_notification' => ['icon'],
        'center_addon_scene' => ['icon'],
        'center_addon_category' => ['icon'],
        'center_forum_category' => ['icon'],
        'center_workorder_category' => ['icon'],
        // ⚠️ 规则表拆成后台 / 前台两张，两边的图标都要扫（列名不同：`sys_admin_rule.menu_icon` / `sys_user_rule.icon`）
        'sys_admin_rule' => ['menu_icon'],
        'sys_user_rule' => ['icon'],
    ];

    public function handle(): int
    {
        $root = base_path();

        // ── 完整 CSS 里的图标定义（名字 → 码点）──────────────────────────────
        $fullCssPath = $root.'/public/static/ext/tabler/tabler-icons.min.css';

        if (! is_file($fullCssPath)) {
            $this->error("❌ 找不到完整图标集：{$fullCssPath}");

            return self::FAILURE;
        }

        $fullCss = (string) file_get_contents($fullCssPath);

        if (! preg_match_all('/\.ti-([a-z0-9-]+):before\{content:"\\\\([0-9a-fA-F]+)"\}/', $fullCss, $m, PREG_SET_ORDER)) {
            $this->error("❌ 解析不到图标定义（{$fullCssPath} 的格式变了？）");

            return self::FAILURE;
        }

        $codepoints = [];
        foreach ($m as $row) {
            $codepoints[$row[1]] = hexdec($row[2]);
        }

        $this->info('完整图标集: '.count($codepoints).' 个');

        // @font-face 与 .ti 基类（从完整版里抄，插件/框架共用同一份定义）
        if (! preg_match('/@font-face\{[^}]*\}/', $fullCss, $fm)) {
            $this->error('❌ 解析不到 @font-face');

            return self::FAILURE;
        }
        $fontFace = $fm[0];

        if (! preg_match('/\.ti\{[^}]*\}/', $fullCss, $bm)) {
            $this->error('❌ 解析不到 .ti 基类');
        }
        $tiBase = $bm[0] ?? '';

        $fullFont = $root.'/public/static/ext/tabler/fonts/tabler-icons.woff2';
        $pyftsubset = $this->findPyftsubset($root);

        if (! $pyftsubset) {
            $this->newLine();
            $this->warn('找不到 pyftsubset（fontTools）—— **字体子集未生成**。');
            $this->line('   装一下再重跑：');
            $this->line('     python3 -m venv .venv-icon && .venv-icon/bin/pip install fonttools brotli');
            $this->line('   或把 pyftsubset 的绝对路径给环境变量：PYFTSUBSET=/path/to/pyftsubset');
            $this->line('   注意：在字体子集生成之前，**不要**把 layout 切到 subset.css');
            $this->line('   （否则图标全部空白）。');

            return self::FAILURE;
        }

        // ── 模式 A：插件自有图标集（--addon=<name> / --addon-all）─────────────
        if ($this->option('addon') !== null || $this->option('addon-all')) {
            return $this->buildAddonSubsets($root, $codepoints, $fontFace, $tiBase, $fullFont, $pyftsubset);
        }

        // ── 模式 B：框架全局子集（默认）────────────────────────────────────
        return $this->buildFrameworkSubset($root, $codepoints, $fontFace, $tiBase, $fullCss, $fullFont, $pyftsubset);
    }

    /**
     * 模式 A：给插件生成自有图标集（该插件用到、但固定清单里没有的图标）。
     *
     * @param  array<string,int>  $codepoints  完整图标集：名字 → 码点
     * @param  array<string,int>  $icons  最终子集：名字 → 码点
     */
    protected function buildAddonSubsets(
        string $root,
        array $codepoints,
        string $fontFace,
        string $tiBase,
        string $fullFont,
        string $pyftsubset
    ): int {
        $dryRun = (bool) $this->option('dry-run');

        // ⚠️ 框架全局白名单读固定清单，不读生成产物 `resources/css/tabler-icons.json` —— 后者可能被 `--scan` 临时并入漂移图标 → 插件自有集漏字形
        $globalWhitelist = $this->fixedListNames($root);
        $this->info('框架固定清单: '.count($globalWhitelist).' 个（插件自有集只补它没有的）');
        $this->newLine();

        $targets = [];
        if ($this->option('addon-all')) {
            foreach (glob($root.'/addons/*/addon.json') ?: [] as $manifestFile) {
                $targets[] = basename(dirname($manifestFile));
            }
            sort($targets);
        } else {
            $targets[] = (string) $this->option('addon');
        }

        $failed = 0;

        foreach ($targets as $addonName) {
            $addonDir = $root.'/addons/'.$addonName;

            if (! is_dir($addonDir)) {
                $this->error("❌ 插件不存在: addons/{$addonName}");
                $failed++;

                continue;
            }

            $used = [];
            foreach (['.blade.php', '.js', '.php'] as $suffix) {
                foreach ($this->scanFiles($addonDir, $suffix) as $file) {
                    foreach ($this->findIconTokens((string) @file_get_contents($file), $codepoints) as $name) {
                        $used[$name] = true;
                    }
                }
            }
            $used = array_keys($used);
            sort($used);

            $own = array_values(array_filter($used, fn ($n) => ! isset($globalWhitelist[$n])));

            $this->line("── addons/{$addonName}");
            $this->line('   用到的图标: '.count($used).' 个 → 自有集需要: '.count($own).' 个');

            $iconDir = $addonDir.'/public/icons';
            $cssPrefix = 'tabler-icons';
            $manifestFile = $addonDir.'/addon.json';

            if (! $own) {
                // 没有自有图标 → 删掉旧产物 + 撤掉 addon.json 的 icons 段
                if (! $dryRun) {
                    foreach (glob($iconDir.'/'.$cssPrefix.'*.css') ?: [] as $old) {
                        @unlink($old);
                        $this->line('   → 移除旧的自有图标集 CSS');
                    }
                    foreach (glob($iconDir.'/tabler-icons.*.woff2') ?: [] as $old) {
                        @unlink($old);
                    }
                    if (is_dir($iconDir) && ! glob($iconDir.'/*')) {
                        @rmdir($iconDir);
                    }
                    $ownManifest = $addonDir.'/resources/icons/tabler-icons.json';
                    if (is_file($ownManifest)) {
                        @unlink($ownManifest);
                    }
                    if ($this->writeAddonIcons($manifestFile, null)) {
                        $this->line('   → 撤掉 addon.json 的 icons 段');
                    }
                } else {
                    $this->line('   → (dry-run) 将移除旧的自有图标集并撤掉 addon.json 的 icons 段');
                }
                $this->newLine();

                continue;
            }

            $icons = [];
            foreach ($own as $n) {
                $icons[$n] = $codepoints[$n];
            }

            if (! $dryRun && ! is_dir($iconDir)) {
                @mkdir($iconDir, 0755, true);
            }

            $subset = $this->subsetFont($pyftsubset, $fullFont, $iconDir, 'tabler-icons', $icons, $dryRun);
            if (! $subset['ok']) {
                $this->error('   ❌ '.$subset['message']);
                $this->newLine();
                $failed++;

                continue;
            }

            $fontName = $subset['name'];

            // @font-face：同族 + 窄 unicode-range（与框架全局子集的码点互不相交）；⚠️ 顺序：先换 src，再加 unicode-range（反了会被 src 的正则吃掉）
            $addonFontFace = $this->withFontSrc($fontFace, $fontName);
            $addonFontFace = $this->withUnicodeRange($addonFontFace, $this->unicodeRange(array_values($icons)));

            $rules = [];
            foreach ($icons as $name => $cp) {
                $rules[] = sprintf('.ti-%s:before{content:"\\%x"}', $name, $cp);
            }

            $addonCss = "/*!\n"
                ." * Tabler Icons 3.49.0 —— {$addonName} 自有图标集（自动生成，勿手改）\n"
                ." *\n"
                ." * 由 `php artisan system:icons-subset --addon={$addonName}` 生成。\n"
                ." *\n"
                ." * 【为什么插件要自带图标集】\n"
                ." * 框架的图标字体是一份**全局子集**，白名单外的图标**静默渲染成空白**。\n"
                ." * 插件新增图标若只能靠「重编框架的全局子集」来补，就得装 fontTools ——\n"
                ." * **插件开发会被卡在框架层**。本文件让插件自己持有那部分字形。\n"
                ." *\n"
                ." * 【怎么工作】\n"
                ." * 同族（`tabler-icons`）+ **窄 `unicode-range`** → 每个码点只被一张字体文件覆盖\n"
                ." * → 与加载顺序无关。框架的全局子集也带自己的 `unicode-range`，两边码点不相交。\n"
                ." *\n"
                ." * 【插件的 blade 不用改】仍然写 `ti ti-xxx`。\n"
                ." *\n"
                ." * License - https://github.com/tabler/tabler-icons/blob/main/LICENSE\n"
                ." */\n"
                .$addonFontFace."\n"
                .$tiBase."\n"
                .implode("\n", $rules)."\n";

            // ⚠️ CSS 文件名带**内容哈希**（与字体同一套口径）→ 内容变即 URL 变 → 不再需要额外挂 `?v=` 破缓存
            $cssName = $this->hashedCssName($cssPrefix, $addonCss);

            if (! $dryRun) {
                $this->writeCssFile($iconDir, $cssPrefix, $cssName, $addonCss);

                // 校验清单（框架的 TablerIconRule 会把各插件的清单并进白名单）
                $manifestDir = $addonDir.'/resources/icons';
                if (! is_dir($manifestDir)) {
                    @mkdir($manifestDir, 0755, true);
                }
                file_put_contents(
                    $manifestDir.'/tabler-icons.json',
                    json_encode(
                        [
                            'version' => '1.0',
                            'source' => 'tabler-icons 3.49.0',
                            'addon' => $addonName,
                            'css' => 'icons/'.$cssName,
                            'font' => $fontName,
                            'icons' => $icons,
                        ],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    )."\n"
                );

                // addon.json 的 icons 段（声明与产物永远不漂移）；⚠️ 只改这一个键（解码 → 改键 → 重新编码，其余键序不动）
                $this->writeAddonIcons($manifestFile, ['css' => 'icons/'.$cssName]);
            }

            $this->info(sprintf(
                '   %s  %d 个图标  CSS %s 字节  字体 %s 字节',
                $dryRun ? '(dry-run)' : '✅ 已生成',
                count($icons),
                number_format(strlen($addonCss)),
                number_format((int) filesize($subset['file']))
            ));
            $this->newLine();
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 模式 B：生成框架全局子集（内容 = 手写策展的固定清单）。
     *
     * @param  array<string,int>  $codepoints  完整图标集：名字 → 码点
     */
    protected function buildFrameworkSubset(
        string $root,
        array $codepoints,
        string $fontFace,
        string $tiBase,
        string $fullCss,
        string $fullFont,
        string $pyftsubset
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $scanFlag = (bool) $this->option('scan');
        $noDb = (bool) $this->option('no-db');

        // ── 固定清单（唯一真源）—— 框架子集由手写策展的 `resources/css/framework-icons.json` 决定；⚠️ 扫描随代码漂移 → 改一次 blade 就要重编子集（需 fontTools）
        $fixedListPath = $root.'/resources/css/framework-icons.json';

        if (! is_file($fixedListPath)) {
            $this->error("❌ 找不到固定清单：{$fixedListPath}");
            $this->line('   框架图标集是**手写策展**的，不会自动生成 —— 照 resources/css/framework-icons.json 建一份。');

            return self::FAILURE;
        }

        $fixedDoc = json_decode((string) file_get_contents($fixedListPath), true);

        if (! is_array($fixedDoc) || ! is_array($fixedDoc['groups'] ?? null)) {
            $this->error("❌ 固定清单格式不对（应有 groups 段）：{$fixedListPath}");

            return self::FAILURE;
        }

        $fixedGroups = [];   // 名字 → 所属分组（用于报告重复）
        foreach ($fixedDoc['groups'] as $group => $names) {
            foreach ((array) $names as $raw) {
                $name = strtolower(trim((string) $raw));
                if ($name === '') {
                    continue;
                }
                if (isset($fixedGroups[$name])) {
                    $this->error("❌ 固定清单里 '{$name}' 出现在两个分组（{$fixedGroups[$name]} / {$group}）");

                    return self::FAILURE;
                }
                $fixedGroups[$name] = (string) $group;
            }
        }

        // 名字 → 码点（码点从完整图标集解析；清单里写错名字 → 直接报错，不静默跳过）
        $fixedIcons = [];
        $unknownFixed = [];
        foreach (array_keys($fixedGroups) as $name) {
            if (isset($codepoints[$name])) {
                $fixedIcons[$name] = $codepoints[$name];
            } else {
                $unknownFixed[] = $name;
            }
        }

        if ($unknownFixed) {
            $this->error('❌ 固定清单里有 '.count($unknownFixed).' 个图标在 tabler 完整集里不存在：');
            foreach ($unknownFixed as $u) {
                $this->line('     - ti-'.$u);
            }

            return self::FAILURE;
        }

        ksort($fixedIcons);
        $this->info('固定清单: '.count($fixedIcons).' 个图标（'.count($fixedDoc['groups']).' 组）');

        // ── 扫代码（只用于报告漂移，不决定子集内容）—— ⚠️ 只扫框架自己的代码，不扫 `addons/`（插件走 `--addon` 自有图标集）
        // ⚠️ 清单外的图标不在框架字体里 → 渲染成空白（零报错）；修法：加进 framework-icons.json，或让插件出自有图标集
        $codeIcons = [];
        $badIconCalls = [];
        foreach (self::FRAMEWORK_SCAN_TARGETS as [$dir, $suffix]) {
            foreach ($this->scanFiles($root.'/'.$dir, $suffix) as $file) {
                $text = @file_get_contents($file);
                if ($text === false) {
                    continue;
                }
                foreach ($this->findIconTokens($text, $codepoints) as $name) {
                    $codeIcons[$name] = true;
                }
                // ⚠️ icon('xxx') 少写 ti- 前缀 → icon() 返回**空字符串** → 图标整个不见
                foreach ($this->findIconCallArgs($this->stripComments($text)) as [$raw, $name]) {
                    if ($name === null) {
                        $badIconCalls[$raw][] = str_replace($root.'/', '', $file);
                    }
                }
            }
        }

        $this->info('代码里用到的图标: '.count($codeIcons).' 个');

        if ($badIconCalls) {
            $this->warn('⚠️ icon() 的参数少了 ti- 前缀 → 返回**空字符串**（图标整个不见，不是空白字形）：');
            foreach ($badIconCalls as $raw => $files) {
                $this->line('     - icon(\''.$raw.'\') → '.implode(', ', array_slice($files, 0, 3)));
            }
            $this->line('   → 改法：给图标名补上 ti- 前缀');
        }

        // ── 扫数据库（icon 类字段里的 ti-* 值）────────────────────────────────
        $dbIcons = [];

        if (! $noDb) {
            foreach (self::DB_ICON_COLUMNS as $table => $cols) {
                try {
                    $has = Schema::hasTable($table);
                } catch (\Throwable $e) {
                    $has = false;
                }
                if (! $has) {
                    continue;
                }
                foreach ($cols as $col) {
                    try {
                        if (! Schema::hasColumn($table, $col)) {
                            continue;
                        }
                        $vals = DB::table($table)->whereNotNull($col)->pluck($col);
                    } catch (\Throwable $e) {
                        continue;
                    }
                    foreach ($vals as $v) {
                        if (! is_string($v) || ! str_contains($v, 'ti-')) {
                            continue;
                        }
                        foreach ($this->findIconTokens($v, $codepoints) as $name) {
                            $dbIcons[$name] = true;
                        }
                    }
                }
            }
        }

        $this->info('数据库里用到的图标: '.count($dbIcons).' 个');

        // ── 合并 ──────────────────────────────────────────────────────────────
        $scanned = array_unique(array_merge(array_keys($codeIcons), array_keys($dbIcons)));
        sort($scanned);

        // 白名单 = **固定清单**
        $whitelist = $fixedIcons;

        // ① 引用了但完整图标集里没有的（拼错了 → 一定渲染成空白）
        $unknown = array_values(array_filter($scanned, fn ($n) => ! isset($codepoints[$n])));

        // ② **漂移**：完整集里有、但不在固定清单里 → 不在框架字体里 → 渲染成空白
        $drift = array_values(array_filter($scanned, fn ($n) => isset($codepoints[$n]) && ! isset($fixedIcons[$n])));

        if ($unknown) {
            $this->warn('引用了但完整图标集里没有的（拼错了？会渲染成空白）：');
            foreach (array_slice($unknown, 0, 20) as $u) {
                $this->line('     - ti-'.$u);
            }
            if (count($unknown) > 20) {
                $this->line('     ... 共 '.count($unknown).' 个');
            }
        }

        if ($drift) {
            $this->warn('**漂移**：代码/数据库里用到、但不在固定清单里的图标（'.count($drift).' 个）');
            $this->line('   → 这些图标**不在框架字体里** → 渲染成空白（零报错）。');
            $this->line('   → 修法：① 加进 resources/css/framework-icons.json（框架自己用，推荐）');
            $this->line('            ② 那是插件页面的图标 → 让插件出自有图标集（--addon=<name>）');
            foreach (array_slice($drift, 0, 20) as $u) {
                $this->line('     - ti-'.$u);
            }
            if (count($drift) > 20) {
                $this->line('     ... 共 '.count($drift).' 个');
            }

            if ($scanFlag) {
                $this->line('   → 已按 --scan 并入本次子集（应急；**下次重跑会丢**）');
                foreach ($drift as $u) {
                    $whitelist[$u] = $codepoints[$u];
                }
                ksort($whitelist);
            }
        }

        // ── 写盘 ──────────────────────────────────────────────────────────────
        $jsonPath = $root.'/resources/css/tabler-icons.json';
        $cssPrefix = 'tabler-subset';
        $fontDir = $root.'/public/static/icons';

        if (! $dryRun) {
            if (! is_dir(dirname($jsonPath))) {
                mkdir(dirname($jsonPath), 0755, true);
            }
            if (! is_dir($fontDir)) {
                mkdir($fontDir, 0755, true);
            }
        }

        $this->newLine();
        $this->info('✅ 白名单 → '.count($whitelist).' 个图标');

        // ── 字体子集 ──────────────────────────────────────────────────────────
        $subset = $this->subsetFont($pyftsubset, $fullFont, $fontDir, 'tabler-subset', $whitelist, $dryRun);
        if (! $subset['ok']) {
            $this->newLine();
            $this->error('❌ '.$subset['message']);

            return self::FAILURE;
        }

        $fontName = $subset['name'];
        $fontUrl = $subset['file'];

        // ⚠️ 必须加显式 unicode-range：框架这张若覆盖全部码点就会与插件自有集抢同一码点 → 加载顺序变成隐式依赖；⚠️ 顺序：先换 src，再加 unicode-range
        $fontFace = $this->withFontSrc($fontFace, $fontName);
        $fontFace = $this->withUnicodeRange($fontFace, $this->unicodeRange(array_values($whitelist)));

        $rules = [];
        foreach ($whitelist as $name => $cp) {
            $rules[] = sprintf('.ti-%s:before{content:"\\%x"}', $name, $cp);
        }

        $subsetCss = "/*!\n"
            ." * Tabler Icons 3.49.0 —— 子集版（自动生成，勿手改）\n"
            ." *\n"
            ." * 由 `php artisan system:icons-subset` 生成，**内容来自固定清单**\n"
            ." * `resources/css/framework-icons.json`（手写策展，勿自动生成）。\n"
            .' * 完整图标集见 `public/static/ext/tabler/tabler-icons.min.css`（'.count($codepoints)." 个字形 / 507 KB）。\n"
            ." *\n"
            ." * ⚠️ 白名单外的图标**会静默渲染成空白** —— 后台图标输入框已加 `TablerIconRule` 校验规则，\n"
            ." *    填了白名单外的图标会**明确报错**而不是默默不显示。\n"
            ." *\n"
            ." * ⚠️ 插件需要全局子集里没有的图标时，走**插件自有图标集**\n"
            ." *    （`php artisan system:icons-subset --addon=<name>`）—— 不用改框架这一层。\n"
            ." *\n"
            ." * License - https://github.com/tabler/tabler-icons/blob/main/LICENSE\n"
            ." */\n"
            .$fontFace."\n"
            .$tiBase."\n"
            .implode("\n", $rules)."\n";

        // ⚠️ CSS 文件名带**内容哈希**（与字体同一套口径）→ 内容变即 URL 变 → 不再需要额外挂 `?v=` 破缓存
        $cssName = $this->hashedCssName($cssPrefix, $subsetCss);

        if (! $dryRun) {
            $this->writeCssFile($fontDir, $cssPrefix, $cssName, $subsetCss);

            file_put_contents($jsonPath, json_encode(
                [
                    'version' => '1.0',
                    'source' => 'tabler-icons 3.49.0',
                    'fixed_list' => 'resources/css/framework-icons.json',
                    'css' => $cssName,
                    'font' => $fontName,
                    'icons' => $whitelist,
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            )."\n");
        }

        $before = (int) filesize($fullFont);
        $after = (int) filesize($fontUrl);
        $this->info(sprintf(
            '✅ CSS    → %s 字节（完整版 %s）',
            number_format(strlen($subsetCss)),
            number_format(strlen($fullCss))
        ));
        $this->info(sprintf(
            '✅ 字体   → %s 字节（原 %s，**-%s / -%.1f%%**）',
            number_format($after),
            number_format($before),
            number_format($before - $after),
            $before > 0 ? ($before - $after) / $before * 100 : 0
        ));

        return self::SUCCESS;
    }

    /**
     * 读固定清单 `resources/css/framework-icons.json` 的全部图标名（小写）。
     *
     * @return array<string,bool>
     */
    protected function fixedListNames(string $root): array
    {
        $out = [];

        $fixedListFile = $root.'/resources/css/framework-icons.json';
        if (! is_file($fixedListFile)) {
            return $out;
        }

        $fd = json_decode((string) file_get_contents($fixedListFile), true);
        foreach ((array) ($fd['groups'] ?? []) as $names) {
            foreach ((array) $names as $n) {
                $n = strtolower(trim((string) $n));
                if ($n !== '') {
                    $out[$n] = true;
                }
            }
        }

        return $out;
    }

    /**
     * 递归收集匹配后缀的文件；⚠️ 不能用 `glob()` —— PHP 的 glob 不支持递归通配（那是 bash 的 globstar）。
     *
     * @return array<int,string>
     */
    protected function scanFiles(string $dir, string $suffix): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $out = [];
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($rii as $file) {
            if (! $file->isFile()) {
                continue;
            }
            if ($suffix !== '' && ! str_ends_with(strtolower($file->getFilename()), strtolower($suffix))) {
                continue;
            }
            $out[] = $file->getPathname();
        }

        return $out;
    }

    /**
     * 在一段文本里找所有 `ti-<name>` token（只认真实存在的图标）；⚠️ 还要认 JS 的 `icon('xxx')` **单段式**写法（不带 ti- 前缀）。
     *
     * @param  array<string,int>  $codepoints  完整图标集：名字 → 码点
     * @return array<int,string>
     */
    protected function findIconTokens(string $text, array $codepoints): array
    {
        $found = [];
        $text = $this->stripComments($text);

        if (preg_match_all('/\bti-([a-z0-9-]+)\b/', $text, $mm)) {
            foreach ($mm[1] as $name) {
                if (isset($codepoints[$name])) {
                    $found[$name] = true;
                }
            }
        }

        // ⚠️ `icon('xxx')` 是**单段式**（不带 ti- 前缀）→ 上面那条正则看不见它
        foreach ($this->findIconCallArgs($text) as [$raw, $name]) {
            // $name 为 null = 少写了 ti- 前缀 → icon() 返回空字符串（图标整个不见）
            if ($name !== null && isset($codepoints[$name])) {
                $found[$name] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * 找出 `icon('xxx')` 调用里的图标名字面量；⚠️ 图标名总在**第一个参数**（第二个是尺寸类）→ 只看前半段。
     *
     * @return array<int,array{0:string,1:?string}> [字面量, 图标名（null = 缺 ti- 前缀）]
     */
    protected function findIconCallArgs(string $text): array
    {
        $out = [];

        if (! preg_match_all('/(?<!->)\bicon\s*\(([^()]{0,300}?)\)/', $text, $cm)) {
            return $out;
        }

        foreach ($cm[1] as $args) {
            $first = explode(',', $args, 2)[0];
            if (! preg_match_all('/[\'"]([a-z0-9 -]+)[\'"]/', $first, $am)) {
                continue;
            }
            foreach ($am[1] as $raw) {
                $name = preg_match('/\bti-([a-z0-9]+(?:-[a-z0-9]+)*)\b/', $raw, $tm) ? $tm[1] : null;
                $out[] = [$raw, $name];
            }
        }

        return $out;
    }

    /** 去掉注释 —— 注释里的图标名只是举例，不是「代码在用」。 */
    protected function stripComments(string $text): string
    {
        $text = preg_replace('/\{\{--.*?--\}\}/s', ' ', $text);
        $text = preg_replace('/<!--.*?-->/s', ' ', $text);
        $text = preg_replace('/\/\*.*?\*\//s', ' ', $text);
        $text = preg_replace('/(?<!:)\/\/[^\n]*/', ' ', $text);
        $text = preg_replace('/^\s*#[^\n]*/m', ' ', $text);

        return $text;
    }

    /**
     * 生成 unicode-range 声明。
     *
     * @param  array<int,int>  $codepoints
     */
    protected function unicodeRange(array $codepoints): string
    {
        $parts = [];
        foreach ($codepoints as $cp) {
            $parts[] = sprintf('U+%X', $cp);
        }

        return implode(',', $parts);
    }

    /** 给 @font-face 注入 unicode-range；⚠️ 必须在替换 `src:` 之后调用 —— 先加 range 会被替换 src 的正则一并吃掉。 */
    protected function withUnicodeRange(string $fontFace, string $range): string
    {
        if ($range === '') {
            return $fontFace;
        }

        // 已有的 unicode-range 先去掉（避免重复）
        $fontFace = preg_replace('/;unicode-range:[^;}]*/', '', $fontFace);

        return preg_replace('/\}\s*$/', ';unicode-range:'.$range.'}', $fontFace);
    }

    /** 把 @font-face 的 src 换成指向自己的子集字体（只留 woff2）；⚠️ 必须替换整个 src 声明 —— 只换第一条会让 woff/ttf 路径 404。 */
    protected function withFontSrc(string $fontFace, string $fontName): string
    {
        return preg_replace(
            '/src:[^}]*\}/',
            'src:url("./'.$fontName.'") format("woff2")}',
            $fontFace
        );
    }

    /** 找 pyftsubset（fontTools 的命令行入口）：环境变量 `PYFTSUBSET` → 项目内 `.venv-icon` → 约定的临时目录 → PATH。 */
    protected function findPyftsubset(string $root): ?string
    {
        $candidates = [
            (string) env('PYFTSUBSET', ''),
            $root.'/.venv-icon/bin/pyftsubset',
            '/tmp/la-fonttools/bin/pyftsubset',
            trim((string) @shell_exec('command -v pyftsubset')),
        ];

        foreach ($candidates as $c) {
            if ($c && is_file($c)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * 只改 addon.json 的 `icons` 段 —— 解码 → 改这一个键 → 重新编码（键序与其余键值不动）；⚠️ 已是目标状态时**一个字节都不写**。
     *
     * @param  string  $file  addon.json 路径
     * @param  array|null  $icons  目标 icons 段（null = 删掉这一段）
     * @return bool 是否真的改了
     */
    protected function writeAddonIcons(string $file, ?array $icons): bool
    {
        if (! is_file($file)) {
            return false;
        }

        // ⚠️ 用**对象**解码（不传 true）→ `{}` 保持 stdClass，不会变成 `[]`
        $doc = json_decode((string) file_get_contents($file));
        if (! $doc instanceof \stdClass) {
            return false;
        }

        $current = $doc->icons ?? null;
        $currentCss = ($current instanceof \stdClass) ? ($current->css ?? null) : null;
        $wantCss = $icons === null ? null : ($icons['css'] ?? null);

        if ($currentCss === $wantCss && ($icons === null) === ! isset($doc->icons)) {
            return false;
        }

        if ($icons === null) {
            unset($doc->icons);
        } else {
            $doc->icons = (object) $icons;
        }

        $new = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($new === false) {
            return false;
        }

        file_put_contents($file, $new."\n");

        return true;
    }

    /**
     * 用 pyftsubset 切出子集字体（文件名带内容哈希 → 天然破缓存）；⚠️ dry-run 时字体落到系统临时目录 —— 产物目录一个字节都不动。
     *
     * @param  array<string,int>  $icons  名字 → 码点
     * @return array{ok: bool, file?: string, name?: string, message: string}
     */
    /**
     * CSS 文件名 = 前缀 + 内容 sha256 前 8 位（与字体命名同一套口径）；⚠️ CSS 里含字体名 → 字体一变 CSS 的哈希也变。
     */
    protected function hashedCssName(string $prefix, string $css): string
    {
        return $prefix.'.'.substr(hash('sha256', $css), 0, 8).'.css';
    }

    /** 写 CSS，并清掉上一版遗留的同名模式文件（只留新名）。 */
    protected function writeCssFile(string $dir, string $prefix, string $name, string $css): void
    {
        file_put_contents($dir.'/'.$name, $css);

        foreach (glob($dir.'/'.$prefix.'*.css') ?: [] as $old) {
            if (basename($old) !== $name) {
                @unlink($old);
            }
        }
    }

    protected function subsetFont(
        string $pyftsubset,
        string $fullFont,
        string $outDir,
        string $prefix,
        array $icons,
        bool $dryRun = false
    ): array {
        $unicodes = [];
        foreach ($icons as $cp) {
            $unicodes[] = sprintf('U+%X', $cp);
        }

        $tmp = ($dryRun ? sys_get_temp_dir() : $outDir).'/.'.$prefix.'.tmp.woff2';

        $cmd = sprintf(
            '%s %s --unicodes=%s --output-file=%s --flavor=woff2 --layout-features="*" --no-hinting 2>&1',
            escapeshellcmd($pyftsubset),
            escapeshellarg($fullFont),
            escapeshellarg(implode(',', $unicodes)),
            escapeshellarg($tmp)
        );
        exec($cmd, $out, $code);

        if ($code !== 0 || ! is_file($tmp)) {
            @unlink($tmp);

            return ['ok' => false, 'message' => "pyftsubset 失败:\n".implode("\n", $out)];
        }

        $hash = substr(hash('sha256', (string) file_get_contents($tmp)), 0, 8);
        $fontName = $prefix.'.'.$hash.'.woff2';

        if ($dryRun) {
            // 只报不改：临时文件留在系统临时目录，由操作系统回收
            return ['ok' => true, 'file' => $tmp, 'name' => $fontName, 'message' => ''];
        }

        $fontPath = $outDir.'/'.$fontName;

        if (is_file($fontPath)) {
            unlink($fontPath);
        }
        rename($tmp, $fontPath);

        // 清理上一版遗留的哈希文件
        foreach (glob($outDir.'/'.$prefix.'.*.woff2') ?: [] as $old) {
            if (basename($old) !== $fontName) {
                @unlink($old);
            }
        }

        return ['ok' => true, 'file' => $fontPath, 'name' => $fontName, 'message' => ''];
    }
}
