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

## 7. 后台「备份与导出」

后台管理的「系统」分组中提供「备份与导出」页面（`后台 → 系统 → 备份与导出`），可直接对网站数据进行打包备份：

- **备份内容**：`db.sqlite`（通过 `VACUUM INTO` 生成一致性快照）与 `config.json`，打包为 ZIP。
- **存储位置**：项目根目录的 `data/`，文件名格式为 `db_backup_{YYYYMMDDHHIISS}.zip`。
- **管理操作**：列出已有备份、按条目下载 ZIP、手动删除指定备份。当前为纯手动备份（无自动备份任务），因此**不做自动清理**——备份会持续占用磁盘空间，不需要时请手动删除。
- **安全**：创建与删除需登录且校验 CSRF；下载需登录；下载与删除均对文件名做白名单正则与目录穿越校验。`data/` 不通过静态路由对外暴露，已加入 `.gitignore`。

> 说明：`data/` 在本功能中作为**备份输出目录**重新启用，与第 1 节「最小可用备份集」的手动备份互不冲突。若要完整恢复站点，仍建议同时保留 `public/uploads` 与 `public/themes`。
