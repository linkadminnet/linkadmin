#!/usr/bin/env node
/**
 * README 截图 —— 用真浏览器（Chrome + CDP）跑一遍页面并截图
 *
 * 登录靠读 cache 里的验证码答案（`captcha:<form_token>` → text）——
 * 本地开发环境专用，不走图形识别。
 *
 * ⚠️ 产物默认落在**框架仓外的独立目录** `repo/screenshots/`（框架仓里 `preview` 是软链
 * → 指向它）—— 图片实体不进任何 git 仓，方便整体 rsync 到别处。
 *
 * ⚠️ **用户端三张（首页 / 登录 / 账户设置）要的是「纯系统框架」的样子** —— 插件会往
 *    web 顶栏与用户中心侧栏注入自己的东西（center 的导航、用户中心、订单…），
 *    拍前必须先停掉全部插件，拍完再恢复：
 *      php artisan addon:disable <插件名>   # 逐个停
 *      php artisan addon:enable  <插件名>   # 拍完恢复
 *    后台的图反之 —— 侧栏菜单越满越能体现「插件化」，所以**后台那批要在插件全开时拍**。
 *
 * 用法: node build/screenshot-readme.mjs <baseUrl> [outDir]
 */
import { spawn, execSync } from 'node:child_process'
import { existsSync, mkdirSync, writeFileSync } from 'node:fs'
import { setTimeout as sleep } from 'node:timers/promises'

const BASE = (process.argv[2] || 'http://127.0.0.1:8790').replace(/\/$/, '')
const OUT = process.argv[3] || '../screenshots'   // ← repo/screenshots/（框架仓外，不进 git）
const CDP_PORT = 9481
const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'

// 账号口令 —— 默认值只适合本地演示库；库里口令不同时用环境变量覆盖
const ACCOUNT = process.env.SHOT_ACCOUNT || 'admin'
const PASSWORD = process.env.SHOT_PASSWORD || '123456'

mkdirSync(OUT, { recursive: true })

/** 从 cache 里读验证码答案（按 form_token 精确取，避免被别的挑战覆盖）。 */
function captchaAnswer(formToken) {
    const out = execSync(
        `php artisan tinker --execute="echo \\Cache::store(null)->get('captcha:${formToken}')['text'] ?? '';"`,
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }
    )
    // tinker 会带额外的提示行 → 取最后一个非空行
    const lines = out.split('\n').map((l) => l.trim()).filter(Boolean)
    return lines[lines.length - 1] || ''
}

/** 取登录页的 CSRF token 与验证码 form_token。 */
function loginTokens(url) {
    const html = execSync(`curl -s -c /tmp/shot-cdp.jar "${url}"`, { encoding: 'utf8', maxBuffer: 1 << 24 })
    const pick = (name) => {
        const m = html.match(new RegExp(`name="${name}"[^>]*value="([^"]*)"`)) ||
                  html.match(new RegExp(`value="([^"]*)"[^>]*name="${name}"`))
        return m ? m[1] : ''
    }
    return { csrf: pick('_token'), formToken: pick('captcha_form_token') }
}

const chrome = spawn(CHROME, [
    '--headless=new',
    `--remote-debugging-port=${CDP_PORT}`,
    '--hide-scrollbars',
    '--no-first-run',
    '--no-default-browser-check',
    '--user-data-dir=/tmp/shot-cdp-profile',
    'about:blank',
], { stdio: 'ignore', detached: true })

process.on('exit', () => { try { process.kill(-chrome.pid) } catch {} })

async function cdpTargets() {
    for (let i = 0; i < 40; i++) {
        try {
            const r = await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)
            const list = await r.json()
            const page = list.find((t) => t.type === 'page')
            if (page) return page
        } catch {}
        await sleep(250)
    }
    throw new Error('CDP 没起来')
}

const target = await cdpTargets()
const ws = new WebSocket(target.webSocketDebuggerUrl)
await new Promise((res) => (ws.onopen = res))

let msgId = 0
const pending = new Map()
ws.onmessage = (e) => {
    const m = JSON.parse(e.data)
    if (m.id && pending.has(m.id)) {
        const { resolve, reject } = pending.get(m.id)
        pending.delete(m.id)
        m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result)
    }
}
function send(method, params = {}) {
    const id = ++msgId
    return new Promise((resolve, reject) => {
        pending.set(id, { resolve, reject })
        ws.send(JSON.stringify({ id, method, params }))
    })
}

await send('Page.enable')
await send('Network.enable')
await send('Runtime.enable')
await send('Emulation.setDeviceMetricsOverride', {
    width: 1440, height: 900, deviceScaleFactor: 2, mobile: false,
})

async function goto(url, waitMs = 2600) {
    await send('Page.navigate', { url })
    await sleep(waitMs)
}

/** 执行页面 JS（用于填表 / 提交）。 */
async function evaluate(expr) {
    const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true })
    return r.result?.value
}

async function shoot(name, { full = false } = {}) {
    if (full) {
        const m = await send('Page.getLayoutMetrics')
        const h = Math.min(Math.ceil(m.cssContentSize.height), 2400)
        await send('Emulation.setDeviceMetricsOverride', {
            width: 1440, height: h, deviceScaleFactor: 2, mobile: false,
        })
        await sleep(700)
    }
    const { data } = await send('Page.captureScreenshot', { format: 'png' })
    writeFileSync(`${OUT}/${name}.png`, Buffer.from(data, 'base64'))
    const url = await evaluate('location.pathname')
    console.log(`  ✓ ${name}.png  (${url})`)
    if (full) {
        await send('Emulation.setDeviceMetricsOverride', {
            width: 1440, height: 900, deviceScaleFactor: 2, mobile: false,
        })
        await sleep(300)
    }
}

// ── 登录（后台 / 用户端通用）─────────────────────────────────
/**
 * 浏览器里读 form_token → 回 Node 查 cache 拿答案 → 再填回浏览器 → 提交。
 * ⚠️ form_token 必须取**浏览器当前页面**那份 —— 另开 curl 拿到的 token 与页面里的不是同一个。
 */
async function login(area, url) {
    await goto(url, 2600)
    const formToken = await evaluate(
        `(document.querySelector('[name="captcha_form_token"]') || {}).value || ''`
    )
    if (!formToken) throw new Error(`${area}：页面里没有 captcha_form_token`)
    const answer = captchaAnswer(formToken)
    console.log(`  ${area} 验证码 = ${answer}`)
    if (!answer) throw new Error(`${area}：cache 里查不到验证码答案`)

    await evaluate(`
        (() => {
            const set = (n, v) => { const el = document.querySelector('[name="' + n + '"]'); if (el) el.value = v; };
            set('login', '${ACCOUNT}');
            set('password', '${PASSWORD}');
            // ⚠️ captcha_token 是**可见的答案输入框**（只填字符）；key 在隐藏字段 captcha_form_token 里，服务端拼成 key:answer
            set('captcha_token', '${answer}');
            const f = document.querySelector('form[action*="/login"]') || document.querySelector('form');
            // ⚠️ 必须 requestSubmit() —— form.submit() **不触发** submit 事件 → 页面的 AJAX 提交拦截器不会跑 → 浏览器原生提交 → 后端回 JSON，页面停在登录页
            f.requestSubmit();
            return true;
        })()
    `)
    await sleep(3400)
    const path = await evaluate('location.pathname')
    console.log(`  ${area} 登录后 → ${path}`)
    if (path.includes('/login')) {
        const diag = await evaluate(`JSON.stringify({
            body: document.body.innerText.slice(0, 300),
            url: location.href,
            hasForm: !!document.querySelector('form'),
            caps: (document.querySelector('[name="captcha_token"]') || {}).value || '',
        })`)
        throw new Error(`${area} 登录失败：${diag}`)
    }
}

const SHOTS = [
    ['admin-login',       '/admin/login',                 { wait: 2400, noLogin: true }],
    ['admin-shell',       '/admin',                       { wait: 3800 }],
    ['admin-dashboard',   '/admin/dashboard',             { wait: 3600 }],
    ['admin-marketplace', '/admin/marketplace/market',    { wait: 3400 }],
    ['admin-rule',        '/admin/rule',                  { wait: 3400 }],
    ['admin-setting',     '/admin/setting',               { wait: 3400 }],
    ['admin-log',         '/admin/log',                   { wait: 3400 }],
    ['web-login',         '/login',                       { wait: 2400, noLogin: true }],
    ['web-home',          '/',                            { wait: 3400 }],
    ['web-settings',      '/user/settings',               { wait: 3400 }],
]

// 先把要匿名访问的页截了（登录态还没建立）
console.log('匿名页：')
for (const [name, path, opt] of SHOTS.filter((s) => s[2].noLogin)) {
    await goto(`${BASE}${path}`, opt.wait)
    await shoot(name)
}

console.log('后台登录：')
await login('后台', `${BASE}/admin/login`)

console.log('后台页：')
for (const [name, path, opt] of SHOTS.filter((s) => !s[2].noLogin && s[1].startsWith('/admin'))) {
    await goto(`${BASE}${path}`, opt.wait)
    await shoot(name)
}

console.log('用户端登录：')
await login('用户端', `${BASE}/login`)

console.log('用户端页：')
for (const [name, path, opt] of SHOTS.filter((s) => !s[2].noLogin && !s[1].startsWith('/admin'))) {
    await goto(`${BASE}${path}`, opt.wait)
    await shoot(name)
}

console.log('完成')
process.exit(0)
