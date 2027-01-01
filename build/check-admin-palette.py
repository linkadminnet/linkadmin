#!/usr/bin/env python3
"""守门：框架 admin 视图 / 共享组件 / 框架 mod / 共享 shared JS / admin 端 JS 里**不许再出现中性色与蓝色的硬编码色阶**。

用法：python3 build/check-admin-palette.py   （有违规 → 退出码 1）

为什么只查中性色和蓝色：
- 中性色（slate / gray / zinc / neutral）与蓝色（blue）必须走设计 token（text-fg / text-muted / bg-surface /
  border-line / primary …）—— 写死的话换主题色板不跟着变，暗色模式下是白底深字。
- 语义色（emerald / amber / rose …）是状态色，允许写死，但应当成对带 `dark:` 变体（本脚本不查这一条）。

白名单是「刻意写死」的用法：深色 hero 上的浅字、遮罩 / 深色 tooltip、头像渐变、复选框描边。
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
SCOPES = [
    "resources/views/admin",
    "resources/views/components",
    "public/static/admin/mods",
    # ⚠️ **resources/js/admin 必须也在列** —— 列表页那批 JS（crud-table / export / formatter …）
    #    搬进 admin/crud/ 后就不再落在 resources/js/shared 下；漏掉这个 scope → 它们**静默逃出本守卫**。
    "resources/js/shared",
    "resources/js/admin",
]
# 插件的 admin 侧（addons/ 在框架仓里是软链 / gitignored，没有就跳过）
ADDON_SCOPES = ["addons/*/resources/views/admin", "addons/*/public/admin"]
TOKEN = re.compile(
    r"(?<![\w:/-])((?:[a-z][a-z0-9-]*:)*)(bg|text|border|divide|ring|outline|placeholder|file|shadow|from|via|to)"
    r"-(slate|gray|zinc|neutral|blue)(?:-(\d{2,3}))?(?:/(\d{1,3}))?(?![\w/-])"
)
# (属性, 色, 色阶) —— 忽略 hover:/focus: 等变体前缀
ALLOW = {
    ("text", "slate", "300"), ("text", "slate", "200"), ("text", "slate", "100"),  # 深色底上的浅字 / 占位破折号
    ("bg", "slate", "900"), ("border", "slate", "700"), ("border", "slate", "800"),  # 遮罩、深色 tooltip
    ("border", "slate", "500"),  # 复选框 / 单选框描边（对齐 Preline 官方）
    ("from", "slate", "900"), ("to", "blue", "900"),  # 未登录页（登录 / 找回 / 重置 / 登出确认）深色渐变 hero
    ("from", "blue", "500"),  # 头像渐变（与 AddonIconPalette 逐字一致）
}


# 按文件放行：这些页面恒为深色主题（不跟后台亮 / 暗切换），颜色刻意写死
ALLOW_FILES = {
    "addons/login-themed-dark/resources/views/admin/login/index.blade.php",
}


def is_comment_line(stripped):
    return stripped.startswith(("{{--", "//", "*", "/*", "<!--"))


def scan(path):
    hits = []
    in_blade_comment = in_block_comment = False
    for no, line in enumerate(path.read_text(encoding="utf-8").split("\n"), 1):
        stripped = line.strip()
        if in_blade_comment:
            in_blade_comment = "--}}" not in stripped
            continue
        if in_block_comment:
            in_block_comment = "*/" not in stripped
            continue
        if stripped.startswith("{{--") and "--}}" not in stripped:
            in_blade_comment = True
            continue
        if stripped.startswith("/*") and "*/" not in stripped:
            in_block_comment = True
            continue
        if is_comment_line(stripped):
            continue
        for m in TOKEN.finditer(line):
            if (m.group(2), m.group(3), m.group(4)) not in ALLOW:
                hits.append((no, m.group(0)))
    return hits


def main():
    bad = 0
    bases = [ROOT / scope for scope in SCOPES]
    for pattern in ADDON_SCOPES:
        bases += sorted(ROOT.glob(pattern))
    for base in bases:
        if not base.is_dir():
            continue
        for path in sorted(base.rglob("*")):
            if not path.is_file() or path.suffix not in (".php", ".js"):
                continue
            if path.relative_to(ROOT).as_posix() in ALLOW_FILES:
                continue
            for no, token in scan(path):
                bad += 1
                print(f"{path.relative_to(ROOT)}:{no}  {token}")
    if bad:
        print(f"\n✗ {bad} 处硬编码色阶 —— 改成设计 token（见 resources/css/theme/admin.css）")
        return 1
    print("✓ 框架与插件的 admin 侧都没有中性色 / 蓝色硬编码色阶")
    return 0


if __name__ == "__main__":
    sys.exit(main())
