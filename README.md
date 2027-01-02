<br />
<div align="center">
    <h1 style="font-size: 36px;color: #18202e;font-weight: 600;margin: 0 0 6px 0;">LinkAdmin</h1>
    <p style="font-size: 17px;color: #6a8bad;margin-bottom: 10px;">基于 Laravel 13 的模块化后台 + 用户端 + 开放接口三端一体框架</p>
    <a href="https://linkadmin.cn/demo" target="_blank">在线演示</a> |
    <a href="https://linkadmin.cn/docs" target="_blank">文档</a> |
    <a href="https://linkadmin.cn/addon" target="_blank">插件市场</a> |
    <a href="https://github.com/linkadminnet/linkadmin" target="_blank">GitHub 仓库</a>
</div>
<br />
<p align="center">
    <a href="https://laravel.com/" target="_blank">
        <img src="https://img.shields.io/badge/Laravel-13.31-blue?color=91aac3&labelColor=439EFD" alt="Laravel">
    </a>
    <a href="https://www.php.net/" target="_blank">
        <img src="https://img.shields.io/badge/PHP-%3E%3D%208.4-brightgreen?color=91aac3&labelColor=439EFD" alt="PHP">
    </a>
    <a href="https://www.mysql.com/" target="_blank">
        <img src="https://img.shields.io/badge/MySQL-%3E%3D%205.7-blue?color=91aac3&labelColor=439EFD" alt="MySQL">
    </a>
    <a href="https://tailwindcss.com/" target="_blank">
        <img src="https://img.shields.io/badge/Tailwind-4.3.3-brightgreen?color=91aac3&labelColor=439EFD" alt="Tailwind">
    </a>
    <a href="https://preline.com/" target="_blank">
        <img src="https://img.shields.io/badge/Preline-UI%20v5-blue?color=91aac3&labelColor=439EFD" alt="Preline">
    </a>
    <a href="https://vite.dev/" target="_blank">
        <img src="https://img.shields.io/badge/Vite-7-brightgreen?color=91aac3&labelColor=439EFD" alt="Vite">
    </a>
    <a href="./LICENSE" target="_blank">
        <img src="https://img.shields.io/badge/License-Apache2.0-blue?color=91aac3&labelColor=439EFD" alt="license">
    </a>
</p>

<br>
<div align="center">
  <img src="https://cos.linkadmin.cn/public/screenshots/admin-shell.png" />
</div>
<br>

## 介绍

🌈 基于 `Laravel 13` + `PHP 8.4` + `MySQL` + `Tailwind CSS 4` + `Preline UI 5` 的后台管理系统，完整提供**后台 / 用户端 / 开放接口**三端源码，开箱即用，无需授权即可免费商用。

框架层只放横切能力（鉴权 / 上传 / 审计 / 菜单 / 配置 / RBAC），业务能力全部下沉到**插件** —— 插件可装可卸、可发市场，**框架对业务零反向依赖**。

## 主要特性

- **🚀 插件化架构** —— 插件引擎抽成独立 composer 包 `linkadmin/linkadmin-engine`，负责插件的发现 / 装载 / 生命周期 / 市场对接；插件仓现存 **53 个插件**（支付 / 公众号 / 小程序 / 云存储 / 短信 / 编辑器 / AI / CMS / 商城 …），`composer require` 就能装。

- **🔀 三端一体** —— 后台（`/admin`）、用户端（`/`）、开放接口（`/api`）三端路由**可独立开关**（`.env` 一个变量），另有跨端「一键登录」。

- **🔐 RBAC 三级模型** —— 后台侧「角色 + 规则树」、前台侧「用户组 + 规则树」；**规则名 = 路由名**，**上级角色 = 权限上限**，授权判定一律在域内完成。

- **🧱 少即是多** —— 框架只提供必不可少的横切能力，业务代码一律进插件；框架 view / controller **不得**反向 `use Addons\...`，业务通过 Blade `@stack` / Event / Registry / 契约接口接入。

- **📦 安装向导** —— 4 个界面阶段、12 个执行步骤（功能选配 → 环境预检 → 站点配置 → 执行安装），全程页面操作，装完即可用。

- **🔌 开放接口是第三个身份域** —— `api` guard 只认 token（落库可吊销、可过期），与浏览器的 session 登录态完全无关。

- **📄 全站一条响应信封** —— 三端 JSON 一律 `{code, message, data}`，**HTTP 恒 200**，成败只看 `code`。

- **🎨 流行且稳定的技术栈** —— 前端 Blade 渲染、无 SPA 框架，`Tailwind CSS 4` + `Preline UI 5` + `Tabler Icons` + `Tabulator` + `Chart.js`，Vite 7 打包；框架与插件的 CSS **各自编译**，改插件不动框架产物。

## 安装使用

三种装法，任选其一。

### 一、克隆项目

```bash
git clone https://github.com/linkadminnet/linkadmin
cd linkadmin
composer install
php artisan addon:bootstrap      # 取回安装向导
```

### 二、一步到位

```bash
composer create-project linkadmin/linkadmin
cd linkadmin
```

> 依赖和安装向导都自动搞定。

### 三、纯 artisan（不装向导）

服务器部署 / 市场不可达时用：

```bash
cp .env.example .env && php artisan key:generate
# 改 .env：DB_* / INSTALL_COMPLETED=true

php artisan migrate --force           # 建表
php artisan db:seed --force           # 规则 + 设置
php artisan system:rbac-sync --roles  # 内置角色 / 用户组
php artisan storage:link              # 公开附件直出
```

框架没有建账号的命令，用 tinker 建一条（需 dev 依赖）：

```bash
php artisan tinker --execute="
\$role = \App\Common\Models\AdminRole::where('name', '管理员')->first();
\$admin = \App\Common\Models\Admin::updateOrCreate(['username' => 'admin'], ['password' => \Illuminate\Support\Facades\Hash::make('你的口令'), 'nickname' => 'Administrator', 'status' => 1, 'password_changed_at' => now()]);
\App\Common\Models\AdminRoleAssign::firstOrCreate(['admin_id' => \$admin->id, 'role_id' => \$role->id], ['created_aid' => \$admin->id]);
"
```

### 起服务

```bash
php artisan serve
```

| 装法 | 打开 |
| --- | --- |
| 一 / 二 | [http://127.0.0.1:8000/install](http://127.0.0.1:8000/install)（向导 4 步） |
| 三 | [http://127.0.0.1:8000/admin](http://127.0.0.1:8000/admin)（上面建的账号） |

> 前端产物已入库，不用 `npm install`。
> `.env` 由安装向导生成（数据库 / 管理员 / 站点名 / APP_KEY），**没有内置默认口令**。
> 地区数据不随包发布，要用「地区选择器」得自备 CSV（`database/seeders/data/README.md`）。

## 联系我们

- [在线演示](https://linkadmin.cn/demo)
- [文档](https://linkadmin.cn/docs)
- [插件市场](https://linkadmin.cn/addon)
- [GitHub 仓库](https://github.com/linkadminnet/linkadmin)

<table>
  <tr>
    <td align="center" width="50%">
      <img src="https://cos.linkadmin.cn/public/linkadmin-qq.jpg" width="220" alt="LinkAdmin QQ 交流群二维码">
      <br><br>
      <b>QQ 交流群</b><br>
      <sub>扫码进群 · 技术交流 / 需求接龙 / 插件共创</sub>
    </td>
    <td align="center" width="50%">
      <img src="https://cos.linkadmin.cn/public/linkadmin-wechat.jpg" width="220" alt="LinkAdmin 微信公众号二维码">
      <br><br>
      <b>微信公众号</b><br>
      <sub>扫码关注 · 版本动态 / 使用教程 / 插件上新</sub>
    </td>
  </tr>
</table>

## 项目预览

| 后台 | 用户端 |
| --- | --- |
| ![后台登录](https://cos.linkadmin.cn/public/screenshots/admin-login.png) | ![用户端首页](https://cos.linkadmin.cn/public/screenshots/web-home.png) |
| ![控制台](https://cos.linkadmin.cn/public/screenshots/admin-dashboard.png) | ![用户端登录](https://cos.linkadmin.cn/public/screenshots/web-login.png) |
| ![插件管理](https://cos.linkadmin.cn/public/screenshots/admin-marketplace.png) | ![个人设置](https://cos.linkadmin.cn/public/screenshots/web-settings.png) |
| ![权限规则](https://cos.linkadmin.cn/public/screenshots/admin-rule.png) | ![系统设置](https://cos.linkadmin.cn/public/screenshots/admin-setting.png) |

## 特别鸣谢

- 💕 感谢巨人提供肩膀，排名不分先后
- [Laravel](https://laravel.com/)
- [Tailwind CSS](https://tailwindcss.com/) · [Preline UI](https://preline.com/)
- [Tabler Icons](https://tabler.io/icons) · [Tabulator](https://tabulator.info/) · [Chart.js](https://www.chartjs.org/)
- [Vite](https://vite.dev/) · [Composer](https://getcomposer.org/)

## 版权信息

🔐 LinkAdmin 遵循 **Apache 2.0** 开源协议发布（[`LICENSE`](./LICENSE)）。

- ✅ 允许个人和企业直接商用、修改、二次开发、外包、私有化部署。
- ✅ 允许自由复制、修改、增删源码，衍生作品可以闭源分发。
- ⚠️ 约束：请保留原项目 `LICENSE` 文件；若需开源衍生作品，请在 `README` 的显著位置添加本仓库链接。
- ❌ 禁止冒充自有开源项目对外分发售卖；禁止擅自使用本项目商标、产品名、品牌名。
