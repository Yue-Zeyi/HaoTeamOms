# 存储配置

「存储配置」Tab 选择图片与材料的存储方式。

<AnnotatedImage src="/shots/admin/setting-storage.jpg" alt="系统设置 · 存储配置" :points="[
  { x: 30, y: 18, text: '图片存储方式：本地磁盘（默认）/ 阿里云 OSS / 腾讯云 COS / 七牛 Kodo' },
  { x: 30, y: 42, text: '云存储凭证：AccessKey 等，密钥字段脱敏保存，留空表示不修改（截图已打码）' }
]" caption="系统设置 · 存储配置（截图已打码）" />

::: tip 切换驱动不用迁移
数据库里存的就是 URL。切换时**绝不删除本地文件**——本地老图 URL 永久有效，云端新文件是完整 URL，两者共存。
:::

::: danger 切云存储后必须配 CORS
在存储控制台允许站点域名跨域，否则管理端海报合成会因 Canvas 跨域失败。
:::
