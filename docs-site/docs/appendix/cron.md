# 定时任务

所有定时任务由 `schedule:run` 统一调度，宝塔只需要配置**一条** crontab：

```bash
* * * * * cd /www/wwwroot/站点目录 && php think schedule:run >> runtime/schedule.log 2>&1
```

## 任务清单

| 频率 | 命令 | 作用 |
|---|---|---|
| 每分钟 | `product:offline` | 商品定时下架到点执行 |
| 每分钟 | `notify:dispatch` | 消息通知投递（站内信 / 邮件 / 企微 / Webhook） |
| 每分钟 | `follow:tick` | 跟进任务到期 / 逾期推进 |
| 每 5 分钟 | `order:close` | 关闭超时未支付的订单（默认 15 分钟） |
| 每天 02:30 | `wecom:sync-contacts` | 同步企业微信通讯录与客户 |
| 每天 03:00 | `data:clean` | 按保留策略清理日志 / 照片 / 孤儿文件 |
| 每天 04:00 | `product:sync` | 与上游在售列表比对，自动下架 |
| 每天 05:00 | `license:heartbeat` | 授权心跳 |
| 每天 09:00 | `notify:report` | 通知日报 |

## 手动执行

排障时可单独触发某个任务：

```bash
php think product:sync --dry-run      # 预览上游下架比对，不真删
php think data:clean --dry-run        # 预览数据清理
php think license:activate            # 手动授权激活
```

::: tip 调度锁
`schedule:run` 自带文件锁，上一轮没跑完时下一轮自动跳过，不会堆积并发。
:::
