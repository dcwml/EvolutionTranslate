<div align="center">

# EvolutionTranslate

**Evolution301 AI 建站基础设施 · 全球多语言引擎（4/4）**

*专为品牌出海、外贸独立站与 Google 多语高收录打造的 WordPress AI 原生整页语义多语言插件*

[![Release](https://img.shields.io/github/v/release/evolution301/EvolutionTranslate?color=09090b&style=flat-square)](https://github.com/evolution301/EvolutionTranslate/releases)
[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-0f172a?style=flat-square)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-4f46e5?style=flat-square)](https://www.php.net/)
[![Security](https://img.shields.io/badge/红队加固-5层REST防爆破%20%2B%20零XSS%20%2B%20SSRF锁-16a34a?style=flat-square)](./SECURITY.md)
[![Tests](https://img.shields.io/badge/回归门禁-970%20项断言全通-09090b?style=flat-square)](#验证与开发)
[![License](https://img.shields.io/badge/许可证-GPLv2%2B-64748b?style=flat-square)](./LICENSE)

[核心优势对比](#为什么我们比市面上的多语言插件更好) ·
[30 秒安装](#一如何安装30-秒上线) ·
[5 分钟配置](#二如何设置5-分钟完成全站配置) ·
[日常与 AI 接管](#三日常如何使用) ·
[AI 建站四大金刚矩阵](#五evolution301-ai-建站四大金刚开源底座) ·
[验证与开发](#验证与开发)

</div>

---

**核心一句话**：把传统多语言插件的“碎词机翻 + 大表慢查询 + 拖垮 Google 收录”彻底重写——**前台 `0` 次 SQL 查询、整句级母语语序重排、未满 `95%` 自动防收录保护、静态页一次精翻永久锁死、日更博客全自动翻译，并通过开放 REST API 原生支持任意 AI 编程工具（Cursor / Claude Code / Codex / Windsurf / ZCode / Antigravity 等）一键零 API 费远程接管与每日定时增量巡检。**

---

## v1.5.3 更新说明（可选归档页翻译与收录通道 · 感谢 `@dcwml` PR #2 + 深度加固）

1. **分类 / 标签 / 自定义分类法与 CPT 归档页整页翻译与收录（默认关闭、手工开启）**：
   - 新增独立开关 `translate_archives`（默认 `0` 关闭，老站升级零影响），开启后自动枚举白名单内分类法（支持手动白名单，默认排除 `post_format` 等系统分类）与公开 CPT 归档页，整页扫描进 `post_id=0` 全站词典（0 改动前台渲染热路径）；
   - 以负数键 `-(term_id)` / 保留段 CPT 键写入 `coverage.php` 独立跟踪门禁（不污染首页/页面统计大盘），达标后自动解锁 `index, follow`、加入 `hreflang` 集群并注入 Rank Math / Yoast / 独立 XML Sitemap；从未扫描的归档页以及作者/日期/搜索/404 依旧严格 `noindex, follow` 且绝不泄露 `hreflang`。
2. **双模式全打通（模式 B 无人值守自动推进 + 模式 A 零 API 费接管）与审查加固**：
   - **模式 B**：后台提供「扫描并翻译归档页」与「自动全部翻译（后台推进）」（首轮 35s 防 Cloudflare 524 超时，WP-Cron 后台每轮 120s 自动续跑，50 轮 / 6 小时 / 30 分钟锁停滞三重熔断，刷新后台自动恢复进度与停止按钮）；支持 `wp evot scan-archives` 与分类保存延迟重扫；
   - **模式 A（零 API 费）**：新增 `GET /archives/work` + `POST /archives/submit`（5 层鉴权、短 ID、TM 自动补全与 5 维完整性校验）；
   - **深度安全与 SEO 加固**：拦截 Rank Math / Yoast 分类级显式 `noindex`、关闭开关立即停发 Sitemap、LLM 全失败不写假 `0.0` 防 `gate=0` 误解锁、按缺失语种分组零重复翻、批量仅编译 1 次快照、停用/卸载完整清理 Cron 与选项，回归测试扩充至 **970 项断言**。

---

## v1.5.2 更新说明（301/302 重定向老页静默跳过 + 待译队列改动透明溯源）

1. **体检中心自动识别并跳过 301/302 重定向老文章（告别假“抓取失败”黄警）**：
   - `DomExtractor::fetchInternalHtmlDetailed()` 新增 `isDifferentRedirectTarget()`，将已配置 301/302/307/308 跳转到其他 URL/域名的老文章精准识别为 `source = 'redirected'`（记录 `redirect_target` 且不刷错误日志）；
   - `UpgradeAuditor` 单独统计 `redirected_count` / `redirected_urls`，不再计入 `fetch_failed_count` 报黄，后台以默认折叠的灰色明细条展示。
2. **后台待译队列与体检表新增「变更透明溯源」**：
   - `QueueWorker::getPendingSummary()` 零 HTTP 附加 `post_modified`（最后修改时间）、`min_coverage`、`dirty_by_ctx` 与中文 `change_summary`（一眼看清是「仅改了图片 alt（3 段）」「新发布待译」还是「定时发布预翻（未上线）」）；
   - 概览大盘新增 V5 单色 **「当前待补翻队列明细」** 卡片与体检 A 类 **「变动详情 / 最后修改」** 列，回归测试扩充至 **814 项断言**。

---

## v1.5.1 更新说明（v1.5.0 全链路深度审计加固：定时发布交接 + 强制重翻保护 + 人工锁与翻译记忆防误伤 + 并发与截断自愈）

1. **定时发布正式上线与在途包竞态修复（P0-1 / P1-9 / P1-10）**：
   - 定时文章从 `future` 转为 `publish` 时，自动清理预翻译指纹并绕过本地不完整重算，强制按 `publish` 全语种入队（抵御「立即发布」同请求 `save_post:99` 回写），确保首次完整抓页生成真实 `coverage.php` 与全站页头/页脚译文；
   - 若预翻译 `/work` 包在途期间文章已发布，`POST /work/submit` 会保留译文与快照但绝不拿不完整局部索引写入覆盖率或提前完结发布队列；同时全页 `/work` 抓取自动写入 `_evot_last_total_segments` 基线，防止断崖式覆盖率保护失效。
2. **显式重翻（`retranslate` / `retranslate_all`）全链路保护与去重（P0-2 / P1-8）**：
   - `QueueWorker::markPostLangDone()` 默认保护 `retranslate` / `retranslate_all` 队列行不被普通拉取或自愈逻辑静默关闭，`getPendingSummary()` 补充按语种粒度 `reasons_by_lang`；
   - `/work`、`/batches`、`/recheck` 均正确识别并处理重翻任务（支持分多包顺序领取 `retranslate_all` 进度追踪与 100% 锁定页自动收口）；Mode B `Pipeline` 自动合并同批次普通行与重翻行的重复 `(lang, seg_hash)`，杜绝重复调 LLM 与重复写库。
3. **人工定稿锁（`status=2`）铁壁守护、翻译记忆防饥饿与 `{placeholder}` 校验（P0-3 / P1-1 / P1-2 / P1-11 / P2）**：
   - `BundleStore::saveSegments()` 在 `force=false` 时（即便传入 `status=2`）也在前置检查与 SQL 层双重锁死已有 `status >= 2` 人工译文，Mode A 翻译记忆自动填充统一落库为 `status=1, force=false`；
   - `TranslationMemory::fetchDonors()` 消除高频骨架全局 `LIMIT` 饥饿（兼容 MySQL 5.7+ / MariaDB 10.3+，零窗口函数），替换阶段严格跳过 `<b1>`/`{var1}` 保护段与 `10-20`/`2025/2026`/`v1:a`/`A_1` 复合边界，并新增 CJK 字符二元组模糊匹配与 `tm_indexed` 统计；`Glossary::validateIntegrity()` 新增 `{count}` 等 JS 占位符严格校验。
4. **Mode A 锁安全、多轮扫描与后台连续队列提速（P0-4 / P1-3 / P1-4 / P2）**：
   - `/work` 在自动填充清空本批上限时自动多轮续扫后续待译页，并始终在仍有未扫队列时返回 `more: true`；租约 `GET_LOCK` 按数据库实例隔离、锁冲突返回可重试 HTTP `503`（`evot_work_busy`），`submit()` 锁内原子防并发重复提交；
   - 移除后台「连续推进」按钮硬编码 `{ limit: 1 }` 改为走多页并发 `Pipeline::run()`，兼容 JSON 数组形态 `lang`/`langs` 参数，统一全拒绝 HTTP `422`。
5. **Mode B 截断自动半拆重试、回环 HTTPS 与运维细节（P1-5 / P1-6 / P1-7 / P2）**：
   - 多语块预算随目标语种数量与 8192 输出上限模型（如 `deepseek-chat` / `anthropic`）自动缩放，检测到输出截断时自动对半拆块重试；`sendHttpBatch()` 补齐 `verifyname` 与 `sendSingle()` 连接超时；`claimBatch()` 将排除列表下推至 SQL `NOT IN`；未译告警邮件排除 `scheduled_prefetch` 并升级内嵌接管提示词为 `/work`；`wp evot translate` 非法 `--lang` 返回非零退出码；回归门禁扩充至 **799 项断言全通过**。

---

## v1.5.0 更新说明（双模式 Token 瘦身 + 多语并发流水线 + 翻译记忆自动填充 + 定时发布预翻译）

1. **Mode A 紧凑 `/work` 协议：大幅削减 AI 接管 Token 消耗，支持多子代理并行**：
   - **解决痛点**：旧版 `/batches` 全量返回已译段落、40 位 SHA-1 哈希、重复页头页脚，且 `POST /push` 要求 AI 原样回显原文与哈希，白白烧掉大量上下文 Token；
   - **改动内容**：新增 `GET|POST /work` 与 `POST /work/submit`（同时为 `/batches` 与 `/push` 新增 `format=compact`，100% 兼容旧协议）：跨页跨语种去重且只发脏段落、8 位防碰撞短 ID 无需回显原文、全局规则按词块过滤且只发一次、10 分钟排他租约支持多子代理并行不撞车；推回后在服务端做 5 维完整性校验并直接用 `_evot_seg_index` 零回源重算覆盖率、每语种仅重编一次快照并精准清缓。
2. **Mode B 多语并发流水线：翻译速度翻倍，超时不白烧 API 费**：
   - **解决痛点**：旧版自动队列按单语种串行、固定 25 段切块、每语种重复抓取页面与重复发送完整术语表，大站翻译耗时久、Token 浪费严重；
   - **改动内容**：引入并发流水线 `Pipeline` + `WpOrg\Requests\Requests::request_multiple` 并发抓页与并发调 LLM（遇到 HTTP 429/5xx 自动并发减半退避重试）、按字符预算（约 6,000 字符 / 40 段）把多目标语种合并为单次请求、静态 System Prompt 前置以命中厂商 Prompt Prefix Caching、跨页去重并按 `tick_time_budget` 增量落盘，同时在 Tab 5 开放并发与预算开关并新增 `wp evot translate [--pages=N] [--concurrency=N]` 无超时上限 CLI 命令。
3. **翻译记忆（TranslationMemory）零风险自动填充 + 上下文过滤提示词**：
   - **解决痛点**：型号/数字/年份微调的相似句与纯代码词条每次都要重新花钱翻译，长术语表整份塞进每个请求造成上下文冗余；
   - **改动内容**：新增 `{prefix}evot_tm` 骨架索引与断点续扫回填，自动零风险复用纯不可译词条与数字/SKU 骨架句（强制复数规则安全校验与 `Glossary::validateIntegrity` 5 维放行，绝不覆盖人工锁），同页高相似句附带精简参考提示供 LLM 最小化编辑；`Glossary::buildPromptRules()` / `buildMultiLangPromptRules()` 仅注入当前文本实际命中的禁译词与术语对。
4. **定时发布文章（Scheduled Posts）自动预翻译**：
   - **解决痛点**：排期定时发布的文章上线后还要等定时队列慢吞吞补翻，错过首发多语曝光；
   - **改动内容**：仅对处于「定时发布（`post_status = 'future'`）」状态的文章以最低优先级入队 `scheduled_prefetch`（草稿绝不预翻、不浪费 Token），使用本地渲染 HTML 预先生成译文且绝不提前写入 `coverage.php`，正式发布瞬间无缝切入正常索引门禁；回归测试套件同步扩充至 **703 项断言**。

---

## v1.4.5 更新说明（Yoast SEO 多语言 XML Sitemap 原生集成与生产加固 · 感谢 `@dcwml` PR #1）

1. **Yoast SEO 多语言 XML Sitemap 原生接入与缓存联动**：
   - 将多语 `<url>` 注入与 95% 完稿门禁共享接入 Yoast `wpseo_sitemap_entry` / `wpseo_sitemap_url`（保留 `filterRankMathSitemapEntry()` 向后兼容别名），在检测到 Yoast（`WPSEO_VERSION`）启用时自动隐藏独立 `/?evot_sitemap=1` `robots.txt` 兜底行；同步支持 `wpseo_opengraph_url` 定位；
   - `CacheBridge::purgePost()`（不依赖 `cache_synergy` 开关）与 `CacheBridge::flushAll()` / `purgeAll()` 均采用 fail-open 方式联动刷新 `WPSEO_Sitemaps_Cache`，译文推回即刻反映到最新 Sitemap。
2. **Yoast 生产边界加固（ISO-8601 `<lastmod>` + `noindex` 统一拦截）**：
   - 优先复用 Yoast / Rank Math 已渲染的 W3C ISO-8601 `<lastmod>`（兜底自动转换 MySQL 空格时间戳），杜绝 Search Console 日期格式告警；
   - 新增统一 `SeoHead::isPostMarkedNoindex()`，同时识别 Rank Math `rank_math_robots` 与 Yoast `_yoast_wpseo_meta-robots-noindex = '1'`，并跳过已被其他插件过滤为空的 `<url>` 项，回归测试扩充至 **530 项断言**。

---

## v1.4.4 更新说明（全链路深度排查修复、并发加固与吞吐优化）

1. **抓取失败显式暴露，彻底消灭“伪 `0%` + `noindex` 死锁”与过早清队列**：
   - `extractBundle()`、`GET/POST /batches` 与 `POST /push` 显式透出 `fetch_ok`（`total=0` 或 `suspicious_drop` 均严格为 `false`）、`fetch_source`、`fetch_http_code`、`fetch_error`、`stale`、`total_segments`/`translated_segments`；抓取失败返回 `coverage_pct: null`（且绝不靠 `js_ui` 伪造 `0%`）；
   - `QueueWorker::processTick()` 遇到 `local_fallback`/抓取失败时零浪费 LLM Token；队列完成条件严格要求 `fetch_ok && total > 0 && dirty_count === 0`。
2. **只读 `/batches` 全量分页 + `POST /recheck`（含 `force: true`）+ 双层身份校验与 Elementor 守护**：
   - `/batches` 默认 `recheck=0` 纯只读，新增 `page`/`offset`/`post_ids`/`post_type`/`queue_first` 分页突破 60 篇上限（当前窗已全译但后页未扫返回 `window_clean_has_more`），修复 `only_dirty=false` 字符串布尔解析；新增 `POST /recheck`（支持 `force: true` 主动更新删减页基准）并支持 `raw_html`/`source_html` 确定性注入；
   - `verifyFetchedIdentity()` 覆盖环回与公网双层抓取（拒收 404/Cloudflare 质询/登录页，忽略 `<head>` 脚本/注释内假 `<body>`，兼容 Rank Math 自定义 canonical，环回 3s 快速建连超时 + 5 分钟熔断缓存）；新增 `elementor/document/after_save` 监听、Yoast/AIOSEO 元信息与纯摘要改动的入队保护并防止局部正文覆盖整页基准。
3. **解析器、路由、并发安全与 O1–O4 吞吐全面加固**：
   - 修复 `data-no-translate` 内未闭合子标签及 HTML5 隐式闭合（`<p data-no-translate>` 后接 `<p>`/`<div>`）锁死全页、`Router` 误剥离未启用 `/it/` 目录与 `?utm_source` 301 死循环、子目录安装支持、Tab 4 补齐 `seo_translate_meta` 勾选框、`coverage.php` `flock` 独占锁防并发丢写、原子 `ON DUPLICATE KEY UPDATE`（含 `wpdb::prepare()` 安全的 `LEFT(source_text, 6) = '[hash:'` 源文自愈与 `POST /snapshots/compile` 全量重建 `media-{pid}.php`）、JSON-LD `JSON_HEX_TAG` + `BreadcrumbList` `item.name`、反 `CF-Connecting-IP` 伪造（可选 `trust_cloudflare_ip`）、阿语 `noindex` 页 RTL 护栏、`FormBridge` 同源防钓鱼；
   - `POST /push` 合并快照编译（每语种 1 次）与同页 HTML 缓存，`processTick()` 复核零重复 HTTP 且 LLM 分块增量落库（部分分块失败亦即时回写覆盖率），回归测试扩充至 **519 项断言**。

---

## v1.4.2 更新说明（体验闭环打磨：根治“挤牙膏”与 B 类假警报）

1. **禁止扫到一半催复制 + 浏览器辅助推进 + `lang=all` 全语种并集一次拉齐**：
   - 体检处于 `running` 态时自动置灰接管指令复制按钮，显示「全站扫描中 (X/Y)，完成后生成完整接管指令」，并新增 **前台浏览器辅助推进（AJAX 轮询 `POST /audit/tick`）**，开启 Cloudflare/缓存也不怕 WP-Cron 卡半路；
   - `GET /batches?lang=all&only_dirty=1` 返回跨语种 `dirty_hashes_union` 与分语种 `missing_by_lang`，配合升级版一键接管提示词（先确认 `GET /audit/status` 为 `done`，未完则调 `POST /audit/tick` 跑完，再用 `lang=all` 一次全量精翻推回），实现发一句话一次毕业。
2. **B 类 `data-*` 外语页二次消误报 + 一键忽略 + 仅 A 类标红**：
   - 扩充忽略名单（`data-ari-sizes`/`data-sizes`/`data-search`/`data-filter`/`data-keywords`/`data-select-*`/`data-prefill-*`/`data-item-title`），并对疑似属性抽样比对首个外语渲染页（已本地化如 `data-sw-name` 自动消音）；
   - 后台 B 类表每行新增 **「忽略此属性名」**（`POST /audit/ignore-attr` 持久化至 `ignored_data_attrs`），且纯 B 类只读提示不再触发红灯告警。
3. **修复「已自动补齐归零」仍显示旧 A 类表格的误导 Bug（`UpgradeAuditor` + `Admin`）**：队列清零触发 `markAutoRepairedIfClean()` 时同步清空 `findings_a` / `class_a_pages` / `class_a_dirty_segments` 并记录已修复页数，后台在 `resolved_at > 0` 态绝不再渲染过期的“已自动入队”旧表格。

---

## v1.4.0 更新说明（JS/属性漏翻根治 + 升级后自动全站巡检通知）

1. **安全 `data-*` 属性白名单 + 属性链接重写 + `<template>` 服务端翻译（`DomExtractor` + `Options`）**：
   - 默认原生提取与翻译显式 `data-evot-text` / `data-evot-title` / `data-evot-desc` / `data-evot-label` / `data-evot-caption`，并提供 `evot_translatable_attrs` 过滤器与 Tab 4 可选泛型属性白名单（`data-title`/`data-desc`/`data-tooltip` 等，默认关闭；`data-id`/`data-slug`/`data-sku`/`data-json` 硬保护永不误翻）；
   - `data-evot-url` / `data-evot-href`（及 `evot_url_attrs` 过滤器）自动按当前语种补齐 `/fr/`、`/ar/`、`/es/` 前缀（支持 `data-evot-no-rewrite="1"` 豁免）；
   - 支持 `<template data-evot-translate="1">` 在 PHP 服务端完成弹窗/抽屉骨架语义翻译，普通 `<template>` 100% 跳过不破坏。
2. **0-SQL 前端 JS 字典桥（`FormBridge` + `evot_register_js_strings` + `window.EVOT_T()`）**：
   - 新增全局函数 `evot_register_js_strings($group, $strings)`、`evot_t($text, $lang)` 与 `evot_js_strings` 过滤器，将弹窗/询价袋/筛选器等动态 JS 文案纳入统一 `ctx = 'js_ui'` 语义翻译周期；
   - 外语请求在 `<head>` 零 SQL 输出严格防 XSS 编码的 `window.EVOT_DICT` 与 ~10 行 `window.EVOT_T(str, vars)`（支持 `{count}` 占位符），零 AJAX、零 MutationObserver、零闪屏。
3. **主题 PHP 模板变更指纹感知（`QueueWorker`）**：
   - `<5ms` 轻量计算当前主题/子主题关键模板（`header/footer/page/single/archive/inc/*.php`）的 `mtime + size` 指纹，改代码新增按钮/H1 后自动将首页及各类型代表 URL 以 `reason = 'theme_changed'` 入队。
4. **升级后自动全站分片漏翻体检 + 4 路立即触达（`UpgradeAuditor` + `Notifier` + `Admin`）**：
   - 存量站点升级版本后零阻塞调度 10 秒异步分片扫描（每批 ≤8 页 / ≤8 秒 + 60s 并发锁，全新安装不触发），精准区分 **A 类「可直接补翻（自动入队 `upgrade_audit`）」** 与 **B 类「疑似未标注英文长句 `data-*` 只读提示」**；
   - 扫完 4 路触达：V5 后台顶部横幅 & Admin Bar 提示、同版本去重体检邮件（0 漏翻静默不发，零明文密钥）、REST `/status` & `/queue/pending` 透出 `upgrade_audit` 摘要、Mode B 自动补齐闭环。
5. **运维增强接口与 WP-CLI（`Rest` + `Cli` + `BundleStore`）**：
   - 新增 `POST /snapshots/rebuild`、`POST /audit/run`、`GET /audit/status` 与 `wp evot audit`、`wp evot rebuild-snapshots`。

---

## v1.3.0 更新说明（历史安全里程碑）

1. **5 层 REST API 鉴权与防爆破体系（`Rest` + `Options` + `Admin`）**：
   - 新增 **IP 级滑动窗口防爆破限流**（10 分钟内同一 IP 鉴权连续失败 15 次 → 自动返回 `HTTP 429` 锁定 15 分钟，合法密钥通过后自动清零）；
   - Tab 5 新增 **「允许外部密钥远程接管」总开关（`remote_api_enabled`）**（纯用 Mode B 时可彻底关闭外部密钥入口）与 **可选 IPv4/IPv6/CIDR 白名单（`remote_api_ip_allowlist`）**；
   - 所有 `/wp-json/evolutiontranslate/v1/*` 响应强加 `Cache-Control: no-store`、`X-Content-Type-Options: nosniff`、`X-Robots-Tag: noindex, nofollow`，防止 CDN/代理误缓存敏感接口。
2. **彻底根治反射型 DOM XSS 与同源 SSRF 封堵（`FrontendSwitcher` + `DomExtractor`）**：
   - 浏览器语言推荐条彻底移除 `innerHTML` 拼接，改用纯 DOM API（`createElement` + `textContent` + 协议校验 `href`）与 `JSON_HEX_*` 安全编码；
   - `DomExtractor::fetchSourceHtml()` 强制同源主机校验（`isSameOriginUrl()`），非本站域名一律拦截拒发。
3. **快照目录锁死与纵深防御（`BundleStore` + `MigratorTrp` + `Notifier`）**：
   - 所有编译态 PHP 快照头部自动注入 `defined('ABSPATH') || exit;`，缓存目录自动生成 `.htaccess` 与 `web.config` 禁止直访；
   - 媒体/PDF 覆盖 URL 严格白名单 `http(s)://` 与站内相对路径 `/...`；`MigratorTrp` 动态表名强校验 `/^[A-Za-z0-9_]+$/`；邮件标题剔除 CRLF 控制字符防邮件头注入。

<details>
<summary><strong>查看历史核心版本亮点（v1.2.0 纯 API 全站托管引擎 · v1.1.0 增量巡检与邮件兜底）</strong></summary>

- **v1.2.0（纯 API 语义引擎 2.0 + 试翻沙箱 + 一键全站进度条）**：
  - 短数字索引（`"1".."25"`）替代 40 位 SHA-1 哈希立省 ~30% Token；输出上限提至 `16384`；
  - **5 维硬核质检 + 自动局部修复回路**（校验 `<b1>/<a1>` 配对、SKU/认证号、受保护品牌名、SEO 长度与漏翻，坏标签坚决拒写）；
  - `llm_effort` 极速省钱档自动适配 DeepSeek `reasoning_effort` 与 Gemini `thinkingBudget: 0`（提速 3–10 倍）；
  - 4 档翻译风格语气 + 9 大语种反翻译腔商贸指南 + **实时语义质量试翻沙箱（`POST /llm/preview`）** + 单页重翻（`POST /queue/retranslate`）+ Tab 5 全站托管进度条；阿拉伯语 RTL 字距高优先级锁定。
- **v1.1.0（本机毫秒级覆盖率重算 + 定时增量巡检 + 自愈邮件兜底）**：
  - 编辑保存文章自动 `<5ms` 本机重算覆盖率，大改跌破 `95%` 立即重挂 `noindex, follow` 门禁；
  - 新增毫秒级心跳接口 `GET /queue/pending` 与自愈邮件提醒（`Notifier`）；后台文章/页面/产品列表新增「多语言状态」徽章列；`POST /push` 返回精确 `purged_urls` 联动缓存精准刷新。

</details>

---

## 为什么我们比市面上的多语言插件更好？

市面上常见的 WordPress 多语言方案（TranslatePress、WPML、Polylang、Weglot、GTranslate）几乎都诞生于“前 AI 时代”，在外贸独立站与 Google SEO 实战中普遍存在 **5 个致命硬伤**。`EvolutionTranslate` 是从底层架构直接针对这些痛点重写的：

| 对比维度 | **EvolutionTranslate（本插件）** | TranslatePress | WPML | Weglot / GTranslate |
|---|---|---|---|---|
| **前台数据库开销** | **`0` 次 SQL 查询**（`O(1)` 编译态 PHP 快照直驻 OPcache） | 动辄 `500MB–1GB` `FULLTEXT` 字典大表，高并发慢查询拖垮服务器 | 多表复杂 JOIN + 拷贝整站多份文章记录，后台与前端均变慢 | 依赖外部代理/CDN 转发，存在延迟与第三方单点风险 |
| **翻译质量与语序** | **整句 `<b1>`/`<a1>` 块级重排**，带加粗/内链长句可按母语自然倒装，零 XSS 白名单还原 | 按 DOM 碎节点切词，加粗/链接前后割裂，阿语/俄语/西语语序生硬 | 靠人工逐页建副本或普通机翻接口，维护成本极高 | 普通机翻为主，难以做行业人设与买手词本地化 |
| **Google 多语收录保护** | **独创 `95%` 完稿收录门禁**：未达标页面与未收录归档页自动 `noindex` 且移出 `hreflang`/Sitemap，达标自动放行（归档页可选开启 v1.5.3 翻译收录通道） | 无完稿门禁，半成品机翻页直接喂给 Google，极易触发 **「已抓取-当前未编入索引」** | 需人工逐页管控索引状态，极易漏配 | 开通即全站暴露机翻页，易稀释全站抓取配额 |
| **多语 SEO（Title/Meta/FAQ）** | **Track A 母语买手词重写**（严格控字 `Title ≤ 65` / `Meta ≤ 158` + JSON-LD + 原生联动 Rank Math Sitemap） | 仅字面直译标题，且机翻 URL Slug 极易引发大面积 404/重定向 | 配置项极度繁琐，学习成本高 | 很难深度定制本地采购商搜索词 |
| **长期费用与扩展性** | **开源免费（GPL-2.0）**；静态页 SHA-1 永久锁零重翻费；支持**任意 AI 编程助手零 API 费接管**或直连 DeepSeek / Gemini / OpenAI / Claude 等最新模型 | Pro 年费 + 昂贵翻译额度 | 每年续费，多站点授权贵 | 按字数与月访问量阶梯收年费，流量一大账单飙升 |
| **外贸询盘转化闭环** | **原生内置 CF7 7 国校验本地化 + 自动在询盘邮件附带访客语种与来源外语 URL + 按页媒体/PDF 替换** | 需额外插件或手写代码折腾 | 表单联动配置复杂 | 难以无缝打通本地 CF7 与 CRM 归因 |
| **整页缓存兼容性** | 与 **`EvolutionCache`** 原生握手：精准隔离 `/es/`、`/ar/` 缓存 Key + 15ms 本机回环抽取 | 经常与整页缓存串语种或预热卡死 | 缓存预热体积翻倍，配置复杂 | 不适用本地页缓存体系 |

---

## 核心技术亮点（全部来自真实源码）

1. **`O(1)` 编译态快照引擎，前台零 SQL 查询**
   - 译文存放在轻量索引表（`wp_evot_segments`、`wp_evot_queue`、`wp_evot_media_map`），并按页编译为原生 PHP 数组快照（`wp-content/cache/evolution-translate/{lang}/bundle-{id}.php`），直接由 PHP OPcache 内存读取——**访客打开外语页时 `0` 次数据库查询**，数据库体积相比传统字典表缩小 `95%+`。
2. **块级 `<b1>` / `<a1>` 整句语序重排 + 现代 HTML5 安全隔离**
   - 传统插件遇到 `We ship <strong>30–45 days</strong> directly from <a href="/factory/">our factory</a>.` 会切成 3 段孤立词组导致语法崩坏；本插件用编号占位符整句送给 AI（`We ship <b1>30–45 days</b1> directly from <a1>our factory</a1>.`），让阿语、俄语、西语、法语按母语语序自然重排，再经严格白名单零 XSS 还原。
   - 单遍词法扫描严格隔离 `<script>`、`<style>` 与 `<!-- HTML 注释 -->`，原生保留 `popover`、`focusgroup`、`hidden="until-found"` 等现代属性，同时自动本地化 `<textarea>` 的 `placeholder` 与 `aria-label`。
3. **独创「95% 完稿收录门禁」保护 Google 权重**
   - 任何单页某语种覆盖率未满 **`95%`**（阈值可调）时，自动输出 `noindex, follow`，并将其从 `hreflang` 集群与 XML Sitemap 中隐藏；翻译达标瞬间自动解锁 `index, follow` 并写入 `hreflang` 与 Rank Math 多语 Sitemap。
   - 归档页按同样门禁管理：开启 **归档页翻译通道（v1.5.3，默认关）** 后，分类 / 标签 / 自定义分类法与 CPT 归档页整页扫描进全站词典（term 名称、描述、归档模板文案、SEO 标题/描述全覆盖），达标自动放行收录并进 hreflang 与分类 Sitemap；**从未扫描的归档页以及作者、日期、搜索、404** 严格兜底 `noindex, follow`，杜绝空壳页拖垮全站质量分。
4. **静态页永久锁死 + 日更文章全自动**
   - **静态页 SHA-1 永久锁定**：首页、产品页、工厂页精翻锁死（`status=2`），原文不变永远不重复花钱重翻；
   - **日更文章异步队列**：发布新博客自动入队，后台静默按设定好的品牌人设与术语锁完成语义翻译，支持 **DeepSeek / Google Gemini / OpenAI / Anthropic Claude** 全系最新模型或任意 OpenAI 兼容接口（Qwen / Moonshot / OpenRouter / 硅基流动 / vLLM），**模型 ID 完全开放手填、永不锁死旧版本**。
5. **开放 REST API，原生支持全系 AI Agent 一键接管与定时增量巡检（不绑死单一工具）**
   - 内置 `19` 个受高熵密钥（`X-EvolutionTranslate-Key`）保护的标准 REST 接口（`/wp-json/evolutiontranslate/v1/*`），涵盖毫秒级增量心跳 **`GET /queue/pending`**、单页精校 **`GET /inspector`** 与发信实测 **`POST /notify/test`**。
   - **不限定任何单一客户端**：无论你用的是 **Cursor、Claude Code（CC）、OpenAI Codex、Windsurf、ZCode、DSH、Antigravity**，还是任何能发 HTTP 请求的 AI Agent / 自动化脚本，在后台直接复制一条接管指令发给它，即可全自动完成「整站体检 → 设定人设 → 分批整页语义精翻 → 锁死 `status=2` → 放行 `95%` 收录门禁 → 刷新缓存 → 挂好每日增量巡检」全流程，**完全免额外翻译 API 费用**；并内置自愈邮件兜底提醒防漏翻。
6. **外贸独立站全链路转化细节拉满**
   - **20 种内置语种**（含 `ar / he / fa` 阿拉伯语、希伯来语、波斯语 RTL 从右到左自动切换 `<html lang dir="rtl">`）；
   - **5 套高定前端语言切换器 + 移动端独立展示位**：默认 `V1` `0px` 尖锐直角矢量国旗 + 大写语种码下拉；**桌面端与移动端解耦配置**，手机端可一键选择「① 顶部 Header 汉堡左侧自动挂载」或「② 左下角 / ③ 右下角仅移动端悬浮」（向上展开、适配 iPhone 安全区、避开右下角客服/返回顶部、桌面端零重复）；
   - **CF7 表单全链路本地化与归因**：内置法/西/俄/阿/葡/德/意 7 国表单校验提示词库，自动注入 `window.EVOT_LANG`，并在发往业务员的询盘邮件末尾自动标注 `Visitor Language` 与来源外语页面 URL；
   - **干净英文 URL + TranslatePress 无痛平替**：保持 `/es/about/`、`/ar/about/` 干净目录路径（不把 URL 机翻成乱码引发 404），支持一键仅回收旧 TranslatePress 里 `status=2` 的人工精品译文（自动丢弃 `status=1` 机翻垃圾），并原生兼容 `[language-switcher]` 短代码。

---

## 一、如何安装（30 秒上线）

### 方式 A：推荐直接上传 Release 安装包（支持后续后台一键自动更新）
1. 前往本仓库 [Releases 页面](https://github.com/evolution301/EvolutionTranslate/releases/latest) 下载最新版 **`evolution-translate.zip`**；
2. 登录 WordPress 后台 → **插件 → 安装插件 → 上传插件**，选择 ZIP 上传并点击**启用**；
3. 启用后插件会自动：
   - 创建轻量级索引表与 `wp-content/cache/evolution-translate/` 快照目录（自动写入 `.htaccess` + `web.config` 禁止直访）；
   - 生成专属高熵接口密钥（`X-EvolutionTranslate-Key`）；
   - 刷新伪静态规则并自动同步语种前缀给 `EvolutionCache`（如已安装）。
4. 后续发布新版本时，WordPress 后台「插件」页会自动收到 GitHub 官方 Release 更新提示，**一键升级、零授权码限制**。

> **环境要求**：WordPress `5.8+`、PHP `7.4+`（推荐 PHP `8.2+` 并开启 OPcache）、MySQL `5.7+` / MariaDB `10.3+`。

---

## 二、如何设置（5 分钟完成全站配置）

启用后，在 WordPress 左侧菜单点击 **EvolutionTranslate**，按后台顶部的 **5 个核心面板**依次配置即可：

### 第 1 步：语种与前端切换器（Tab 3：`语种与前端切换器`）
1. **选择源语言**（默认 `en` 英语）与**勾选目标语种**（支持 20 种主流外贸语种：`en, fr, es, ru, ar, pt, de, it, nl, pl, tr, ja, ko, zh, vi, th, id, he, fa, sv`）；
2. **挑选前端切换器样式**：内置 `v1`–`v5` 共 5 套样式（推荐默认 `v1`：`0px` 矢量国旗 + 大写语种码下拉，适配高端独立站审美）；
3. **配置移动端独立展示位（不藏进汉堡菜单）**：
   - 在 Tab 3 下方 **「移动端独立展示位」** 直接 4 选 1，右侧手机框实时预览（顶部 Header 汉堡左侧自动挂载 / 左下角仅移动端悬浮 / 右下角悬浮 / 随菜单折叠）；
4. **桌面端挂载到导航栏或任意位置**（三选一）：开启自动追加主导航、插入 `[evolution_lang_switcher preset="v1" radius="0" flags="1" label="code"]` 短代码（原生兼容旧 `[language-switcher]`），或在主题调用 `evolution_translate_switcher()`。

### 第 2 步：设定品牌人设、术语锁与 SEO（Tab 4：`品牌语义、术语锁与 SEO`）
1. **一键自动提取（零 API 费）**：自动扫描站点首页 / About / Contact（含 `Organization` JSON-LD、认证号、贸易术语、SKU 型号），合并保留手工词条，支持一键 AI 深度润色；
2. **微调 `品牌行业人设` 与 `术语锁`**：锁定品牌名与专业型号/认证代码（如 `Model X-200`、`ISO 9001:2015`、`CE`、`40HQ`、`MOQ`）；
3. **确认 `95% 完稿收录门禁`**：建议保持默认 `95%`。

### 第 3 步：选择翻译引擎 / 迁移旧站（Tab 5：`AI 接管 & 自动队列`）
- **模式 1：AI Agent 一键远程接管 + 每日增量巡检 & 邮件兜底（零额外 API 费、全系工具通用）**
  - 一键复制接管指令发给 Cursor / Claude Code / Codex / Windsurf / ZCode / Antigravity 等任意 AI 工具，即可全自动精翻、锁死 `status=2` 并建立每日增量巡检；
- **模式 2：纯 API 全站托管 & 语义自动引擎**
  - 支持 DeepSeek / Gemini / OpenAI / Anthropic Claude 与任意 OpenAI 兼容网关，配 4 档翻译风格、试翻沙箱与全站托管进度条；
- **（可选）TranslatePress 无痛迁移**：默认仅导入 `status=2` 人工已审精品词条，自动抛弃旧机翻垃圾。

---

## 三、日常如何使用？

1. **概览与 95% 收录大盘（Tab 1）**：实时查看各语种已锁词条数、平均覆盖率、Google 收录放行页数与异步队列进度。
2. **按页三栏双语校对台（Tab 2）**：逐页精校译文自动升为 `status=2` 永久锁死，支持为不同语种单独指定替换图片/PDF 规格书 URL。
3. **开放 25 个 REST API（`/wp-json/evolutiontranslate/v1/*`）与 WP-CLI**：

<details>
<summary><strong>点击展开：25 个 REST 接口清单与 WP-CLI 命令速查</strong></summary>

| # | 接口 | 方法 | 作用 |
|---|---|---|---|
| 1 | `/status` | `GET` | 读取全站语种、95% 门禁覆盖率、快照数、提醒模式、待翻篇数与 `upgrade_audit` 摘要 |
| 2 | `/settings` | `GET` / `POST` | 读写品牌人设、术语锁、门禁阈值、抓取超时、安全总开关/IP 白名单或轮换密钥 |
| 3 | `/rollback` | `POST` | 一键回滚上一次设置快照 |
| 4 | `/pages` | `GET` | 列出已发布页面/文章在各语种下的覆盖率与索引放行状态 |
| 5 | `/batches` | `GET` / `POST` | 拉取整页语义包（默认 `recheck=0` 只读、支持 `lang=all` 并集与 `raw_html` 注入、`limit` 为页面包上限） |
| 6 | `/recheck` | `POST` | 显式重算并写入 `coverage.php`（支持传 `raw_html`/`source_html` 获取 100% 确定性覆盖率） |
| 7 | `/inspector` | `GET` | 拉取单页三栏校对台详情与媒体/PDF 清单（纯只读） |
| 8 | `/push` | `POST` | 批量推回译文并重编快照（支持 `raw_html`/`source_html` 确定性复核），返回 `fetch_ok` 与 `purged_urls` |
| 9 | `/media` | `POST` | 保存或清空某语种的独立图片/PDF 替换映射并刷新该页缓存 |
| 10 | `/queue` | `GET` | 查看最近异步翻译队列记录与状态 |
| 11 | `/queue/pending` | `GET` | 毫秒级增量心跳接口（零 DOM 扫描，附主题模板变更检测与 `upgrade_audit` 摘要） |
| 12 | `/notify/test` | `POST` | 立即发送测试邮件验证站点 SMTP / `wp_mail()` 通道 |
| 13 | `/queue/enqueue` | `POST` | 将单篇或全站未满 `95%` 存量内容送入异步待译队列 |
| 14 | `/queue/run` | `POST` | 立即推进若干条后台大模型翻译队列任务 |
| 15 | `/queue/retranslate` | `POST` | 按新风格/术语表重翻指定页面或全站 `status < 2` 译文 |
| 16 | `/llm/preview` | `POST` | 实时语义质量试翻沙箱（4 段试翻 + 5 维质检，纯只读） |
| 17 | `/snapshots/compile` | `POST` | 手动全量重编 `O(1)` PHP 快照并可选重扫覆盖率 |
| 18 | `/snapshots/rebuild` | `POST` | 一键重建全部或指定语种编译快照、清 OPcache 并联动清 EvolutionCache |
| 19 | `/audit/run` | `POST` | 手动启动全站分片漏翻体检（可选 `full_site` / `sync` / `notify`） |
| 20 | `/audit/status` | `GET` | 读取最新升级/手动全站体检进度、A 类待补翻页与 B 类 `data-*` 提示明细 |
| 21 | `/audit/tick` | `POST` | 同步推进 1 批全站体检（供后台浏览器 2s 自动轮询或 AI 代理推进至 `done`） |
| 22 | `/audit/ignore-attr` | `POST` | 将指定技术 `data-*` 属性永久加入 `ignored_data_attrs` 并即时清除 B 类提示 |
| 23 | `/import-trp` | `GET` / `POST` | 预览并纯净回收 TranslatePress `status=2` 人工译文 |
| 24 | `/test-llm` | `POST` | 实测大模型 API 连通性 |
| 25 | `/profile/detect` | `POST` | 自动扫描首页 / About / Contact 生成品牌人设与合并术语锁 |

```bash
wp evot status                               # 查看各语种覆盖率、95% 门禁与队列状态
wp evot audit --full                         # 手动执行全站漏翻体检（区分 A 类入队与 B 类 data-* 提示）
wp evot rebuild-snapshots --lang=ar          # 重建编译态快照、清 OPcache 并联动清 EvolutionCache
wp evolutiontranslate scan                   # 扫描已发布页面/文章并更新覆盖率基线
wp evolutiontranslate queue                  # 推进/检查后台异步翻译队列
wp evolutiontranslate import_trp             # CLI 模式导入 TranslatePress status=2 译文
wp evolutiontranslate detect_profile --apply # 自动提取并合并品牌人设与术语锁
wp evolutiontranslate rotate_key             # 一键轮换 REST API 接管密钥
```

</details>

---

## 四、常见问题（FAQ）

1. **为什么刚装完打开 `/es/` 页面源码看到 `noindex, follow`？**
   这是 `95% 完稿收录门禁` 正在保护你的网站，防止半成品混排页面被 Google 抓走拉低整站评分。翻译覆盖率达到 `95%` 后会自动解锁 `index, follow` 并进入 `hreflang` 与 Sitemap。
2. **我已经装了 TranslatePress，切过来会丢 URL 权重或 404 吗？**
   不会。本插件保持干净的目录式结构（`/es/original-slug/`、`/ar/original-slug/`），不篡改英文 slug，且默认兼容 `[language-switcher]` 短代码。
3. **会和 `EvolutionCache` 或 Cloudflare 冲突导致串语种吗？**
   不会。已与 `EvolutionCache` 自动同步语种前缀配置，各语种整页缓存 Key 100% 独立，推回译文时自动按页精准刷新缓存。
4. **停用插件会删掉我的翻译数据吗？**
   不会。停用仅清理定时任务，完整保留全部翻译表与配置。

---

## 五、Evolution301 AI 建站「四大金刚」开源底座

`EvolutionTranslate` 是 **[Evolution301](https://github.com/evolution301)** 开源 AI 建站基础设施套件的 **第 4 块拼图**，四个项目从服务器、设计系统、性能引擎到多语言全链路原生打通：

| 环节 | 开源项目 | 协同亮点 |
|---|---|---|
| **1. 服务器与安全底座** | **[wp-vps-migration-kit](https://github.com/evolution301/wp-vps-migration-kit)** | 自动编排 Docker + Redis + OPcache/JIT + 直连容器 WP-Cron + Nginx/Apache 默认封死 `evolution-translate/` 编译快照目录并对 REST 接口加 C 级限流 |
| **2. 品牌视觉与设计系统** | **[brand-vi-architect](https://github.com/evolution301/brand-vi-architect)** | 建站前先确立唯一 VI 2.0 视觉规范、多语种与阿拉伯语 RTL 排印基准，从源头防止多语切换炸版 |
| **3. 整页缓存与双 100 加速** | **[EvolutionCache](https://github.com/evolution301/EvolutionCache)** | 与本插件共享 VI 2.0 后台视觉并原生内核级握手：语种前缀自动同步、翻译定稿精准按页清缓、外语页自动预热、首屏切换器 `data-ec-keep="1"` 零误伤 |
| **4. AI 原生语义多语言** | **[EvolutionTranslate](https://github.com/evolution301/EvolutionTranslate)**（本仓库） | 前台 0 SQL 编译态快照、`<b1>/<a1>` 语序重排、95% 收录门禁与全系 AI Agent 零 API 费接管 |

---

## 验证与开发

本插件自带零外部依赖的回归测试套件（`v1.5.3` 共 **970 项断言**）：

```bash
php -l evolution-translate.php
node --check includes/Assets/admin.js
php tests/run-tests.php
```

## 开源协议

本项目基于 [GPL-2.0-or-later](./LICENSE) 开源，由 **[Evolution301](https://github.com/evolution301)** 维护，属于 **Evolution301 AI 建站开源基础设施套件**。
