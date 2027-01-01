import { readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'

/**
 * vite dev server 安全网关：拦截利用 vite import-glob 求值机制的 RCE 请求（本机 dev server 经 frp 暴露在公网，2026-12-19/20 被真实利用过 —— 一条 URL 就能在 node 侧执行任意命令，不需要磁盘上任何文件）
 * 关闭开关：web/.env 里写 SECURITY_GUARD=off（默认开启，仅本地排查时用）
 */

const BLOCKED_MARKERS = [
  'import.meta.glob', // import-glob 插件的求值入口
  'getbuiltinmodule', // process.getBuiltinModule('child_process')
  'execsync',
  'spawnsync',
]

// 合法的 node 内置模块桩：vite 把客户端的 `import 'fs'` 改写成 /@id/__vite-browser-external:fs，这种 id 是纯模块名，放行
const BUILTIN_EXTERNAL_PREFIX = '__vite-browser-external:'
const BUILTIN_EXTERNAL_ID = /^[A-Za-z0-9_$:.-]+$/

function safeDecode(url) {
  try {
    return decodeURIComponent(url)
  } catch {
    return url
  }
}

function isBlockedPath(rawPath) {
  // 先看原始串，再看解码后的串，防止 URL 编码绕过
  for (const candidate of [rawPath, safeDecode(rawPath)]) {
    const lower = candidate.toLowerCase()
    if (BLOCKED_MARKERS.some((marker) => lower.includes(marker))) return true
    if (lower.includes(BUILTIN_EXTERNAL_PREFIX)) {
      const id = candidate.slice(lower.indexOf(BUILTIN_EXTERNAL_PREFIX) + BUILTIN_EXTERNAL_PREFIX.length)
      if (!BUILTIN_EXTERNAL_ID.test(id)) return true
    }
  }
  return false
}

/**
 * ⚠️ 攻击者拿到 RCE 后会植入 `Nx_xxxx.html` 这种伪装成 404 页的 web shell（内联 `<script type="module">` 里带 import-glob payload）—— URL 上看不出异常，所以要查文件内容；root 与 public/ 两处都要看
 */
function hasMaliciousHtml(root, urlPath) {
  for (const base of [root, join(root, 'public')]) {
    const filePath = resolve(join(base, urlPath))
    // 防目录穿越：必须落在允许的根目录内
    if (filePath !== base && !filePath.startsWith(base + '/')) continue
    try {
      const content = readFileSync(filePath, 'utf8')
      const lower = content.toLowerCase()
      if (BLOCKED_MARKERS.some((marker) => lower.includes(marker))) return true
    } catch {
      // 读不到（不存在 / 无权限）→ 交给 vite 自己处理
    }
  }
  return false
}

export function securityGuard() {
  return {
    name: 'dev-server:security-guard',

    // configureServer 里直接注册的中间件会排在 vite 内部中间件之前 → 在模块 transform 之前拦截，恶意 JS 根本没机会被求值
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        if (req.headers.upgrade) return next()

        const rawUrl = req.url || ''
        const path = rawUrl.split('?')[0].split('#')[0]
        const blocked =
          isBlockedPath(path) ||
          (path.endsWith('.html') && hasMaliciousHtml(server.config.root, path))
        if (!blocked) return next()

        res.statusCode = 403
        res.setHeader('Content-Type', 'text/plain; charset=utf-8')
        res.end('[blocked] dev server 安全网关拦截了可疑请求\n')
        server.config.logger.warn(
          `[security-guard] 已拦截 ${req.socket.remoteAddress || '-'} → ${rawUrl.slice(0, 200)}`,
        )
      })
    },
  }
}
