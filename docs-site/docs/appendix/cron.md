# 定时任务

所有定时任务由 `schedule:run` 统一调度，宝塔只需要配置**一条**计划任务（每分钟执行一次）：

```bash
cd /www/wwwroot/oms && /www/server/php/83/bin/php think schedule:run >> runtime/schedule.log 2>&1
```

> 宝塔「计划任务 → Shell 脚本」界面里执行周期选择「每分钟」，脚本内容**不要**再写前面的 `* * * * *`。请把 PHP 路径换成实际版本，如 `/www/server/php/82/bin/php` 或 `/www/server/php/85/bin/php`，详见[安装部署 · 配置定时任务](/guide/install#cron)。

## 任务清单

| 频率 | 命令 | 作用 |
|---|---|---|
| 每分钟 | `product:offline` | 商品定时下架到点执行 |
| 每分钟 | `notify:dispatch` | 消息通知投递（站内信 / 邮件 / 企微 / Webhook） |
| 每分钟 | `follow:tick` | 跟进任务到期 / 逾期推进 |
| 每分钟 | `export:run` | 执行数据导出中心的后台异步导出任务 |
| 每分钟 | `product:import-run` | 上游商品全量导入后台任务（分批续跑 / 进度） |
| 每分钟 | `product:sync-run` | 上游商品目录同步任务（自动上架/恢复上架/同步下架，限频自动续跑） |
| 每分钟 | `openapi:push` | 开放 API 订单回推与异步处理 |
| 每分钟 | `openapi:dispatch` | 开放 API 事件回调投递与重试 |
| 每 5 分钟 | `order:close` | 关闭超时未支付的订单（默认 15 分钟） |
| 每 5 分钟 | `wecom:retry-events` | 重试企业微信失败事件 |
| 每天 02:30 | `wecom:sync-contacts` | 同步企业微信通讯录与客户 |
| 每天 03:00 | `data:clean` | 按保留策略清理日志 / 照片 / 孤儿文件 |
| 每天 04:00 | `product:sync` | 为各渠道创建商品同步任务（按渠道自动上架/恢复上架开关执行，并做上架对账） |
| 每天 05:00 | `license:heartbeat` | 授权心跳 |
| 每天 09:00 | `notify:report` | 经营日报 |

> 每日固定时间任务按「当日是否已执行」判断，若整点被长任务占用锁错过，会在后续分钟补跑一次。

## 手动执行

排障时可单独触发某个任务，或指定 `schedule:run` 只跑某一项：

```bash
php think schedule:run --task=product:sync   # 只执行指定任务
php think product:sync --dry-run             # 预览参与同步的渠道
php think product:sync --channel=5 --offline # 指定渠道只做同步下架（等同后台按钮）
php think product:sync-run                   # 立即续跑排队中的商品同步任务
php think data:clean --dry-run               # 预览数据清理
php think license:activate                   # 手动授权激活
php think list                               # 查看全部可用命令
```

## 检查运行状态

- 后台 **系统设置 → 关于系统** 会显示定时任务健康状态
- 查看日志：`tail -n 100 runtime/schedule.log`
- 若要确认宝塔计划任务是否在执行：宝塔「计划任务」页面有执行日志，或检查 `runtime/cron/` 下的每日执行日期文件与 `runtime/cron/schedule.lock`

::: tip 调度锁
`schedule:run` 自带文件锁（`runtime/cron/schedule.lock`），上一轮没跑完时下一轮自动跳过，不会堆积并发。
:::
