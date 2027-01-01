#!/usr/bin/env python3
"""Blade 注释体检 —— 检出「注释边界被冲掉、后面内容泄漏成正文」的写法。

## 已验证的事实（Laravel 13.31，`BladeCompiler::compileString` 296-298 行）

```php
$value = $this->compileComponentTags(
    $this->compileComments($value)     // ← 先剥注释
);
foreach ($this->precompilers as $precompiler) { ... }   // ← 后编译指令
foreach (token_get_all($value) as $token) { $result .= $this->parseToken($token); }
```

**注释先于指令被剥离**，且 `compileComments` 是非贪婪匹配到**第一个** `--}}`。

⚠️ **但 `storeUncompiledBlocks()` 跑在 `compileComments()` 之前**
（`BladeCompiler::compileString` L291 vs L296-298）：
它先把 `@php…@endphp` / `@verbatim…@endverbatim` 配对存成 raw block，**再**剥注释。
→ 注释里裸写一个**没配对**的 `@php`，配对会跨过注释边界，
把注释之后的真实 `@php` 块 + doctype + `<head>` 一起吞掉 → 编译产物从注释处直接开始 → 整页 500。
（`@include` / `@stack` / `@vite` 等其它指令名不走这条路，注释里写是安全的。）

### 因此（以下是实测结论，不是推测）

| 注释里出现 | 后果 | 本工具是否报 |
|---|---|---|
| **普通指令名**(`@if` / `@vite` / `@push` …) | ✅ 无害,被整体丢弃 | ❌ **故意不报** |
| **未配对的 `@php` / `@verbatim`** | ❌ **配对跨过注释边界**,把后面的真实 php 块 + head 整段吞掉 → 整页 500 | ✅ **报**(v3.28 新增) |
| **开标记本身**(`{{--`) | ✅ 无害,只是注释体里的普通文本 | ❌ 不报(只对"堆叠多行注释"给风格提示) |
| **开标记花括号数不对**(`{--` 少一个 / `{{{--` 多一个) | ❌ Blade **不认这是注释** → 整段**原样输出到 HTML** → 前端能看到,零报错 | ✅ **报**(2026-11-04 新增) |
| **孤立的闭标记**(`--}}` 不在任何配对正常的注释里) | ❌ Blade 剥不掉 → 它自己 + 前面的正文泄漏成正文 | ✅ **报**(2026-11-04 新增) |
| **闭标记本身**(`--}}`) | ⚠️ **立刻关闭注释**,后面的文字泄漏成正文 | ⚠️ 只能靠人工(见下) |
| **PHP 开闭标签**(`<?php` / `?>`) | 剥注释后残留裸 PHP,可能串成语法错误 | ✅ 报 |
| **注释未闭合** | 整页 PHP 语法错误,500 | ✅ 报 |
| **闭标记写成 Unicode 破折号**(结尾 `——}}` 而不是 `--}}`) | 这条注释**根本没闭合**,Blade 一路吃到下一个 ASCII `--}}`,中间正文整段被吞 → ParseError → 500 | ✅ 报(v3.19 新增) |

### 这个工具**抓不到**什么（重要）

「注释里写了闭标记」是最高频的踩法,但**静态扫描原理上抓不到**:
`compileComments` 非贪婪匹配到第一个 `--}}` 就停,所以扫描器看到的永远是
「一个干净的短注释」——真正被吞掉的部分已经变成正文了,从源码看不出来。
本仓已因此 3 次白屏 / 500,其中 2 次就在 `addons/install` 的 layout 上。

唯一的可靠防线是**编译产物 lint**(`bash build/blade-compile-lint.sh`):
注释吞正文必然破坏 PHP 结构,`php -l` 一扫就响。
本工具负责**静态**那一侧(闭标记写成 Unicode 破折号 / 未闭合 / 残留裸 PHP),
两边配合才闭环。

> ⚠️ 不要用「注释里含 HTML 标签」当判据:仓库里有一批**故意用注释举例展示标签
> 用法**的写法,按标签扫会误报一大片。

「directive 编译在注释剥离之前」那条**在当前 Laravel 已不成立**,
按那条理解会把无害写法当 bug(本仓 40+ 处这样的注释),已更正。

⚠️ **但「指令名在注释里无害」这句要加限定**:
`@php` / `@verbatim` 走的是 `storeUncompiledBlocks()` —— 它**早于**注释剥离,
所以这两个必须成对出现(见上)。其余指令名确实无害。

## 用法

```bash
python3 build/blade-comment-lint.py                        # 全仓静态体检
python3 build/blade-comment-lint.py 'addons/install/**/*.blade.php'
bash build/blade-compile-lint.sh                           # 编译产物 php -l(真正的兜底)
```

退出码 0 = 干净,1 = 有 error 级问题。
"""

from __future__ import annotations

import glob
import re
import sys

DEFAULT_GLOBS = [
    "resources/views/**/*.blade.php",
    "addons/*/resources/views/**/*.blade.php",
    "addons/*/addons/*/resources/views/**/*.blade.php",
]

OPEN = "{{--"
CLOSE = "--}}"


def scan_file(path: str) -> int:
    src = open(path, encoding="utf-8").read()
    errors = 0
    warnings = 0
    pos = 0

    # ── 配对正常的注释区间（先算出来，供下面的检查排除「注释体内部的同形文本」）──
    spans = [
        (m.start(), m.end())
        for m in re.finditer(re.escape(OPEN) + r".*?" + re.escape(CLOSE), src, flags=re.S)
    ]

    def in_comment_span(i: int) -> bool:
        return any(a <= i < b for a, b in spans)

    # ③ 注释**开标记**的花括号数不对
    #
    #    Blade 的注释正则是 `{{--` —— **两个**左花括号。
    #
    #    · 写成 `{--`（一个）→ Blade **根本不认这是注释** → 整段连同闭标记
    #      **原样输出到 HTML** → 前端页面上能直接看到这段注释文字，**零报错**。
    #    · 写成 `{{{--`（三个）→ 多出来的那个 `{` 留在正文里 → 同样泄漏。
    #
    #    ⚠️ 这两种都**不会**让 view:cache 失败（编译产物是合法 PHP），
    #       编译产物 php -l 也扫不出来（泄漏出去的是纯文本，不是坏 PHP）——
    #       所以只能靠本工具静态抓。
    for m in re.finditer(re.escape(OPEN), src):
        if m.start() > 0 and src[m.start() - 1] == "{" and not in_comment_span(m.start()):
            line = src[: m.start()].count("\n") + 1
            print(f"  ✗ {path}:{line}  注释开标记**多**了一个 {{（`{{{{--`）—— "
                  f"多出来的 {{ 会留在正文里泄漏到 HTML")
            errors += 1

    for m in re.finditer(r"(?<!\{)\{--", src):
        if in_comment_span(m.start()):
            continue
        line = src[: m.start()].count("\n") + 1
        print(f"  ✗ {path}:{line}  注释开标记**少**了一个 {{（`{{--`）—— "
              f"Blade 不认这是注释,整段会**原样输出到 HTML**(前端能看到),零报错")
        errors += 1

    # ④ 孤立的闭标记 `--}}`（不在任何配对正常的注释里）
    #
    #    → Blade 剥不掉它 → 它自己 + 它前面的正文一起泄漏到 HTML。
    #    （上面那个「少一个 {」的写法必然同时命中这条 —— 两个都报，两条都指同一个坑。）
    #
    #    用「保留换行」的替换把注释抠掉，这样行号仍与原文对齐。
    stripped = re.sub(
        re.escape(OPEN) + r".*?" + re.escape(CLOSE),
        lambda m: "\n" * m.group(0).count("\n"),
        src,
        flags=re.S,
    )
    for m in re.finditer(re.escape(CLOSE), stripped):
        line = stripped[: m.start()].count("\n") + 1
        print(f"  ✗ {path}:{line}  孤立的闭标记 `--}}}}`（不在任何 `{{{{--` 注释里）—— "
              f"Blade 剥不掉,前面的正文会泄漏到 HTML")
        errors += 1

    while True:
        start = src.find(OPEN, pos)
        if start < 0:
            break
        end = src.find(CLOSE, start + len(OPEN))
        line = src[:start].count("\n") + 1

        if end < 0:
            print(f"  ✗ {path}:{line}  注释未闭合(全文再无闭标记)")
            return errors + 1

        body = src[start + len(OPEN) : end]
        span = src[start : end + len(CLOSE)]
        multiline = "\n" in span

        # ① 剥注释后残留裸 PHP
        if "<?php" in body or "?>" in body:
            print(f"  ✗ {path}:{line}  注释里含 PHP 开闭标签,剥掉注释后会残留裸 PHP")
            errors += 1

        # ①' 注释里出现**未配对**的 @php / @verbatim —— Blade 的
        #     `storeUncompiledBlocks()` 跑在 `compileComments()` **之前**
        #     （BladeCompiler::compileString L291 vs L296-298），
        #     它按「第一个 @php … 第一个 @endphp」配对，把整段存成 raw block。
        #     注释里裸写一个 @php（没有配对的 @endphp）→ 配对跨过注释边界 →
        #     把注释之后的**真实** @php 块 + doctype + <head> 一起吞掉 →
        #     编译产物从注释处直接开始 → 页面 500（Undefined variable）。
        #
        #     实测踩过：addons/cms 的 web layout 头注释里写了
        #     「@vite 必须写在 @php 块外面」→ 整个 head 被吞 → 全站 500。
        #
        #     ⚠️ 只有 @php / @verbatim 危险（只有这两个进 storeUncompiledBlocks）；
        #        @include / @stack / @vite 等其它指令名在注释里是**无害**的
        #        （compileComments 先跑，指令名随注释一起被丢弃）。
        if re.search(r"(?<![A-Za-z0-9_])@php(?![A-Za-z0-9_])", body) and not re.search(
            r"(?<![A-Za-z0-9_])@endphp(?![A-Za-z0-9_])", body
        ):
            print(f"  ✗ {path}:{line}  注释里有未配对的 @php —— Blade 先按 @php…@endphp 配对"
                  f"(storeUncompiledBlocks 早于 compileComments),配对会跨过注释边界,"
                  f"把后面的真实 @php 块和 head 一起吞掉 → 整页 500。"
                  f"注释里改写成「php 块」或补一个配对的 @endphp")
            errors += 1

        if re.search(r"(?<![A-Za-z0-9_])@verbatim(?![A-Za-z0-9_])", body) and not re.search(
            r"(?<![A-Za-z0-9_])@endverbatim(?![A-Za-z0-9_])", body
        ):
            print(f"  ✗ {path}:{line}  注释里有未配对的 @verbatim —— 同 @php,"
                  f"配对会跨过注释边界把后面的内容吞掉")
            errors += 1

        # ② 闭标记写成 Unicode 破折号(——}} / –}})而不是 ASCII `--}}`
        #    → 这条注释根本没有闭合,Blade 的非贪婪匹配会一路吃到**下一个** ASCII
        #    `--}}`,把中间整段正文当成注释吞掉 → 整页 500。
        #    实测踩过:手写「……拉开对比 ——}}」,em-dash 不是 ASCII 连字符,
        #    于是闭标记缺失,后面 2000 多字符的 HTML 被整段吞掉。
        if re.search(r"[—–−]\s*\}\}", body):
            print(f"  ✗ {path}:{line}  注释闭标记不是 ASCII `--}}`(尾部是 Unicode 破折号),"
                  f"这条注释不会闭合,后面正文会被整段吞掉")
            errors += 1

        # ② 堆叠式多行注释(每行各起一个 {{--):合法,但读起来像"这里还没结束",
        #    很容易在中间手滑写进一个闭标记 → 正是本工具抓不到的那种坑。给个提示。
        if multiline and OPEN in body:
            print(f"  ⚠ {path}:{line}  堆叠式多行注释(建议合并成一个注释块,降低写错闭标记的风险)")
            warnings += 1

        pos = end + len(CLOSE)

    return errors


def main(argv: list[str]) -> int:
    files: list[str] = []
    for g in (argv[1:] or DEFAULT_GLOBS):
        files.extend(glob.glob(g, recursive=True))
    files = sorted(set(files))

    if not files:
        print("没有匹配到 blade 文件(检查 glob;含特殊字符时记得加引号)")
        return 0

    errors = sum(scan_file(f) for f in files)
    print(f"\n  {len(files)} 个文件 · {errors} 个 error")
    if errors:
        print("  ⚠ 另:本工具**抓不到**注释里被写入闭标记的写法(见文件头),评审时请人工扫一眼。")
    else:
        print("  ✓ 通过")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))