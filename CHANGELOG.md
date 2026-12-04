# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

本文件从 v0.7.1 开始记录，此前版本不追溯。

## [Unreleased]

## [0.7.1] - 2026-12-04

### Added

- 后台新增三态主题切换（跟随系统 / 浅色 / 深色），入口位于侧栏「发表新文章」按钮旁。偏好保存在浏览器本地，不影响读者看到的前台外观；跟随系统模式会随系统外观实时变化，刷新后保持选择。
- 新增本变更日志 `CHANGELOG.md`，按 Keep a Changelog 规范记录版本变更。

### Changed

- 发版流程调整：推送版本 tag 后由 CI 自动创建 Release 并附带安装包与校验文件，不再手动创建，避免两者冲突。

### Fixed

- 深色模式下编辑区配色刺眼：接入 Milkdown Crepe 官方暗色主题变量，写作区与整体暗色外观一致。
- 修复推送 tag 时 CI 自动创建 Release 因同名 Release 已存在而失败的问题。

[Unreleased]: https://github.com/jeeinn/blogme/compare/v0.7.1...HEAD
[0.7.1]: https://github.com/jeeinn/blogme/compare/v0.7.0...v0.7.1
