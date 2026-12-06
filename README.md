# sub2api-bind-page

Sub2API 的 QQ 绑定码生成页，单文件 PHP，无需数据库。配合 AstrBot 插件 [astrbot_plugin_sub2api_checkin](https://github.com/xynidc/astrbot_plugin_sub2api_checkin) 使用：已登录 Sub2API 的用户在这里生成 8 位一次性密钥（10 分钟有效），回到 QQ 群发送 `/<指令前缀> link 密钥` 完成平台账号绑定。

页面同时提供「QQ 号换绑」：生成换绑密钥后，用新 QQ 完成绑定，机器人会自动解绑同一站点账户下的旧 QQ。

## 文件说明

| 文件 | 说明 |
| --- | --- |
| `index.php` | 绑定码生成页 + 机器人验码/核销 API |
| `inject.js` | 可选：向 Sub2API 控制台侧边栏注入「QQ 绑定」入口 |
| `blacklist.example.txt` | 黑名单示例，复制为 `blacklist.txt` 后使用 |

## 部署

1. 把 `index.php` 放到 Sub2API 站点根目录下的 `bind/` 子目录（最终地址如 `https://api.example.com/bind/`），要求 PHP 7.4+；
2. 修改 `index.php` 顶部的 `SHARED_SECRET` 为一串随机长密钥，并与 AstrBot 插件配置中的 `bind_api_secret` 保持一致；
3. 保证 `bind_data/` 目录对 php-fpm 用户可写（首次生成时自动创建），建议同时禁止外部访问该目录；
4. 复制 `blacklist.example.txt` 为 `blacklist.txt`，按需添加黑名单，保存即生效；
5. 全程使用 HTTPS。

### 可选：控制台侧边栏入口

若希望用户在控制台内直接进入绑定页，可用 nginx `sub_filter` 把 `inject.js` 注入前端 `index.html`：

```nginx
location / {
    sub_filter '</body>' '<script src="/bind/inject.js"></script></body>';
    sub_filter_once on;
    proxy_set_header Accept-Encoding "";
    proxy_pass http://127.0.0.1:8080;
}
```

菜单链接指向 `/bind/`，如部署路径不同请同步修改 `inject.js` 中的 `a.href`。

## 配置项（index.php 顶部常量）

| 常量 | 默认值 | 说明 |
| --- | --- | --- |
| `SHARED_SECRET` | 占位符 | 验码共享密钥，必须与插件 `bind_api_secret` 一致 |
| `CODE_TTL` | `600` | 绑定码有效期（秒） |
| `MAX_PER_IP` | `10` | 每 IP 每天最多生成的绑定码数量 |
| `SITE_NAME` | `Sub2API` | 页面展示的站点名 |
| `COMMAND_PREFIX` | `api` | 与插件「指令前缀」一致，用于页面内的指令提示 |
| `BLACKLIST_FILE` | `blacklist.txt` | 黑名单文件路径 |

## 机器人接口

请求需带签名，签名算法为 `HMAC-SHA256(SHARED_SECRET, "<action>:<code>")` 的十六进制字符串：

| 接口 | 说明 |
| --- | --- |
| `?api=verify&code=<码>&sign=<签名>` | 只查询，不核销，返回邮箱 |
| `?api=consume&code=<码>&sign=<签名>` | 核销绑定码（一次性） |
| `?api=blacklist&code=&sign=<签名>` | 下发黑名单 `{邮箱: 原因}` |

成功返回 `{"ok": true, ...}`，失败返回 `{"ok": false, "error": "..."}`。

`verify` 成功时额外返回 `mode`：普通绑定为 `bind`，通过「QQ 号换绑」生成的密钥为 `rebind`，插件据此在新 QQ 绑定成功后解绑旧 QQ。

## 黑名单格式

`blacklist.txt` 每行一条，`邮箱：原因`（冒号全角半角均可，原因可留空），`#` 开头为注释，邮箱不区分大小写。每次生成绑定码时实时读取。

## 许可证

[AGPL-3.0](./LICENSE) © [xynidc](https://github.com/xynidc)
