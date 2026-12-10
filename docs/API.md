# 租赁网 API v1

本地基址为 `http://127.0.0.1:8000/api/v1`。表格中的路径均相对该基址。Filament 后台使用独立的管理员登录 `/admin/login`。

## 联调约定

- 请求发送 `Accept: application/json`。带 JSON 请求体时发送 `Content-Type: application/json`。
- 会员接口发送 `Authorization: Bearer <access_token>`。令牌由注册或登录接口返回，有效期 30 天。退出撤销本次令牌，修改密码撤销该会员所有令牌。
- 金额字段使用整数美分，`1250` 表示 `12.50 USD`。USDT、USDC 按支付模块约定以 1:1 记入 USD 钱包。资金明细的负数为支出。
- 日期时间返回 ISO 8601 UTC。自然日和每日发放时点按 `Asia/Singapore` 判断。投资自选日期为 `YYYY-MM-DD`，首尾两天均计入。
- 成功响应外层为 `{"data": ...}`。分页列表额外返回 `meta`，包含 `page`、`per_page`、`total` 和 `last_page`。活动团队及客服的游标或分页信息见各模块文档。
- 内容请求统一传 `language`，默认 `zh-CN`，英文为 `en`。内容对象包含 `text`、`source_text`、`version`、`translation_status`。界面显示 `text`，译文未就绪时继续轮询内容并保留表单输入。
- 出租申请、购买投资和提交提现需要 `Idempotency-Key`。每次新操作生成独立键，网络异常重试使用原键和原参数。出租与投资的键允许字母、数字、点、下划线、冒号和连字符，长度为 8–100 字符。成功重放返回原始响应及 `Idempotency-Replayed: true`。提现及活动的重试细节见各模块文档。

## 语言包

`GET /languages` 返回已启用语言和版本，`GET /languages/{code}/pack` 返回对应语言的界面文案。两个接口公开可缓存，每次复用前通过 `ETag` 校验。客户端发送 `If-None-Match` 后，文案内容没有变化时返回 `304 Not Modified`，变化时返回完整的新版本。

## 会员与首页

| 方法 | 路径 | 登录 | 输入和成功响应 |
|---|---|---|---|
| GET | `/auth/region` | 否 | 根据连接 IP 离线查询，返回两位 `country` 代码或 `null`。 |
| GET | `/auth/register/captcha` | 否 | 返回验证码 `id`、PNG 数据地址 `image` 和有效期 `expires_in`。 |
| POST | `/auth/register` | 否 | `phone`、`password`、`password_confirmation`、`captcha_id`、`captcha_answer` 必填。可传 `phone_country`、`telegram`、`whatsapp`、`invite_code`、`name`。201 返回登录凭据及会员。验证码在核对时一次性消费。 |
| POST | `/auth/login` | 否 | `phone`、`password` 必填。200 返回登录凭据及会员。 |
| POST | `/support/guest` | 否 | 必填 `message`，可传 `language`。依据已发布帮助文章、公开文案素材和站点文案返回 `reply`，无需会员登录。 |
| POST | `/auth/logout` | 是 | 空请求体。200 返回 `logged_out: true`。 |
| GET | `/me` | 是 | 200 返回会员对象。 |
| PUT | `/me/password` | 是 | `current_password`、`password`、`password_confirmation`。200 返回 `logged_out: true`。 |
| GET | `/home` | 是 | 可传 `language`。200 返回 `balance_cents`、`currency`、`active_rental_count`、`today_income_cents`、`total_income_cents`、`tagline` 内容对象和 `business_date`。 |
| GET | `/announcements` | 否 | 已发布的公告，按发布时间降序。可传 `language`，返回 `id`、`title`、`body`、`body_html`、`published_at` 和 `translation_pending`。 |
| GET | `/member/announcements` | 是 | 同上，排除当前会员已隐藏的公告。 |
| POST | `/announcements/{announcement}/dismiss` | 是 | 在当前会员账号下隐藏该公告。空请求体，返回 `dismissed: true`。 |

注册和登录以带国家码的手机号识别会员，例如 `+6581234567`。手机号按 E.164 样式归一化。会员邀请链接从推广管理的域名列表中随机选用一个已启用的域名。没有已启用域名时使用配置的前台地址。链接参数为 `invite`，注册时将该值传入 `invite_code`。登录响应的 `data` 包含 `access_token`、`token_type: "Bearer"`、`expires_in` 和 `member`。会员对象包含 `id`、`name`、`phone`、`avatar_url`（当前可为 null）、`invite_code`、`invite_url`、`balance_cents`、`currency`、`created_at`。

首页收益只统计钱包已入账的出租、投资发放、团队返佣及活动奖励。投资以单次实际入账全额计算。充值和提现退款计入余额及流水。清理缓存由前端清理设备上的站点缓存。

公告优先显示当前版本的译文。标题或正文的译文尚未入库时，该字段显示中文原文。默认 AI 已启用且当前语言有未同步的字段时，`translation_pending` 为 `true`，打开的公告弹窗会定时重新读取。前端展示富文本时使用已清理的 `body_html`。

## 出租

| 方法 | 路径 | 用途 |
|---|---|---|
| GET | `/rentals/projects` | 已开放项目，按后台排序。可传 `language`。 |
| GET | `/rentals/projects/{project}` | 项目详情及共享租赁条款 `terms`。可传 `language`。`registration_tutorial_slug` 对应已发布的注册教程，未配置时为 `null`。 |
| POST | `/rentals/applications` | 提交前端确认的租金、周期、条款与账号资料。返回 201 及出租记录。 |
| GET | `/rentals/applications` | 查询会员自己的出租记录。可传 `status`、`page`、`per_page`、`language`、`date_from` 和 `date_to`（新加坡提交日期，含起止日）。`meta` 返回所选时间段的状态数量、出租中每日收益及实际已获收益，金额单位为分。 |
| GET | `/rentals/applications/{application}` | 按申请 ID 定位会员自己的单条记录。可传 `language`。 |

项目对象包含 `id`、`name` 内容对象、`icon_url`、`is_open`、`cost_cents`、`daily_cents`、`days`、`total_cents`、`return_percent` 和有序的 `application_fields`。参考成本为 0 时 `return_percent` 为 null。申请字段包含 `key`、`label`、`label_content`、`type`、`required`。支持的 `type` 为 `text`、`textarea`、`password`、`email`、`number`。输入值按字符串提交。

提交示例

```json
{
  "project_id": 1,
  "daily_cents": 500,
  "days": 30,
  "terms_version": 2,
  "terms_accepted": true,
  "account_data": {"account": "sample"},
  "language": "zh-CN"
}
```

记录包含 `id`、`project_id`、`name`、`icon_url`、`status`、`review_reason`、`cost_cents`、`daily_cents`、`days`、`paid_days`、`received_cents`、`created_at`。`icon_url` 读取出租项目当前的图标，未上传时为 `null`。状态为 `pending` 待审核、`active` 出租中、`expired` 已到期、`rejected` 审核未通过、`cancelled` 已取消。审核通过次日新加坡时间 12:00 发放首笔，使用申请时保存的租金和天数。出租申请无需支付参考成本。账号资料由后台审核页查看，会员记录接口省略该字段。

`commission_paused` 表示当前暂停状态，`skipped_days` 为已跳过的结算天数，`processed_days` 等于 `paid_days + skipped_days`。暂停期间跨过的结算日不入账且不顺延，恢复后从下一次结算起继续发放。列表可用 `status=paused` 筛选暂停中的订单，`status=active` 只返回正常发放的出租订单。`meta.status_counts` 分别统计这两类订单，`meta.active_daily_cents` 排除当前暂停的订单。

## 商城

商城商品读取已开放且配置了商城售价的出租项目。后台可独立关闭商城商品出租。商品列表、购买结果、购买记录列表和单条记录均返回布尔字段 `can_rent`。已购记录在可操作状态且项目允许出租时返回 true。关闭出租后，出租接口返回 HTTP 409（project_closed），会员仍可购买和提货。后台另设每个账号的提货费。下单时保存成交价、单个提货费和 30 天操作期限。一笔订单按数量生成独立的账号购买记录。下单时后台不分配账号。

| 方法 | 路径 | 用途 |
|---|---|---|
| GET | /shop/products | 商品名称、图片、商城售价及单个提货费。 |
| GET | /shop/orders | 分页列出会员自己的账号购买记录，可传 page、status、language。 |
| POST | /shop/orders | 以 project_id、quantity、unit_price_cents、pickup_fee_cents 确认购买，扣减可用余额。 |
| GET | /shop/items/{item} | 读取单个已购账号的状态、当前出租条件和租赁条款。 |
| POST | /shop/items/{item}/rent | 核对 daily_cents、days、terms_version 和 terms_accepted，提交后立即进入出租中。 |
| POST | /shop/items/{item}/pickup | 按购买记录保存的单个提货费扣款并进入待交付。 |
| GET | /shop/items/{item}/delivery | 会员本人读取已交付账号的 `email`、`app_password` 和可选 `notes`。保留 `details` 文本，兼容历史交付；响应禁止缓存。 |

写入请求需要 Idempotency-Key。30 天仅限制提交时间。有效期内提交的出租按完整的约定周期结算，首笔租金于次日新加坡时间 12:00 发放。有效期内已付费的提货可在期限结束后交付。出租期满、完成交付和未操作过期均为终态。

## 资金明细

| 方法 | 路径 | 用途 |
|---|---|---|
| GET | `/wallet/entries` | 会员流水，由新到旧。可传 `direction=all|income|expense`、`page`、`per_page`、`from`、`to`（新加坡日期，含起止日）。`meta.summary` 返回所选时间段的收入和支出总额，`meta.days` 返回本页涉及日期按收支筛选后的完整笔数和净额，金额单位为分。 |
| GET | `/wallet/entries/{entry}` | 根据提现提交返回的 `wallet_entry_id` 或其他流水标识定位。 |

流水包含 `id`、`type`、`reference`、`amount_cents`、`balance_after_cents`、`currency`、`direction`、`status`、`withdrawal_id`、`activity_kind`、`created_at`。`type` 为 `deposit` 充值、`withdrawal` 提现、`withdrawal_refund` 提现退款、`rental` 出租租金、`investment_purchase` 投资支出、`investment` 投资发放、`commission` 返佣或 `activity_reward` 活动奖励。活动子类型为 `agent_contest`、`golden_egg` 或 `invite_task`。已记账流水的状态为 `posted`，提现支出用 `processing`、`completed` 或 `failed`。失败退款单列正向记录。

## 错误处理

| HTTP 状态 | 客户端处理 |
|---|---|
| 401 | 清除当前凭据并打开登录页。 |
| 404 | 记录不可读取。可能已隐藏、无该记录或属于另一会员。 |
| 422 | 使用 `errors` 字段定位表单提示，保留输入。 |
| 409 | 根据 `code` 处理当前状态的冲突。 |
| 429 | 依据 `Retry-After` 或退避策略稍后重试。 |
| 503 | 外部服务暂不可用，按对应模块说明重试。 |

会员及公开 API 无应用层请求次数配额。验证码、身份验证、提现支付密码校验及防重复提交规则按各接口说明执行。外部服务返回 429 时，客户端根据 `Retry-After` 等待。

通用业务冲突例子

```json
{
  "code": "project_quote_changed",
  "message": "项目条件已更新，请重新确认。",
  "data": {"price_cents": 10200, "daily_cents": 400, "days": 30, "total_per_share_cents": 12000}
}
```

项目报价变化、条款无法读取或变化、项目关闭、余额不足、幂等键冲突涉及 `project_quote_changed`、`terms_unavailable`、`rental_terms_changed`、`project_closed`、`insufficient_balance`、`idempotency_conflict`。报价变化后保留已录入信息或份数，根据新报价让会员再次确认。此类冲突不创建业务记录或扣款。

## 模块文档

- [充值、提现和支付网关](payments.md)
- [代理争霸、砸金蛋、邀请任务及团队](promotions.md)
- [语言包、站点文案、帮助中心及 AI 客服](content-support.md)
