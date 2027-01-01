#!/usr/bin/env bash
# build/blade-compile-lint.sh —— Blade 编译产物语法体检。
#
# ## 为什么需要它
#
# `php artisan view:cache` **只编译不断言语法**：编译产物里少一个 `endif`、
# 多吞一段正文，它照样「编译成功」，直到请求那个页面才 500。
#
# 静态扫描（build/blade-comment-lint.py）抓不到「注释闭标记写歪 → 正文被吞」
# 这一类 —— 因为扫描器看到的永远是「配对成功」的干净注释。
# 真正可靠的防线是**编译产物 lint**：注释吞正文必然破坏 PHP 结构，
# `php -l` 一扫就响。
#
# ## 实测踩过的一次
#
# 手写注释 `{{-- 开发者气泡用品牌浅底，跟买家的白底拉开对比 ——}}` ——
# 结尾用了 em-dash（U+2014）而不是 ASCII 连字符，闭标记 `--}}` 缺失。
# Blade 的非贪婪匹配一路吃到**下一个** ASCII `--}}`，
# 把后面 2000 多字符的 HTML（整个回复气泡 + endforeach）当成注释吞掉，
# 编译产物直接 ParseError → 工单详情页 500。
#
# ## 用法
#
# bash build/blade-compile-lint.sh
#
# 退出码 0 = 全部编译产物语法正确；1 = 有语法错误。

set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

echo "▸ 编译 blade 视图…"
php artisan view:clear > /dev/null 2>&1
CACHE_OUT=$(php artisan view:cache 2>&1)
if ! printf '%s' "$CACHE_OUT" | grep -q "cached successfully"; then
    echo "✗ view:cache 本身失败（blade 语法错误在编译期就会挂）"
    printf '%s\n' "$CACHE_OUT" | tail -20
    exit 1
fi

echo "▸ lint 编译产物…"
BAD=0
COUNT=0
for f in storage/framework/views/*.php; do
    [ -e "$f" ] || continue
    COUNT=$((COUNT + 1))
    OUT=$(php -l "$f" 2>&1 | grep -v "No syntax errors")
    if [ -n "$OUT" ]; then
        BAD=$((BAD + 1))
        echo "✗ $f"
        echo "$OUT" | sed 's/^/    /'
        # 反查是哪个 blade 编译出来的（文件尾有 PATH 注释）
        SRC=$(grep -oE '\*\*/PATH .* ENDPATH' "$f" | sed 's|\*\*/PATH ||; s| ENDPATH||')
        [ -n "$SRC" ] && echo "    ↳ 源文件：${SRC##*/}"
    fi
done

echo ""
if [ "$BAD" -gt 0 ]; then
    echo "✗ $BAD / $COUNT 个编译产物有语法错误"
    exit 1
fi

echo "✓ $COUNT 个编译产物语法全部正确"
exit 0
