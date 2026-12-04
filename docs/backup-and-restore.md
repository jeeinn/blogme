# 备份与恢复指南

本文提供 `blogme` 在生产环境下的最小备份集合与恢复步骤。

## 1. 最小可用备份集（推荐）

以下 4 项可覆盖绝大多数迁移与恢复场景：

- `db.sqlite`（文章、用户、标签、导航等核心数据）
- `config.json`（站点配置与当前主题名）
- `public/uploads/`（封面与正文图片上传）
- `public/themes/`（主题模板、主题本地化、自定义主题）

## 2. 可重建目录（通常不需要备份）

以下目录是运行期镜像或缓存，可由程序重新生成：

- `storage/cache/`
- `storage/runtime/`
- `storage/logs/`
- `storage/rate_limit/`

## 3. 仅备份 `public/ + config.json + db.sqlite` 是否可行

可以运行，但有前提：

- `public/themes/` 已包含你要保留的主题改动，并且目标环境代码版本兼容。

否则会丢失主题模板或主题语言改动，建议始终备份 `public/themes/`。

## 4. 备份示例

Linux/macOS:

```bash
tar -czf blogme-backup-$(date +%F).tar.gz \
  db.sqlite \
  config.json \
  public/uploads \
  public/themes
```

Windows PowerShell:

```powershell
$date = Get-Date -Format 'yyyy-MM-dd'
Compress-Archive -Path db.sqlite,config.json,public\uploads,public\themes -DestinationPath "blogme-backup-$date.zip" -Force
```

## 5. 恢复步骤（最小操作）

1. 部署同版本代码（或先 `git checkout` 到目标版本）。
2. 停止 Web 服务（避免恢复中读写冲突）。
3. 覆盖恢复：`db.sqlite`、`config.json`、`public/uploads`、`public/themes`。
4. 确认目录可写：`public/uploads`、`public/themes`、`storage/runtime`。
5. 启动服务并验证：
   - 后台可登录
   - 文章与图片可访问
   - 主题样式正常

## 6. 目录说明

- 当前版本仅使用 `public/uploads` 与 `public/themes` 作为运行期内容目录。

## 7. 后台「备份与恢复」

后台管理的「系统」分组中提供「备份与恢复」页面（`后台 → 系统 → 备份与恢复`），可对网站数据进行打包备份与恢复：

- **备份内容**：`db.sqlite`（通过 `VACUUM INTO` 生成一致性快照）与 `config.json`，打包为 ZIP。
- **存储位置**：项目根目录的 `data/`。手动备份文件名 `db_backup_{YYYYMMDDHHIISS}.zip`；恢复前自动创建的回滚点文件名 `db_restorepoint_{YYYYMMDDHHIISS}.zip`。
- **管理操作**：创建备份、列出归档、按条目下载、从列表恢复、导入外部 ZIP 恢复、手动删除。当前为纯手动备份（无自动备份任务），因此**不做自动清理**——归档会持续占用磁盘空间，不需要时请手动删除。
- **恢复流程**：恢复前自动对当前状态创建一个回滚点（列表中带「自动回滚点」标签），随后断开数据库连接、清理残留 journal/wal、以原子方式替换 `db.sqlite` 与 `config.json`、重连并做 `PRAGMA integrity_check`；任一步失败会自动从回滚点还原。恢复成功后强制登出并要求重新登录（避免覆盖 users 表后的幽灵登录越权）。
- **恢复来源**：列表中的任意归档（含回滚点）均可恢复；也可导入外部 ZIP（需 ≤2MB，且仅含 `db.sqlite` + `config.json` 两个条目）。
- **校验**：ZIP 逐条校验——条目白名单严格为 `db.sqlite` 与 `config.json`、`db.sqlite` 需匹配 SQLite 文件头、`config.json` 需为合法 JSON、体积上限保护；解压一律使用固定目标名，忽略包内文件名，杜绝 Zip Slip 路径穿越。
- **安全**：创建、恢复、导入、删除均需登录且校验 CSRF；下载需登录；下载/恢复/删除对文件名做白名单正则与目录穿越校验。`data/` 不通过静态路由对外暴露，已加入 `.gitignore`。

> 说明 1：`data/` 在本功能中作为**备份输出目录**重新启用，与第 1 节「最小可用备份集」的手动备份互不冲突。
> 说明 2：归档仅含数据库与站点配置，**不含 `public/uploads` 与 `public/themes`**。恢复后图片与主题沿用目标站点现有文件；迁移到全新环境时仍需按第 1 节单独携带这两个目录。
> 说明 3：自动回滚点可被删除（删除时会二次强警告），删除后将无法通过该回滚点回退本次恢复。
