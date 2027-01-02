<p align="center"><img src="web/favicon.png" width="96" height="96" alt="ListenWrite"></p>

# ListenWrite · 默写史记

<p align="center">班级默写 + 班级史记 · 本地部署 · Web + Android</p>

班级默写 + 班级史记应用。本仓库为 **monorepo**，包含 Web 端（PHP 后端 + 浏览器前端）与 APP 端（Flutter Android 客户端）。

- **APP 名称**：ListenWrite　**Android 包名**：`billspace.listenwrite.flutter`　**当前版本**：`2.5.3`　**Web 版本**：`2.7.0`
- 历史版本与更新说明见 GitHub Releases 与 Web 端 `data/app_versions.json`
- **开源协议**：[GPL-3.0](LICENSE)
- **本应用为本地运行设计**：原线上服务器已下线，请在本地电脑启动服务，内网设备通过局域网访问。

## 功能亮点（2.7.0 / APP 2.5.3 · 元旦大版本 + 讲题白板）

- **2.7.0 新增 · 讲题白板**：接入 jiangti-whiteboard-v2 手绘讲题白板（Web 端）：图集首页 + 板书讲题、轮盘、函数/几何画板、草稿/配图浮窗、导出 PNG；顶部只保留 ListenWrite 统一状态栏（返回/班级名/公告/超级霸屏，讲题中返回先保存回图集、再返回班级主页，进入讲题与返回图集均触发超级霸屏），消息提示与弹窗沿用站点统一风格；板书、批注、草稿浮窗与配图笔迹均随卡片保存；数据按班级存 `whiteboard.json` + `whiteboard_uploads/`；AI 识题沿用管理员后台给本班配置的 AI（服务端调用，前端不接触密钥）；白板图集改瀑布流并并入主页全局搜索（搜 AI 转化后的题干，点击跳转高亮定位，用户操作后自动取消高亮）；原白板设置迁移至班级设置（新增「AI与智能展示」只读状态/可用功能分区与「讲题白板」快捷手势分区）；讲题白板加入超级导出与班级导入。
- **2.6.4 修复**：管理员后台「APP 版本发布」重做安装包管理界面，按架构分为 **arm64-v8a（推荐）** 与 **armeabi-v7a（兼容旧机）** 两张卡片，支持点击/拖拽上传、分别替换与移除；下载页 `/download_app.php` 改为双架构卡片，优先使用管理员上传的本地 APK（此前下载按钮写死 GitHub，导致上传的包从未生效），未上传的架构才回退到 GitHub `apk-latest` 并标注来源；旧版单文件上传自动迁移为 arm64-v8a 槽位；`check_version` 向后兼容新增 `download_url` 与 `apk_variants` 字段。
- **2.6.3 / APP 2.5.3 修复**：视频转码强制 8-bit H.264 High@4.0 / yuv420p / ≤1080p / ≤30fps（修复 10-bit High 10、59.94fps 等视频在 APP/普通播放器打不开的问题），后台任务自动扫描并重转存量不兼容视频；上传响应不再同步生成视频缩略图并优化同盘移动，减少 APP 上传到 100% 后的等待；图集支持整页/弹窗内任意拖拽图片与视频、Ctrl+V 粘贴图片；展示大屏菜单宽度限制 20%~40%，历史异常窄比例自动恢复默认 24%。
- **2.6.2 / APP 2.5.2 修复**：展示大屏菜单分隔线居中且可直接拖动、隐藏把手提示文字、菜单栏留白与左侧对称；AI 提示词加固并支持宽松 JSON 解析与可选 `message` 附加说明（手写识别、菜单识图、单词/直译、APP AI）；CSV 模板下载不再卡加载且示例日期跟随当前日期；菜单/图集历史 ID 兼容（修复编辑/删除提示“参数无效/无效ID”）；上传分片按 php.ini 自适应（默认 2M/8M 环境也能上传图片/视频）并明确提示超限原因；APP 清空待上传列表自动退出上传页；管理员删除用户改用自定义确认框；APP 本地视频压缩失败自动回退上传原片。
- **2.6.1 / APP 2.5.1 修复**：悬浮侧栏与弹窗按字号折算视口高度（不再整页溢出/底部截断）；管理员 AI 配置可正常输入；史记图片新旧数据统一签名（APP 旧史记图片可看）；史记手写板恢复分页版；饿了么添加方式集成到右下角弹窗并支持日期+时间判重；展示大屏单分隔线、菜单竖向跑马灯与合并收起/拖拽把手；网页上传进度提示；视频服务端处理状态统一为「处理中 / 已处理」；APP 本地压缩后上传并跳过服务端重复处理；史官入口空历史解析修复。

- **饿了么菜单日程**：班级菜单按日期/时间/餐次/菜品管理，支持日程表直接编辑、CSV 模板导入与 AI 识图；展示大屏升级为「空白 | 作业/任务 | 菜单」三栏，菜单显示最近的未来一餐、过长自动竖滚、可收起，两条分隔线均可拖拽并持久化。
- **史官专属入口（双端）**：管理后台「用户管理」可删除 APP 用户、指定多班史官；APP「我的 → 职务」中被授权的史官可编辑对应班级今天的班级史记（富文本+图片），未授权置灰不可点击。
- **性能与架构**：共享悬浮手绘侧边栏（设置/后台/默写记录/班级史记）、统一手写板、请求内 JSON 读缓存、移除抢进程的自动预取、AI 重请求并发上限 2 + 排队提醒（超时提示繁忙）、图集 3 路并发分片上传。
- **BUG 修复**：史记图片签名 URL 保存/显示、HEVC 视频自动兼容转码（新上传+存量扫描）、任务跟读自动跳过句子/作文并提示、默写记录恢复今日显示、作业历史今日点击提示、APP 压缩视频上传卡住、APP 口令失效误弹窗、弹窗平板留白、主界面移除冲突的切换班级键、希沃触摸屏滚动修复。
- **安全与访问隔离（2.5.0 起保留）**：严格班级闭环、AI 端点 SSRF 防护、媒体 HMAC 签名、生产默认关闭错误回显。

- **知识库**：单词 / 句子 / 作文同库，AI 补全 / 直译、CSV 导入导出、跟读发音（跟读现已覆盖单词+句子+作文）
- **默写任务**：展示 / 默写 / 听写；历史记录与日历不含今天，无内容日期标灰不可点
- **班级史记**：富文本编辑器 + 手写板 + 拖拽/粘贴插图 + PDF/长图导出；个人列传
- **班级图集**：图片 / GIF / MP4 / 实况，统一压缩卡片、压缩/上传分阶段进度、480px 缩略图省流量、按时间严格排序瀑布流、灯箱、7 天回收站；**图集公开 API 重做（必须 API 密钥，返回签名媒体地址与完整字段）**
- **讲题白板（Web）**：手绘纸感讲题白板，图集瀑布流 + 统一顶部栏/公告 + 全局搜索定位；轮盘书写、函数与几何画板、三/四/五指快捷手势（按班级设置）、题目批注、草稿/配图浮窗、导出 PNG、AI 识题（沿用本班 AI，服务端调用）
- **展示大屏**：只读壁纸页（班级口令或展示 token）；公告跑马灯 + 最近任务（单词/句子/作文）+「好好学习 天天向上」
- **作业页（Web）**：And now（当天各科作业）/ 历史（不含今天、日历无内容标灰）两块大字；手写板 + AI 转文本
- **原生字号**：设置页三档（标准/大/超大，默认大，每台设备本地记忆），单词卡片更大、留白更合理
- **管理员后台**：全新公告管理列表 + 自定义发布/编辑模态框；**新增按班级 AI 配置**（仅管理员，密钥不回显）；APP 版本发布 / APK 上传；图集回收站；大屏与游戏时长设置
- **本地优先**：Windows 一键安装/更新脚本，数据全保存在自己电脑；JSON 文件存储，无数据库
- **音乐播放器**：班级配置在线地址，手绘转场后新标签打开
- **小游戏**：2048、别踩白块、拳皇、人生重开模拟器、数独工坊，按班级每日限时

## 使用说明

完整图文手册（含目录、20 章、FAQ 与参数速查）：[web/docs/使用说明.md](web/docs/使用说明.md)。部署后也可直接访问 `/help.php` 查看同一份文档；截图制作规范见 [web/docs/截图清单.md](web/docs/截图清单.md)。

- **小游戏说明**：[web/docs/小游戏说明.md](web/docs/小游戏说明.md)（5 款内置游戏玩法与拳皇双人按键）

## 界面预览

| 功能主页 | 单词库（大字号） |
| :---: | :---: |
| ![功能主页](web/docs/images/08-功能主页.png) | ![单词库](web/docs/images/02-单词库.png) |

| 班级图集 | 管理员：公告/AI 配置 |
| :---: | :---: |
| ![图集](web/docs/images/07-图集.png) | ![管理员AI配置](web/docs/images/29c-管理员-AI配置.png) |

| 作业页 | 展示大屏 |
| :---: | :---: |
| ![作业页](web/docs/images/33-作业首页.png) | ![展示大屏](web/docs/images/25-展示大屏.png) |

| APP 单词库 | APP 作文导图 |
| :---: | :---: |
| ![APP 单词库](web/docs/images/A04-学习-单词库.jpg) | ![APP 作文导图](web/docs/images/A06-作文详情-思维导图.jpg) |


## 仓库结构

```
.
├── web/                          # Web 端 + 后端 API（PHP + JSON 文件存储，无数据库）
├── app/myapp/                    # Flutter APP 客户端（Android）
├── scripts/                      # 安装 / 启动脚本
│   ├── install.bat / install.ps1 # Windows 一键安装（PHP+ffmpeg+自启）
│   ├── update.bat / update.ps1   # Windows 一键更新
│   ├── uninstall.bat             # 移除开机自启
│   ├── run.bat / run-hidden.vbs  # 手动 / 隐藏启动服务
│   ├── dev.sh                    # 开发机（Linux/macOS/Termux）启动/停止
│   └── moxie                     # 快捷命令包装（默认后台启动）
├── .github/workflows/            # CI: APK 构建发布(build.yml) + Windows 安装脚本测试(install-windows.yml)
└── LICENSE
```

## 模块说明

| 目录 | 说明 | 文档 |
|------|------|------|
| [`web/`](web/) | 网站端 + APP 全部后端 API。PHP 8.0+（推荐 8.2），GD，cURL，JSON 文件存储 | [web/README.md](web/README.md) |
| [`app/myapp/`](app/myapp/) | Flutter APP 客户端，通过 `app_api.php` 与后端交互 | [app/myapp/README.md](app/myapp/README.md) |

## 快速开始

### 方式一：开发机（Linux / macOS / Termux）

```bash
./scripts/dev.sh          # 前台启动，Ctrl+C 停止
./scripts/dev.sh start    # 后台启动，并打印内网访问地址
./scripts/dev.sh status   # 查看状态
./scripts/dev.sh log      # 查看日志，log -f 持续跟随
./scripts/dev.sh stop     # 停止服务
./scripts/dev.sh restart  # 重启服务
# 浏览器打开 http://127.0.0.1:8000 或 http://<内网IP>:8000
```

也可以把快捷命令装进 `PATH`，以后直接使用 `moxie`：

```bash
mkdir -p ~/.local/bin
ln -sf "$PWD/scripts/moxie" ~/.local/bin/moxie

moxie            # 后台启动（已在运行则显示地址）
moxie status
moxie log
moxie stop
moxie restart
```

首次会在 `web/inc/config.php` 生成本地配置（已被 gitignore）。

### 方式二：Windows 用户（一键）

1. 获取本仓库代码（`git clone` 或下载 ZIP）
2. 双击 **`scripts\install.bat`**（自动请求管理员权限）：
   - 自动安装便携 PHP 8.2 与 ffmpeg 到 `runtime/`
   - **无网络也不怕**：若存在 `offline/php.zip` 与 `offline/ffmpeg.zip`，脚本会直接使用它们，无需联网下载（可用 U 盘携带）
   - 生成 `web/inc/config.php`
   - 注册**开机自启**计划任务、**放行防火墙**入站端口并启动服务
   - 自动注册**后台任务**（计划任务「ListenWrite Background Jobs」，每分钟）：
     补齐 MP4 首帧缩略图 + 处理视频压缩队列，装完即生效，无需手动加 cron
   - 控制台会打印内网访问地址（如 `http://192.168.x.x:8000`）
3. 其它设备连同一局域网，用该地址访问即可（防火墙已自动放行，无需手动确认弹窗）
4. 更新代码：双击 `scripts\update.bat`；卸载自启：`scripts\uninstall.bat`
   - git 仓库：自动 `git pull`；非 git（离线解压版）：自动从 GitHub 下载最新源码覆盖
   - 只更新代码，`web\data\`（数据）与 `web\inc\config.php`（配置）始终保留

> 部署、安全、数据存储、API 文档详见 [web/README.md](web/README.md)。

## APP 端构建

APP 端通过 GitHub Actions 自动构建 APK，无需本地 Flutter 环境。**默认不内置服务器地址**：用户首次启动在「连接服务器」页填写，之后可在「我的 → 连接 → 请求网址」修改。

1. 推送 `app-v2.5.0` 这类 tag 触发 **Build APK** workflow，正式发布到 Releases 并同步 `apk-latest`；Workflow 会先跑 Flutter 分析与单元/组件测试、`APP Tests`。
2. 在 GitHub Actions artifact 或仓库 **Releases** 页下载 arm64 / armeabi-v7a 两个 APK；大多数手机选 `arm64-v8a`。
3. APP 2.5.0 媒体/视频请求自动附带登录令牌（Authorization: Bearer），同时服务端兼容旧版 APP 的签名媒体 URL；升级前请先在后台「APP 版本发布」把最新版填为 2.5.0。
4. 可手动触发 **APP Emulator Smoke** 在 Android 云端模拟器真实安装启动验收。

详见 [app/myapp/README.md](app/myapp/README.md)。

## 运行要求与兼容性

| 项 | 最低要求 | 建议 |
|----|----------|------|
| Web 后端 | **PHP 8.0+**（代码使用 `str_contains` 等 PHP 8.0 特性） | **PHP 8.2 / 8.3** |
| Web 扩展 | GD、cURL、mbstring、fileinfo、zip、**dom**（史记富文本消毒） | 视频首帧/压缩另需 ffmpeg（可选） |
| APP | **Android 7.0（API 24）+** | Android 8.0+；CI 使用 Flutter 3.50.1 构建 |
| Web 要求 APP | **2.0.0+** | 当前 APP 正式版 2.5.3 |
| APP 要求 Web | **2.0.0+** | 当前 Web 正式版 2.7.0 |

> 当前正式版本：**Web 2.7.0 / APP 2.5.3**。最低兼容版本由 `web/inc/version.php` 与 `web/data/app_versions.json` 控制。
>


## 技术栈

| 模块 | 技术 |
|------|------|
| Web 后端 | PHP 8.0+（推荐 8.2），GD，cURL，JSON 文件存储（无数据库）；调用 ffmpeg 可执行文件生成视频首帧缩略图（可选） |
| Web 前端 | 原生 HTML/CSS/JS，contenteditable 史记编辑器（本地），管理员按班级配置 AI（OpenAI 兼容 / Anthropic） |
| APP | Flutter（Dart 3.5+），Provider，cached_network_image，video_compress，video_player |
| APP 字体 | ZCOOL KuaiLe + Ma Shan Zheng（打包到 APK；Web 端自托管于 `web/fonts/`，另含可选英文 Andika） |
| APP 音频 | just_audio（有道词典 TTS 在线发音） |
| CI/CD | GitHub Actions（Flutter stable + Java 17） |

## 数据存储

```
web/data/
├── classes.json              # 全局班级注册表
├── settings.json             # 全局设置（含按班级 AI 配置 ai_{classId}，仅管理员后台可改）
├── app_versions.json         # APP 版本发布记录
├── announcements.json        # 全服公告
├── ratelimit.json            # 限流计数
├── users/                    # APP 用户数据（每个用户独立文件）
└── classes/                  # 班级数据（words/tasks/history/gallery/...）
```

> `web/data/` 为运行时数据，已被 gitignore，仅保留 `.htaccess`（本地由 `router.php` 保护）。

## 安全

- `web/inc/config.php`（含 `app_secret` 与管理员口令哈希）→ `.gitignore` 忽略，不入库；请自行备份且勿外发。占位/弱 `app_secret` 会在首次请求自动替换为 64 位 CSPRNG 随机密钥。
- `web/data/` 运行时数据 → 忽略；`router.php` 拦截直链；Nginx 部署请按 `web/README.md` 模板拒绝 `/data/`、`/inc/`、`/bin/`、`/tests/`、`/scripts/`、`/runtime/` 与 `*.json/*.md/*.zip/*.bak` 等。
- `app/myapp/lib/config/api_config.dart` → 忽略；构建产物默认空服务器地址，不注入默认 URL。
- 严格班级闭环：未验证口令/登录无法读取班级页面、APP 接口与媒体（图片/视频/缩略图/录音）；首页不再枚举班级；图集公开 API 默认关闭且必须密钥；展示大屏需要登录或 token。
- 所有修改类 POST 均校验 CSRF；登录/建班/导入/图集 API 有限流；错误默认不回显（排障临时 `LW_DEBUG=1`）。
- 部署安全加固与数据说明详见 [web/README.md](web/README.md)。
