# Device Login

电脑上发起登录，手机确认后完成。手机已经登录同一个账号，不用再输密码，也不用打开相机扫码。

Device Login 是独立插件，不属于 Nomen 本体，按 Apache-2.0 发布。
它需要 Nomen 1.21 或更新版本（提供 `/api/mobile/status` 和 `mobile.status` 钩子）。

## 装着它

把目录放进 `plugins/device-login/`，然后：

```bash
php bin/nomen plugins migrate device-login
php bin/nomen plugins enable device-login
```

启用后，登录页的「更多登录方式」里会多一项「在手机上登录」；已登录用户的手机菜单里会多一项「登录确认」。
插件的 Android / App 端走 `/api/mobile/status`，需要给对应 OAuth 客户端开放 `mobile.status` 和 `device-login` 两个 scope。

## 怎么走

1. 电脑打开登录页，选「用手机登录」，填上账号的用户名或邮箱，页面会显示两位数字码。
2. 手机上打开登录确认页（网站上的「登录确认」页面，或已接入的 App），同一账号下会看到待确认请求：浏览器 / 系统、粗略地点、电脑上的数字码和剩余时间。网站端在手机上打开其他页面时也会持续检查，有待确认请求会浮出一个「确认登录」入口。
3. 核对电脑屏幕上的两位数字码后点「确认登录」，电脑端会自动完成登录；点「取消」或过期则不会登录。
4. 同一账号同时只保留一个待确认请求；新请求会让旧请求失效。

App / 服务端集成可以用 `Authorization: Bearer <设备令牌>` 调 `/api/mobile/status`（返回
`sections['device-login'].pending`），再带同一个 Bearer 调 `POST /device-login/approve` / `deny`，参数 `id`。
浏览器会话则用页面自带的 CSRF 令牌；两种渠道都要求令牌带 `device-login` scope，网页确认页用已登录会话。

## 设置

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `ttl` | `90` | 确认请求有效期，60–120 秒 |
| `poll_interval` | `1000` | 电脑端、手机确认页和手机站点后台检查确认状态的间隔，250–10000 毫秒（手机端换算成秒，最少 1 秒） |

设置值在「接入点」或插件设置页里改，存 `config/plugins/device-login.settings.json`。

## 安全口径

- 数据库只存电脑端 token 的 SHA-256；明文 token 只在这个浏览器里使用。
- 确认请求绑定发起它的账号（用户名或邮箱）和电脑浏览器会话；其他账号的手机看不到，也批不了。
- 一次性消费；确认后由电脑端原子地取走，重复请求拿不到第二次。
- 同一账号只保留一个 pending；默认 90 秒过期；创建、轮询、确认分别限流。
- 手机端只看得到当前账号自己的待确认请求；确认动作显示设备、地点和数字码。
- 确认 / 拒绝写入活动日志（`auth.device.approved` / `auth.device.denied`）。

## 扩展点

| 钩子 | 用途 |
| --- | --- |
| `devicelogin.created` | 请求创建后触发，参数是目标账号 id、`redirect_to` 和设备名 |
| `devicelogin.device.label` | 改写设备名称 |
| `devicelogin.approval.allowed` | 返回 `false` 拒绝这次确认，参数是请求行和用户 id |
| `devicelogin.approved` | 手机确认后触发，参数是请求行、用户 id |
| `devicelogin.denied` | 手机取消后触发，参数是请求行、用户 id |
| `devicelogin.login` | 电脑端完成登录前触发，参数是用户行 |

## 许可

Apache-2.0，见 [LICENSE](LICENSE)。
