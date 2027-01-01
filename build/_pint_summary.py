#!/usr/bin/env python3
"""把 `pint --test` 的 JSON 输出压成紧凑摘要。

pint v1.18 的输出是一整条 JSON（几十万字符），直接甩到终端没法看。
本脚本从 stdin 读 JSON，往 stdout 写人类可读的摘要。

用法：pint --test | python3 build/_pint_summary.py
"""

from __future__ import annotations

import json
import sys

MAX_SHOWN = 60


def main() -> int:
    raw = sys.stdin.read().strip()
    if not raw:
        print("  (pint 无输出)")
        return 0

    try:
        data = json.loads(raw)
    except json.JSONDecodeError:
        # 非 JSON（老版本 pint 的表格输出）→ 原样透传
        print(raw)
        return 0

    if data.get("result") == "ok":
        print("  ✓ 全部合规")
        return 0

    files = data.get("files", [])
    print(f"  ⚠ {len(files)} 个文件不合规：")
    for item in files[:MAX_SHOWN]:
        path = item.get("path", "?")
        fixers = ", ".join(item.get("fixers", []))
        print(f"      {path}  ({fixers})")
    if len(files) > MAX_SHOWN:
        print(f"      … 另有 {len(files) - MAX_SHOWN} 个")
    return 0


if __name__ == "__main__":
    sys.exit(main())
