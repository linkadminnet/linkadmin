#!/usr/bin/env bash
#
# 格式化 —— 一把跑完 **4 个仓**的 PHP + Blade/JS/CSS 规范化。
#
# 为什么要有这个脚本（2026-11-27）：
#   仓库拆成 4 个仓（框架 / 插件 / 引擎 / 附加）之后，格式化口径散落在 4 份 pint.json
#   + 2 份 .prettierrc 里 —— 谁改了哪份、哪份过期了，没人有谱。
#   本脚本把「跑一遍」变成一条命令，也是接 CI 的挂载点（`--check` 模式）。
#
# 用法：
#   bash build/format-code.sh                # 全部格式化（就地改写）
#   bash build/format-code.sh --check        # 只体检不改写（CI 用；有不合规 → exit 1）
#   bash build/format-code.sh --repo=addons  # 只处理某个仓
#   bash build/format-code.sh --verify       # 格式化后跑守门脚本（view:cache / blade lint）
#   bash build/format-code.sh --no-assets    # 只格式化 PHP，不碰 blade/js/css
#
# 仓的位置（可用环境变量覆盖）：
#   LINKADMIN_FRAMEWORK_PATH / LINKADMIN_ADDONS_PATH
#   LINKADMIN_ENGINE_PATH   / LINKADMIN_EXTRA_PATH
#
# ⚠️ 各仓是**独立 git 仓** → 格式化结果要分仓提交（别 `git add -A` 卷走别的会话的改动）。

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
# 本脚本住在框架仓的 build/ → 上一级就是框架仓根；工作区 = 框架仓的上一级（多仓工作区时）。
FRAMEWORK_DIR="${LINKADMIN_FRAMEWORK_PATH:-$(cd "${SCRIPT_DIR}/.." && pwd -P)}"
WORKSPACE="$(cd "${FRAMEWORK_DIR}/.." && pwd -P)"

ADDONS_DIR="${LINKADMIN_ADDONS_PATH:-${WORKSPACE}/linkadmin-addons}"
ENGINE_DIR="${LINKADMIN_ENGINE_PATH:-${WORKSPACE}/linkadmin-engine}"
# 同级目录里的其它仓**可以不存在** → 各 format_* 函数遇目录缺失一律跳过。
EXTRA_DIR="${LINKADMIN_EXTRA_PATH:-${WORKSPACE}/linkadmin-extra}"

MODE="write"
ONLY_REPO=""
DO_PHP=1
DO_ASSETS=1
DO_VERIFY=0

for arg in "$@"; do
    case "$arg" in
        --check)     MODE="check" ;;
        --write)     MODE="write" ;;
        --repo=*)    ONLY_REPO="${arg#--repo=}" ;;
        --php)       DO_PHP=1; DO_ASSETS=0 ;;
        --assets)    DO_PHP=0; DO_ASSETS=1 ;;
        --no-assets) DO_ASSETS=0 ;;
        --verify)    DO_VERIFY=1 ;;
        -h|--help)   awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "未知参数：${arg}（--help 看用法）" >&2; exit 2 ;;
    esac
done

# ── 工具定位 ───────────────────────────────────────────────────────────
# Pint：优先用本仓自带的 vendor/bin/pint（引擎仓没装依赖 → 借框架仓的）
find_pint() {
    local dir="$1"
    if [ -x "${dir}/vendor/bin/pint" ]; then
        echo "${dir}/vendor/bin/pint"
    elif [ -x "${FRAMEWORK_DIR}/vendor/bin/pint" ]; then
        echo "${FRAMEWORK_DIR}/vendor/bin/pint"
    else
        echo ""
    fi
}

# Prettier：统一用**框架仓**的 node_modules（工具链中枢）。
PRETTIER="${FRAMEWORK_DIR}/node_modules/.bin/prettier"

if [ "${DO_ASSETS}" -eq 1 ] && [ ! -x "${PRETTIER}" ]; then
    echo "FATAL: 找不到 prettier —— 先在框架仓装依赖：cd ${FRAMEWORK_DIR} && npm install" >&2
    exit 2
fi

# ── node_modules 软链 ───────────────────────────────────────────────────
# Prettier 的**插件是按 cwd 解析的** —— 在插件仓里跑 prettier，它会在插件仓的
# node_modules 里找 prettier-plugin-blade。插件仓本身不装 npm 依赖，于是报
# 「Cannot find package 'prettier-plugin-blade'」。
#
# 解法：**软链**一份 node_modules 过去（本地便利，不入库）。
ensure_node_modules_link() {
    local dir="$1"
    [ -d "${dir}" ] || return 0
    # 已经是可用的软链/目录 → 什么都不做
    if [ -e "${dir}/node_modules/prettier-plugin-blade" ]; then
        return 0
    fi
    # 死链（目标仓还没装依赖）→ 先删掉
    if [ -L "${dir}/node_modules" ] && [ ! -e "${dir}/node_modules" ]; then
        rm -f "${dir}/node_modules"
    fi
    [ -e "${dir}/node_modules" ] && return 0
    ln -s "../$(basename "$FRAMEWORK_DIR")/node_modules" "${dir}/node_modules" 2>/dev/null \
        && echo "  ↪ 已建 node_modules 软链：${dir}/node_modules → ../$(basename "$FRAMEWORK_DIR")/node_modules"
    return 0
}

if [ "${DO_ASSETS}" -eq 1 ]; then
    ensure_node_modules_link "${ADDONS_DIR}"
    ensure_node_modules_link "${EXTRA_DIR}"
fi

FAILED=0
declare -a SUMMARY=()

banner() { printf '\n\033[1m── %s ──\033[0m\n' "$1"; }
record() { SUMMARY+=("$1|$2"); [ "$2" -ne 0 ] && FAILED=1; return 0; }

# ── PHP：Pint ───────────────────────────────────────────────────────────
# pint v1.18 的输出是 JSON —— 直接甩到终端没法看，这里压成紧凑摘要。
pint_summary() {
    python3 "${SCRIPT_DIR}/_pint_summary.py" 2>/dev/null || cat
}

format_php() {
    local label="$1" dir="$2"
    [ -d "${dir}" ] || { echo "跳过 ${label}（目录不存在：${dir}）"; record "${label} php" 0; return 0; }
    local pint; pint="$(find_pint "${dir}")"
    if [ -z "${pint}" ]; then
        echo "跳过 ${label}（找不到 pint）"
        record "${label} php" 0
        return 0
    fi
    banner "${label} · PHP (Pint)"
    local out rc
    if [ "${MODE}" = "check" ]; then
        out="$( cd "${dir}" && "${pint}" --test 2>&1 )"; rc=$?
    else
        out="$( cd "${dir}" && "${pint}" 2>&1 )"; rc=$?
    fi
    printf '%s\n' "${out}" | pint_summary
    [ "${rc}" -ne 0 ] && { record "${label} php" 1; return 0; }
    record "${label} php" 0
}

# ── 前端资产：Prettier ─────────────────────────────────────────────────
# ⚠️ 目标路径是**白名单**，不是黑名单：
#    插件仓里一半的 JS/CSS 是 vendored 上游库（tinymce / ueditor / ckeditor5 /
#    uniapp 前端 / 生成的图标子集）—— 碰了就是「改坏别人的代码」。
format_assets() {
    local label="$1" dir="$2"; shift 2
    [ -d "${dir}" ] || { echo "跳过 ${label}（目录不存在：${dir}）"; record "${label} assets" 0; return 0; }
    local patterns=("$@")
    [ ${#patterns[@]} -eq 0 ] && return 0

    banner "${label} · Blade / JS / CSS (Prettier)"

    if [ "${MODE}" = "check" ]; then
        # ⚠️ cwd = 目标仓 → prettier 才会读到**那个仓**的 .prettierrc / .prettierignore
        ( cd "${dir}" && "${PRETTIER}" --check "${patterns[@]}" ) \
            || { record "${label} assets" 1; return 0; }
        record "${label} assets" 0
        return 0
    fi

    # ── 写模式：**收敛性保护** ────────────────────────────────────────
    # 两个坑：
    # ① prettier-plugin-blade 3.3.3 在文件里有 `{{ }}`（Blade 回显）落在 `<script>`
    #    正文里时，**每次格式化都会把该 echo 之后的 JS 再缩进一级** → 永远格式化不完。
    # ② 但有些元素（`<a>` 带长属性列表那种）**需要跑两遍**才收敛 —— 第一遍把
    #    `>` 拉到最后一个属性后面，第二遍才定型。
    #
    # 所以：**反复跑到不动点**（最多 5 遍），仍不收敛的才是真·不收敛 →
    # **还原快照**并报告（绝不留下半漂移状态）。
    local snap; snap="$(mktemp -d)"
    local changed
    changed="$( cd "${dir}" && "${PRETTIER}" --list-different "${patterns[@]}" 2>/dev/null )"
    if [ -n "${changed}" ]; then
        ( cd "${dir}" && printf '%s\n' "${changed}" | tar -cf "${snap}/orig.tar" -T - 2>/dev/null )
    fi

    local remaining="" n_remaining=0 pass=0
    for pass in 1 2 3 4 5; do
        ( cd "${dir}" && "${PRETTIER}" --write "${patterns[@]}" ) >/dev/null 2>&1
        remaining="$( cd "${dir}" && "${PRETTIER}" --list-different "${patterns[@]}" 2>/dev/null )"
        n_remaining="$(printf '%s\n' "${remaining}" | command grep -c . || true)"
        [ "${n_remaining}" -eq 0 ] && break
    done

    if [ "${n_remaining}" -gt 0 ]; then
        echo "  ⚠ ${n_remaining} 个文件 prettier 跑满 5 遍**仍不收敛**（Blade 回显落在 <script> 正文里）："
        printf '%s\n' "${remaining}" | command grep . | head -20 | sed 's/^/      /'
        [ "${n_remaining}" -gt 20 ] && echo "      …"
        echo "    → 已从快照**还原**（不留下半漂移状态）；修法：把 \`{{ \$x }}\` 改成 \`@json(\$x)\`"
        # 还原快照里的这些文件
        if [ -f "${snap}/orig.tar" ]; then
            ( cd "${dir}" && tar -xf "${snap}/orig.tar" $(printf '%s\n' "${remaining}" | command grep . | tr '\n' ' ') 2>/dev/null )
        fi
        record "${label} assets" 1
    else
        record "${label} assets" 0
    fi
    rm -rf "${snap}"
}

want() {
    [ -z "${ONLY_REPO}" ] && return 0
    [ "${ONLY_REPO}" = "$1" ]
}

echo "格式化 —— 工作区 ${WORKSPACE}"
echo "模式：${MODE}$( [ "${DO_ASSETS}" -eq 0 ] && echo '（仅 PHP）' )$( [ "${DO_PHP}" -eq 0 ] && echo '（仅前端资产）' )"

# ── 框架仓 ─────────────────────────────────────────────────────────────
if want framework; then
    if [ "${DO_PHP}" -eq 1 ]; then
        format_php "framework" "${FRAMEWORK_DIR}"
    fi
    if [ "${DO_ASSETS}" -eq 1 ]; then
        format_assets "framework" "${FRAMEWORK_DIR}" \
            "resources/views/**/*.blade.php" \
            "resources/js/**/*.js" \
            "public/static/admin/**/*.js" \
            "public/static/web/**/*.js"
    fi
fi

# ── 插件仓 ─────────────────────────────────────────────────────────────
if want addons; then
    if [ "${DO_PHP}" -eq 1 ]; then
        format_php "addons" "${ADDONS_DIR}"
    fi
    if [ "${DO_ASSETS}" -eq 1 ]; then
        format_assets "addons" "${ADDONS_DIR}" \
            "*/resources/views/**/*.blade.php" \
            "*/public/admin/mods/**/*.js" \
            "*/public/web/mods/**/*.js" \
            "*/public/admin/css/*.css" \
            "*/public/web/css/*.css"
    fi
fi

# ── 引擎仓 ─────────────────────────────────────────────────────────────
if want engine; then
    if [ "${DO_PHP}" -eq 1 ]; then
        format_php "engine" "${ENGINE_DIR}"
    fi
fi

# ── 附加仓（tools / tests / docs / memory）──────────────────────────────
if want extra; then
    if [ "${DO_PHP}" -eq 1 ]; then
        format_php "extra" "${EXTRA_DIR}"
    fi
    if [ "${DO_ASSETS}" -eq 1 ]; then
        format_assets "extra" "${EXTRA_DIR}" "tools/**/*.mjs"
    fi
fi

# ── 守门验证（可选）────────────────────────────────────────────────────
if [ "${DO_VERIFY}" -eq 1 ] && [ "${MODE}" = "write" ]; then
    if [ -f "${FRAMEWORK_DIR}/artisan" ]; then
        banner "守门验证 · 框架仓"
        ( cd "${FRAMEWORK_DIR}" && php artisan view:cache ) || FAILED=1
        ( cd "${FRAMEWORK_DIR}" && python3 build/blade-comment-lint.py ) || FAILED=1
        ( cd "${FRAMEWORK_DIR}" && bash build/blade-compile-lint.sh ) || FAILED=1
    fi
fi

echo
echo "=============================================================="
for row in "${SUMMARY[@]}"; do
    label="${row%%|*}"
    code="${row##*|}"
    if [ "${code}" -eq 0 ]; then
        printf '  ✓ %s\n' "${label}"
    else
        printf '  ✗ %s\n' "${label}"
    fi
done
echo "=============================================================="

if [ "${FAILED}" -ne 0 ]; then
    echo "RESULT: 有未通过项 ❌"
else
    echo "RESULT: 全部通过 ✅"
fi
exit "${FAILED}"
