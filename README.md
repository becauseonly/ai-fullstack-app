# 企业级 AI 知识库问答系统

> 原生 HTML/JS + PHP + Python Flask + DeepSeek API 的混合全栈知识库问答系统

## 项目简介

本项目是一个面向企业内部知识库场景的 AI 问答系统：用户登录后可以上传 TXT/PDF 文档，将文档绑定到当前会话，并基于文档内容进行多轮问答。前端使用原生 HTML5、CSS 和 JavaScript，业务后端使用 PHP 8.2 提供登录鉴权、会话/消息/文档管理，AI 后端使用 Python Flask 对接 DeepSeek Chat API，并以 SSE 流式返回回答。

项目重点覆盖了全栈应用中的几类典型工程问题：JWT 鉴权与多用户数据隔离、多会话与消息持久化、文档解析与知识库上下文注入、SSE 流式输出、Markdown 渲染与代码高亮、生成中止、消息复制和用户消息编辑后重新生成，以及 Windows 下 Live Server + Flask 联调时流式响应被页面刷新中断的排查。

> 说明：本项目定位为本地可运行的完整全栈演示/个人项目，数据持久化采用 JSON 文件，适合学习、演示和简历展示；生产化改造方向见文末。

## 技术栈

| 层级 | 技术 |
| --- | --- |
| 前端 | 原生 HTML5 / CSS3 / JavaScript、fetch、ReadableStream、TextDecoder、AbortController、marked.js、highlight.js |
| 业务后端 | PHP 8.2 内置服务器、JSON 文件数据库、flock 文件锁、JWT（HS256）、password_hash / password_verify、CORS |
| AI 后端 | Python 3.10+、Flask、flask-cors、OpenAI-compatible SDK、pypdf、python-dotenv |
| 大模型 | DeepSeek Chat API（`deepseek-chat`，通过 OpenAI SDK 调用） |
| 数据存储 | `backend-php/storage/db.json`、`backend-php/uploads/` |
| 运行环境 | Windows 10/11（脚本为 Windows 批处理，核心服务跨平台）、VS Code + Live Server |

## 架构概览

```mermaid
flowchart LR
    B["浏览器前端<br/>HTML/CSS/JS + Live Server :5500"]
    P["PHP 业务后端 :8000<br/>JWT / 会话 / 消息 / 文档 / JSON DB"]
    A["Python AI 后端 :5000<br/>Flask + OpenAI SDK + pypdf"]
    D["DeepSeek Chat API"]
    DB[("storage/db.json")]
    UP[("uploads/")]

    B -->|"REST + Bearer Token"| P
    B -->|"POST /api/chat · SSE"| A
    P --> DB
    P --> UP
    A -->|"读取上传文档"| UP
    A -->|"流式请求"| D
    D -->|"流式响应"| A
```

- PHP 负责业务数据：用户、登录态、会话、消息、文档元数据和文件上传。
- Python 负责 AI 能力：文档解析、按 `session_id` 缓存文档文本、构造上下文并调用 DeepSeek 流式接口。
- 浏览器直接与两个后端通信，PHP 与 Python 通过共享的 `backend-php/uploads/` 目录读取上传文件。

## 目录结构

```text
ai-fullstack-app/
├── .vscode/
│   └── settings.json              # Live Server 忽略后端目录（含 storage / uploads）
├── backend-php/
│   ├── storage/                   # db.json 自动生成；已加入 .gitignore
│   ├── uploads/                   # 上传文档保存目录；已加入 .gitignore
│   ├── db.php                     # CORS、JSON 数据库读写、JWT 鉴权
│   ├── index.php                  # PHP 健康检查
│   ├── api.php                    # 登录/注册/会话/消息/文档/上传等业务接口
│   └── upload.php                 # 旧文件，已弃用；统一走 api.php?action=upload
├── backend-python/
│   ├── .env                       # 本地真实 DEEPSEEK_API_KEY，绝不提交到 Git
│   ├── .env.example               # 环境变量占位示例
│   └── app.py                     # Flask：/api/chat、/api/load_doc、/api/clear_doc、/api/delete_session 等
├── frontend/
│   └── index.html                 # 单文件前端：登录、会话、文档、流式聊天、消息操作
├── .gitignore
├── README.md
├── requirements.txt
├── start.bat                      # Windows 一键启动 PHP + Python 终端
└── stop.bat                       # Windows 结束 8000 / 5000 端口本地进程
```

运行时数据说明：

- `backend-php/storage/db.json` 首次启动时自动创建，包含 demo 用户、会话、消息、文档元数据。
- `backend-php/uploads/` 保存上传的 TXT/PDF 文件。
- `backend-python/.env`、`storage/`、`uploads/` 均已加入 `.gitignore`，不会提交到 Git。

## 已实现功能

### 1. 登录 / 注册 / JWT 鉴权

- 支持注册、登录、退出登录。
- 使用 `password_hash` / `password_verify` 保存和校验密码。
- 自实现 HS256 JWT，请求头使用 `Authorization: Bearer <token>`，有效期 7 天。
- 会话、消息和文档接口均按 `user_id` 校验归属，实现按用户隔离数据。
- 登录成功后前端通过 `html.has-token` 提前隐藏登录页，减少页面闪烁。

### 2. 多会话管理

- 新建会话时保留旧会话；空会话会复用，避免左侧列表无限新增空白会话。
- 左侧列表按「置顶 / 今天」分组展示。
- 支持会话重命名、置顶/取消置顶、分享（复制会话文本）、多选批量删除和单个删除。
- 会话和消息持久化到 `backend-php/storage/db.json`。

### 3. 知识库文档

- 支持上传 TXT / PDF 文档，单文件代码层上限 15MB。
- 左侧“我的知识库”展示文件名和大小。
- 支持删除文档；删除时同步清理 Python 中所有绑定过该文档的会话缓存。
- 点击文档可重新绑定到当前会话。
- TXT 按 UTF-8（含 BOM）优先、GB18030 回退读取；PDF 使用 `pypdf` 提取文本。

### 4. 私有知识库问答

- Python 解析文档并保存到以 `session_id` 为键的会话文档缓存。
- 当前会话绑定了文档时，文档文本会注入该会话的 system prompt，优先基于文档内容回答。
- 会话切换、删除会话、删除文档时分别清理对应文档缓存，避免不同会话之间串上下文。
- 前端只发送当前会话的历史消息，服务端按 `session_id` 注入当前会话文档，实现会话级知识库记忆隔离。
- 当前解析缓存驻留在 Python 进程内存中；重启 Python 后需要重新点击文档绑定当前会话。会话消息本身持久化在 PHP 端的 JSON 数据库中。

### 5. AI 对话与消息交互

- 调用 DeepSeek Chat API 的流式接口，Python 以 SSE 返回增量 token。
- 前端使用 `fetch` + `ReadableStream` + `TextDecoder` 解析 SSE，实现打字机式输出。
- Markdown 实时渲染（marked.js），代码块语法高亮（highlight.js）。
- 生成过程中支持通过 AbortController 点击“停止”中止，并保留已生成的部分内容。
- AI 气泡在请求前即创建，等待首字时显示“正在思考…”占位。
- 消息操作：
  - 鼠标悬停消息时显示操作按钮：用户消息为「复制」「修改」，AI 消息仅「复制」。
  - 「复制」：AI 消息优先复制 `bubble.dataset.raw` 中的原始 Markdown，没有原始内容时回退到 `innerText`；成功后短暂显示「已复制 ✓」。
  - 「修改」：用户消息可切换为 textarea 编辑框，支持「取消」和「保存并重新生成」。
  - 保存修改时校验非空，同步更新 PHP 中的消息内容，截断该消息之后的旧消息，然后自动重新发送并触发 AI 重新流式生成。
  - 重新生成复用原有的发送锁、停止按钮、SSE 解析和 `finalizeAiMessage` 持久化逻辑。

### 6. 数据持久化

- `backend-php/storage/db.json` 保存用户、会话、消息、文档元数据。
- 使用文件锁保证单机开发环境下的并发读写安全；仅在内容真正变化时写回文件，避免只读请求造成写放大。
- 首次创建数据库时自动初始化 demo 账号。

## 接口速览

### PHP：`/api.php?action=...`

除 `ping`、`register`、`login` 外，其余接口需要 `Authorization: Bearer <token>`。

| 方法 | action | 说明 |
| --- | --- | --- |
| GET | `ping` | 健康检查 |
| POST | `register` | 注册并返回 JWT |
| POST | `login` | 登录并返回 JWT |
| GET | `me` | 当前用户信息 |
| GET | `sessions` | 当前用户的会话及消息 |
| POST | `session_create` | 新建会话 |
| POST | `session_update` | 重命名 / 置顶 / 取消置顶 |
| POST | `session_delete` | 单个或批量删除会话 |
| POST | `message_add` | 追加用户或 AI 消息 |
| POST | `message_truncate` | 保留前 `keep_count` 条消息并删除后续；可选 `content` 同时更新最后保留的用户消息 |
| GET | `docs` | 当前用户的文档列表 |
| POST | `upload` | 上传文档（multipart 字段名 `document`） |
| POST | `delete_doc` | 删除文档并返回被删除的记录 |

### Python：`/api/...`

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| POST | `/api/chat` | SSE 流式对话；请求体：`message`、`session_id`、`history` |
| POST | `/api/load_doc` | 解析上传文档并绑定到指定会话 |
| POST | `/api/clear_doc` | 按 `filename` 清理全部绑定会话，或按 `session_id` 清理单个会话 |
| POST | `/api/delete_session` | 删除会话对应的文档缓存 |
| GET | `/api/health` | AI 服务健康检查（包含 key 是否加载、当前有文档的会话数） |
| GET | `/api/sse_test` | 最小化 SSE 自检端点，返回 3 条测试消息和 done 帧 |

## 环境要求

- Windows 10 / 11（`start.bat`、`stop.bat` 为 Windows 批处理脚本；PHP / Python 核心逻辑本身跨平台）。
- PHP 8.2+，可使用 `php -S` 内置服务器。
- Python 3.10+（本项目在 Python 3.10.3 上开发验证）。
- VS Code + Live Server 插件，或其它静态文件服务器。
- 现代浏览器（Chrome / Edge / Firefox）。
- 可访问 DeepSeek API，以及加载前端 CDN 资源（marked.js、highlight.js）的网络环境。

## 本地启动

### 0. 配置 API Key

将 `backend-python/.env.example` 复制为 `backend-python/.env`，然后填入自己的 DeepSeek API Key：

```powershell
cd D:\ai-fullstack-app\backend-python
copy .env.example .env
```

`.env` 内容示例：

```dotenv
DEEPSEEK_API_KEY=sk-your-key-here
```

仓库已通过 `.gitignore` 忽略真实 `.env`，不要提交真实密钥。

### 1. 安装 Python 依赖

在 `backend-python` 目录执行：

```powershell
pip install flask flask-cors openai python-dotenv pypdf
```

也可以使用项目根目录的依赖清单：

```powershell
pip install -r requirements.txt
```

### 2. 启动 PHP 业务后端

在 `backend-php` 目录执行：

```powershell
php -d upload_max_filesize=20M -d post_max_size=25M -S 127.0.0.1:8000
```

> 代码层单文件上限为 15MB，而 PHP 默认 `upload_max_filesize` 通常较小，因此启动时显式传入 `-d` 参数；否则较大的 PDF 可能上传失败。

### 3. 启动 Python AI 后端

在 `backend-python` 目录执行：

```powershell
python app.py
```

看到以下输出即表示启动成功：

```text
 * Running on http://127.0.0.1:5000
```

### 4. 启动前端

在 VS Code 中打开 `frontend/index.html`，使用 Live Server 启动，地址为：

```text
http://127.0.0.1:5500/frontend/index.html
```

建议使用 VS Code 打开项目根目录，这样 `.vscode/settings.json` 可以生效并避免 Live Server 监听 `backend-php/` 下的运行时文件。若 Live Server 在配置修改之前已经启动，需要重启 Live Server。

### 5. 演示账号

```text
用户名：demo
密码：123456
```

首次启动 PHP 时会自动创建 demo 账号。

### 6. 自检地址

```text
PHP 健康检查:    http://127.0.0.1:8000/api.php?action=ping
Python 健康检查: http://127.0.0.1:5000/api/health
SSE 自检:        http://127.0.0.1:5000/api/sse_test
```

### Windows 一键启动

项目根目录提供 `start.bat`：

- 双击后分别打开两个终端窗口，启动 PHP（8000）和 Python（5000）。
- 会打印前端 Live Server 地址、演示账号和健康检查地址。
- 如果 8000 / 5000 端口已被占用，会提示先运行 `stop.bat`。
- 如果 `backend-python/.env` 不存在，会给出复制 `.env.example` 的提示。

配套的 `stop.bat` 只结束占用 8000 和 5000 端口的本地开发进程；脚本会在窗口内提醒仅用于本地开发。使用前请确认这两个端口没有其它重要服务。

## 重置数据

需要清空演示数据时：

1. 停止 PHP 和 Python 服务。
2. 删除 `backend-php/storage/db.json`。
3. 清空 `backend-php/uploads/` 下的上传文件。
4. 重新启动 PHP；`db.php` 会自动创建 `storage/db.json` 并初始化 demo 账号。
5. 如正在运行 Python，建议一并重启 Python，以清空它内存里保存的文档缓存。

`.env` 不在此重置范围内，请保留本地真实 API Key。`storage/` 和 `uploads/` 已加入 `.gitignore`，重置不会影响 Git 仓库内容。

## 关键问题与解决记录

### 1. Live Server 监听文件导致 SSE 流中断 / GeneratorExit

**现象**：PHP 显示已连接，用户消息能显示，但 AI 气泡一闪而过；Python 终端先输出 `DeepSeek 流结束 got_any=True`，随后出现 `GeneratorExit` / “流被提前关闭”。

**根因**：当时 Live Server 以项目根目录为静态服务器根目录（页面地址是 `/frontend/index.html`），而它默认会监听后端目录。发送消息或保存数据时 PHP 写入 `db.json`，Live Server 检测到变化后向浏览器发送 reload，浏览器取消正在进行的 `/api/chat` fetch，Werkzeug 关闭响应生成器，于是产生 `GeneratorExit`。另外旧版 `db.php` 对每次读写都重写数据库，包括 `/me`、`/sessions`、`/docs` 这类只读请求，会放大刷新问题。

**解决**：

- 在 `.vscode/settings.json` 中通过 `liveServer.settings.ignoreFiles` 忽略后端目录（包含 `backend-php/storage/` 和 `backend-php/uploads/`，实际配置为忽略整个 `backend-php/**` 与 `backend-python/**`）。
- `db.php` 改为仅在内容真正变化时写回，并使用 `fstat`、文件锁和损坏保护，避免只读请求触发写放大。
- 修改配置后需要重启 Live Server；更彻底的方式是让 VS Code 只打开 `frontend` 目录作为工作区。

### 2. Windows 下 Flask SSE 中文编码与流式分包解析

- Python 端使用纯 ASCII 的 JSON SSE 帧（`json.dumps(..., ensure_ascii=True)`），避免 WSGI / Windows 控制台编码问题；设置 `text/event-stream`、`Cache-Control: no-cache`、`X-Accel-Buffering: no`，不手写 hop-by-hop 的 `Connection` 响应头。
- 流开始先发送 `: connected` 注释帧，方便确认连接已建立；异常用独立 `error` 事件发送，避免错误文本污染正文。
- 前端使用 `TextDecoder(..., { stream: true })` 逐块解码，统一处理 CRLF，按空行切分 SSE block，并缓存未完成的半包，支持多个 `data:` 行拼接；因此可以正确处理中文多字节字符和任意分包。
- 停止生成或刷新导致流被客户端关闭时，Python 会记录“客户端已断开”，这是正常现象，前端会保留已生成的部分内容；异常路径下方另有 `done` / `error` 事件处理，发送锁和停止按钮在 `finally` 中统一恢复。

### 3. 不同会话文档 / 消息记忆隔离

- PHP 端每个会话、消息和文档都带 `user_id`，接口执行归属校验；消息按 `session_id` 排序返回。
- Python 端用 `session_docs[session_id]` 缓存当前会话绑定的文档文本，`session_doc_names` 保存文件名。
- 前端发送聊天请求时只带当前会话的最近历史；删除会话会调用 Python 的 `/api/delete_session` 清理缓存；删除文档会按文件名清理所有绑定过该文档的会话。
- 会话文档绑定保存在 Python 进程内存中，Python 重启后需要重新点击左侧文档绑定到当前会话。

### 4. 当前 RAG 实现与后续扩展

当前实现是“截断注入”的 RAG 雏形：文档解析后整篇缓存，当前会话请求时把前 12000 个字符注入 system prompt，让模型优先基于文档回答。它已经具备“按会话绑定知识”和“私有文档问答”的完整链路，但还不是分块检索系统。

后续可扩展：

- 文档切块与重叠窗口；
- Embedding 模型生成向量，接入 FAISS / Milvus / pgvector 等向量库；
- 基于问题的 Top-K 检索、上下文压缩和引用溯源；
- 多文档管理与多路召回、Re-ranking；
- 异步解析、任务队列与上传后索引状态展示。

### 5. JSON 文件数据库的并发与一致性

- 使用 `flock` 排他锁覆盖读取—修改—写入过程，避免并发写覆盖。
- 使用 `fstat($fp)` 获取文件大小，避免 PHP `filesize()` 的 stat 缓存读到不完整 JSON。
- 仅在 `json_encode` 结果与原始文本不同时才落盘；如果 JSON 损坏则备份并中止请求，不静默重置数据。
- 首次创建数据库时使用 `fopen(..., 'x')` 原子创建并初始化 demo 账号。

## 已知限制与生产化方向

- JSON 文件数据库和 PHP / Flask 内置服务器适合本地演示；生产环境建议使用 MySQL / PostgreSQL、Redis 会话缓存、Nginx + PHP-FPM、Gunicorn / Waitress 等生产部署方式。
- JWT 密钥当前写在 `db.php` 中，生产环境应移到环境变量；AI 服务也应增加内部鉴权与访问控制。
- 上传文件和知识库文档当前保存在本地目录；生产环境可迁移到对象存储。
- 文档解析在 Python 进程内缓存，未做异步索引和向量检索；详见上文 RAG 扩展方向。
- 前端当前从 CDN 加载 marked.js 与 highlight.js；离线环境需要改为本地静态资源。
- 当前主要面向个人/小团队演示，接口限流、审计日志、监控指标和自动化测试可在生产化阶段补齐。

## 简历描述建议

**企业级 AI 知识库问答系统**（个人全栈项目）

技术栈：原生 HTML5 / CSS3 / JavaScript、PHP 8.2、Python Flask、DeepSeek API、SSE、JWT、JSON 文件存储

- 独立设计并实现“原生前端 + PHP 业务后端 + Python AI 服务”的混合全栈知识库问答系统，接入 DeepSeek 流式 API，支持多用户、多会话、TXT/PDF 知识库上传与基于文档的私有问答。
- 实现 JWT 鉴权、按用户隔离的数据接口、会话/消息/文档持久化与文件锁并发读写；实现多会话管理、置顶、分享、批量删除、文档绑定与缓存清理。
- 基于 SSE、fetch ReadableStream、TextDecoder 实现打字机式流式输出、Markdown 渲染、代码高亮、停止生成、消息复制与用户消息编辑后截断重生成。
- 定位并解决 Live Server 文件监听导致浏览器取消 fetch、WSGI 生成器触发 `GeneratorExit` 的流中断问题；同时治理 JSON 数据库的只读写放大、stat 缓存与并发一致性问题。

## 面试高频问答（简版）

**Q：为什么采用 PHP + Python 混合后端？**  
A：PHP 负责登录鉴权、会话/消息/文档等业务 CRUD 和 JSON 数据库，Python 负责文档解析与 DeepSeek 调用。按职责拆分，模型服务和普通业务互不绑定，也方便后续把 AI 服务替换为 FastAPI 或独立推理服务。

**Q：SSE 流式回答是怎么实现的？**  
A：Python 用 Flask 生成器逐帧产生 `data: {...}\n\n`，DeepSeek 的流式 chunk 到达后立即 yield；前端用 `fetch` 获取响应体，通过 `ReadableStream.getReader()` 读取字节，用 `TextDecoder(..., {stream:true})` 解码并按空行解析 SSE block，逐 token 更新气泡。停止按钮通过 `AbortController.abort()` 中断 fetch。

**Q：为什么会出现 `GeneratorExit`？**  
A：`GeneratorExit` 通常不是模型或 Flask 本身报错，而是客户端关闭了连接：Live Server 检测到 `db.json` 变化后刷新页面，浏览器取消了 `/api/chat` 请求，WSGI 服务器调用响应迭代器的 `close()`，生成器就会在挂起处收到 `GeneratorExit`。通过忽略后端目录、避免只读请求重写数据库，并用纯 ASCII SSE、即时心跳帧和前端半包缓冲解决。

**Q：不同用户、不同会话的数据和知识库如何隔离？**  
A：PHP 层所有接口先通过 JWT 解析 `uid`，会话、消息、文档都校验 `user_id`；消息通过 `session_id` 关联。Python 用 `session_id` 作为 `session_docs` 的键，前端聊天请求只带当前会话的历史和 `session_id`，删除会话/文档时同步清理对应 Python 缓存。

**Q：知识库问答的完整链路是什么？**  
A：上传文件 → PHP 保存文件和文档记录 → Python `/api/load_doc` 用 pypdf/TXT 解析文本并按 `session_id` 缓存 → `/api/chat` 取当前会话文档，截取前 12000 字符注入 system prompt → 带上最近对话历史调用 DeepSeek 流式接口 → SSE 返回前端渲染。当前是截断注入，下一步可做切块、Embedding 和向量检索。

**Q：项目里最有技术含量的排查是什么？**  
A：SSE 在浏览器里“闪一下就没了”。通过浏览器 Network、Python 端 `got_any=True` 与 `GeneratorExit` 的时序，判断不是后端异常而是客户端断流，再结合 Live Server 的 chokidar 监听和 PHP 写 `db.json` 的行为定位到自刷新循环；随后从监听范围、数据库写放大、使用 `fstat` 和文件锁等层面修复，并补充 SSE 分包解析。

**Q：如果要上生产，你会改什么？**  
A：数据库换 PostgreSQL/MySQL，文档索引异步化；AI 服务换 Gunicorn/Waitress 或 FastAPI 并增加内部鉴权和限流；JWT 密钥、CORS、上传安全策略配置化；对象存储 + 向量库 + 重排模型；补充日志、监控、审计和自动化测试。

**Q：消息修改后为什么能“重新生成”？**  
A：前端把用户消息替换成 textarea，保存时调用 PHP `message_truncate`，在同一事务中更新该用户消息内容、删除其后的旧消息；后端成功后前端截断本地会话 DOM 和消息数组，再复用共享的 `startAssistantReply` 发起新的 SSE 请求，并复用原有的发送锁、停止按钮、SSE 解析和 `finalizeAiMessage` 持久化逻辑。
