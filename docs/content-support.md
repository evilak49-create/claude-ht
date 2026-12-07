# 语言、站点内容与在线客服 API

接口统一使用前缀 `/api/v1`。成功响应使用 `{"data": ...}`，客服接口需要 `Authorization: Bearer <token>`。其余接口支持未登录访问。

## 语言发现与语言包

| 方法与路径 | 返回的 `data` |
|---|---|
| GET `/languages` | `default` 为 `zh-CN`。已启用的 `languages[]` 按后台排序，每项包含 `code`、`label`、`pack_url`、`pack_version`。 |
| GET `/languages/{code}/pack` | `code`、`version`、`messages`。其中 `messages` 是语言键到文案的对象。语言不存在或停用时返回 404。 |

进入页面时加载已保存语言的包，首次使用默认语言。用户切换时先按 `pack_url` 获取语言包，包加载成功后更新界面语言，再带新语言重新获取当前页的业务内容。按语言代码和包版本识别本地缓存。加载失败时继续使用当前语言并允许重试。

`messages` 使用平铺键。公共导航保留 `home`、`invest`、`close` 等既有键，子页面包括 `account.changePassword`、`funds.confirmWithdrawal`、`rental.confirmRental`、`investment.confirmInvestment`、`engagement.send` 和 `notices.depositCredited`。读取带点键时使用 `messages[key]`。

## 站点内容与帮助中心

以下接口接受 `language` 查询参数，默认 `zh-CN`，英语使用 `en`。传入未启用的语言返回 422。

| 方法与路径 | 返回的 `data` |
|---|---|
| GET `/content` | `language`，以及 `home.tagline`、`rental.terms`、`about.body`、`support.name`、`support.greeting`、`support.avatar_url`、`help.payout_slug` 等嵌套字段。每个叶节点都是内容对象。 |
| GET `/content/versions` | `language` 与 `versions`。`versions` 使用完整键名作为属性，例如 `versions["home.tagline"]`，值包含 `version` 和 `translation_status`。可传 `keys[]=home.tagline&keys[]=help.bep20.body`，最多 50 个键。默认返回站点内容键，指定帮助键时仅返回已发布文章的键。 |
| GET `/help/articles` | 已发布文章数组，依次包含 `id`、`slug`、`sort_order`、`title` 内容对象。 |
| GET `/help/articles/{slug}` | 文章详情，包含列表字段及 `body` 内容对象。文章不存在或停用时返回 404。 |
| GET `/help/payout-address` | 配置为「如何获得 BEP20 地址」入口的文章详情，结构与普通详情相同。 |

内容对象示例

```json
{
  "text": "按月签约，按天结算租金",
  "source_text": "按月签约，按天结算租金",
  "version": 3,
  "translation_status": "pending"
}
```

| 译文状态 | 展示规则 |
|---|---|
| `source` | `text` 为简体中文原文或语言无关的值。 |
| `translated` | `text` 为对应最新中文版本的译文。 |
| `pending` | 最新译文待生成，`text` 为当前中文原文。 |
| `failed` | 最新译文生成失败，`text` 为当前中文原文。队列可重试。 |
| `missing` | 没有可用的译文记录。业务接口可能仍返回其继承的中文文本。 |

渲染时取 `text`。界面语言保持用户选择。页面可每隔数秒重新获取对应内容接口，或通过 `/content/versions` 比较版本及状态后重新加载字段。同一个版本也可能从 `pending` 或 `failed` 变为 `translated`。更新只作用于显示内容，可保留输入、滚动位置等页面状态。项目名称轮询原项目接口；项目的可见性按该接口判断。

## 在线客服

### GET `/support/conversation`

恢复当前会员的会话。可传 `language`，客服头像、名称和欢迎语会以当前语言配置返回。
响应中的 `data` 包含以下字段。

| 字段 | 类型 | 含义 |
|---|---|---|
| `id` | 整数 | 会员会话标识 |
| `language` | 字符串 | 解析后的当前语言 |
| `avatar_url` | 字符串或空值 | 客服头像地址 |
| `name`、`greeting` | 内容对象 | 客服名称和欢迎语 |
| `messages` | 数组 | 最近 25 次问答中的消息，从早到晚排列 |
| `next_before_exchange_id` | 整数或空值 | 用于读取更早消息。通过 `before_exchange_id` 查询参数传回 |

每条消息包含字符串 `id`、整数 `exchange_id`、UUID `request_id`、`role`（`member` 或 `assistant`）、纯文本 `message`、`language` 和 ISO 8601 `created_at`。会员消息另含 `state`，取值 `processing`、`answered`、`failed`。选择新语言后，已保存的消息保持各自发送时的语言。

### POST `/support/messages`

```json
{
  "message": "如何获得 BEP20 地址？",
  "language": "zh-CN",
  "request_id": "93fabc9f-063e-44c3-a41c-6d6ec626be09"
}
```

`message` 必填，最多 2000 字符。`language` 可选，默认简体中文。`request_id` 可选，建议客户端发出每条新问题时生成一个 UUID，并沿用该 UUID 重试相同文案和语言。省略时由服务器生成。

| 状态 | 客户端处理 |
|---|---|
| 201 | 新问题获回复，展示 `data.question` 和 `data.reply`。 |
| 200 | 同一请求获回复，按消息 `id` 更新会话。 |
| 202 | 同一请求处理中，`data.reply` 为空，可重读会话或重试同一请求。 |
| 409 | 同一 UUID 已用于不同问题或语言。 |
| 422 | 请求字段或语言无效。 |
| 429 | 发送频率超限，每分钟最多 12 次。 |
| 503 | AI 服务暂时不可用，问题已保存。可使用响应里的 `data.request_id` 重试。 |

201、200、202 及 503 均包含 `data.conversation_id`、`data.request_id`、`data.state`、`data.question` 和 `data.reply`。客服根据已发布帮助文章生成回复，缺少可引用的已发布文章时返回当前语言的帮助中心未覆盖提示。

## 后台配置与运行

Filament 的「内容与客服」包含「站点文案」「帮助文章」「语言包」。运营编辑站点和文章的简体中文原文，并指定帮助排序、发布状态和收款地址文章。客服头像可填写 HTTPS 图片地址或站内绝对路径。界面语言键由语言包管理。

后台「默认 AI」预填 DeepSeek 官方 Chat Completions 地址 `https://api.deepseek.com/chat/completions` 和模型 `deepseek-flash`。在后台填入 DeepSeek API 密钥并点击「测试并启用」，连接通过后会加密保存配置并安排补译。环境变量接入可填写 `CONTENT_AI_KEY`。使用其他兼容服务时可配置完整地址 `CONTENT_AI_ENDPOINT` 和模型 `CONTENT_AI_MODEL`，响应须包含 `choices[0].message.content`。`CONTENT_AI_TIMEOUT` 默认 15 秒。

启用数据库队列或兼容队列，并运行 `php artisan queue:work`。保存原文后系统会安排翻译，启用新语言后会补译现有原文。需要重新派发缺失或失败的译文时可运行 `php artisan content:translate`，也可加 `--language=en`。初始中英文语言包与站点内容随数据库迁移写入。
