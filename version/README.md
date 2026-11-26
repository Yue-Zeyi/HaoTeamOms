# 部署包 / 更新包存放目录

命名建议：

- 完整部署包：`HaoTeamOMS_bt_v1.0_YYYYMMDD.zip`
- 增量更新包：`HaoTeamOMS_update_v1.0.YYYYMMDD.zip`

约定：

- 部署包只放运行时代码、`vendor`、构建产物、安装向导和建表脚本，不含 `.env`、`install.lock`、`runtime` 日志与用户上传图片
- 更新包只放本次变更文件，升级时保留 `.env`、`install/install.lock` 与 `public/storage/{products,photos,photos_tmp}`
- 压缩包本身不提交 Git（见 `.gitignore`），仅在本目录留存发布文件
