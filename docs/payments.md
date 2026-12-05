# 充值和提现接口

会员接口基础路径为 `/api/v1`。请发送 `Accept: application/json` 和 `Authorization: Bearer <token>`。成功响应使用 `data`，金额字段为整数分。稳定币充值按 1:1 计入美元钱包。USDT 提现支持 BEP20 和 TRC20，网络以会员收款账户配置为准。

## 会员接口

| 方法和路径 | 请求 | 返回 data |
| --- | --- | --- |
| `GET /deposits/methods` | 无 | 数组，每项 `token`、`network`、`contract`、`confirmations`，仅列已开放的组合 |
| `POST /deposits/address` | `token` 和 `network`，均必填 | `token`、`network`、`address`，二维码由前端使用 `address` 本地生成。同一会员同一网络复用地址 |
| `GET /deposits/status` | 可选 `after`。如查询选定充值方式的确认中记录，同时传 `token` 和 `network` | `confirming`、`credited`、`cursor`、`has_more`、`balance_cents` |
| `GET /deposits/records` | 可传 `page`、`status`（`confirming`、`credited` 或 `below_precision`），以及一对含起止日的新加坡检测日期 `date_from`、`date_to` | 充值记录及精确链上金额 `transfer_amount`。分页元数据中的 `credited_cents` 和 `confirming_cents` 是所选日期内的合计，不受状态筛选或页码影响 |
| `POST /deposits/checks` | `token` 和 `network`，均必填，须已获取充值地址 | 以 202 返回查询状态。同一组合确认期间复用现有查询 |
| `GET /deposits/checks` | `token` 和 `network`，均必填 | 未发起时返回 `null`，否则返回 `status`（`checking`、`credited`、`chain_pending` 或 `timed_out`）和 `amount_cents` |
| `GET /payout-address` | 无 | `network` 和 `address`，未绑定为 null |
| `PUT /payout-address` | `address`，与会员收款账户网络匹配的地址 | `network` 和 `address`。保存后替换原地址 |
| `GET /withdrawals/settings` | 无 | 提现确认信息，金额相关字段为 null |
| `POST /withdrawals/quote` | `amount_cents` | 完整提现确认信息，一并返回当前余额和 `can_submit` |
| `POST /withdrawals` | `amount_cents`、`confirmed_address`、`confirmed_fee_cents`、`token`、`network`、`payment_password`（会员 6 位支付密码），请求头 `Idempotency-Key` | 提现详情和 `balance_cents`。新申请 201，重复提交已成功的同一申请 200 |
| `GET /withdrawals/records` | 可传 `page`、`status`（`processing`、`completed` 或 `failed`）及一对含起止日的新加坡申请日期 `date_from`、`date_to` | 会员提现详情数组。分页元数据的 `completed_cents` 和 `processing_cents` 按日期范围汇总申请金额，不受状态筛选或页码影响 |
| `GET /withdrawals/{withdrawal}` | 提现编号 | 当前会员的提现详情 |

### 充值状态轮询

- 首次进入全站会话且没有本地游标时省略 `after`，用返回的 `cursor` 初始化。往后传上次保存的 `cursor`。如需读取历史入账，可传 `after=0`。单页最多 50 笔，`has_more=true` 时用返回的游标立即续读。
- `confirming` 返回最新最多 25 笔待确认记录，用于充值页。`token` 和 `network` 只筛选该列表。`credited` 返回所有代币和网络在游标之后确认入账的记录，用于全站刷新余额和显示实际到账提示。前端按记录 `id` 去重，处理后保存游标。
- 单笔包含 `id`、`status`、`token`、`network`、`confirmations`、`required_confirmations`、`amount_cents`、`wallet_entry_id`、`detected_at`、`credited_at`。待确认状态为 `confirming`，入账状态为 `credited`。完成入账后才有 `amount_cents`、`wallet_entry_id` 和 `credited_at`。
- 网关暂时无法分配地址时返回 503 `deposit_address_unavailable`。组合未开放返回 404。切换组合时立即清空旧地址及二维码，再请求新组合。

### 提现确认与余额

确认信息包含 `enabled`、`token`、`network`、`address`、`minimum_cents`、`fee_cents`、`amount_cents`、`received_amount_cents`、`total_debit_cents`、`balance_cents`、`can_submit`。

示例中会员余额 15000 分，申请提现 4000 分，手续费为 0 时实际到账 4000 分。如果管理员配置了 200 分手续费，实际到账 3800 分。两种情况下总扣款都是 4000 分，提交后余额为 11000 分。提交前地址或单笔手续费变化时返回 409 `withdrawal_quote_changed`，`data` 为刷新后的完整确认信息。前端更新面板并保留金额，等待会员再次主动确认。余额不足、低于最低金额、未开放和输入错误等情形使用 422。

`Idempotency-Key` 使用 1 至 64 个英文字母、数字或 `_.:-`，建议每次发起提现确认生成一个 UUID。同一次网络重试保留同一标识及请求体。一个已成功标识再次用于不同请求体返回 409。确认面板更新而尚未产生申请时，可以沿用原标识或使用新标识再提交。

提现详情包含 `id`、`wallet_entry_id`、`refund_wallet_entry_id`、`status`、`token`、`network`、`address`、`amount_cents`、`fee_cents`、`total_debit_cents`、`received_amount_cents`、`transaction_hash`、`created_at`。提交后用 `wallet_entry_id` 定位资金明细。`processing` 覆盖待审核及转账中，`completed` 表示已确认到账，`failed` 表示已确认失败。失败时把含手续费的整笔扣款退还钱包，原支出保留，退款记为独立正向流水。

## Filament 管理后台

「资金」菜单提供充值网络、充值代币合约、会员充值地址、充值与资金归集、USDT 提现设置和提现审核。管理员可设置两条网络各自的归集地址，维护代币合约与确认数，查询链上交易及归集结果，并审核、拒绝退款或放行提现。

初始两条充值网络均关闭，启用前需填写实际代币合约及归集地址。合约创建后可修改启用状态和确认数，合约标识保留用于核对原有充值。停用会阻止前端选择该方式，支付回调仍受理已分配地址和已登记合约的转账。金额按美元分截断，数据库保留链上原始金额。小于 1 美分的转账在后台标记 `below_precision`。两条 USDT 提现规则默认开启，最低 10 USDT，手续费默认 0，可在 Filament 修改。分段私钥出款需要对应网络有已启用的付款地址，并已配置签名服务。

## 支付网关适配协议

当前实现为项目自定义的网关适配协议。生产接入需由实际支付网关或适配服务实现以下协议，负责链上钱包及签名、代币合约识别、事件最终性和归集或转账。应用环境变量为 `PAYMENTS_GATEWAY_URL`（HTTPS 根地址）、`PAYMENTS_GATEWAY_TOKEN`（Bearer token）、`PAYMENTS_WEBHOOK_SECRET`（高熵、至少 32 字符的回调密钥）。不同环境使用独立网关凭据。调度器每分钟运行 `payments:dispatch`，转账或归集等待最终通知时每隔 5 分钟提交同一幂等编号。

| 应用发往网关 | JSON 字段 | 处理约定 |
| --- | --- | --- |
| `POST /addresses` | `reference=address:{network}:{member_id}`、`network`、`member_reference` | 返回 `{"address":"..."}`，同一编号始终返回相同地址。一个地址在该网络归属一个会员 |
| `POST /deposit-checks` | `reference=deposit-check:{id}`、`token`、`network`、`contract`、`address`、`expires_at`（ISO 8601） | 接单后返回 200/202。按地址和合约查询已广播的转账，并持续查询至指定时间，使用原有签名充值回调报告检测和确认结果。重复编号复用查询。普通充值回调继续处理迟到的转账 |
| `POST /payouts` | `reference=withdrawal:{id}`、`token=USDT`、`network=BEP20`、`address`、`amount_cents` | 接收并跟踪转账，最终通过签名回调报告结果。重复编号对应同一笔链上转账 |
| `POST /sweeps` | `reference=sweep:{deposit_id}:{attempt}`、`token`、`network`、`contract`、`address`（归集目标）、`source_address`、`source_transaction_hash`、`source_transfer_index`、`amount`（链上十进制字符串） | 接收并跟踪归集，最终通过签名回调报告结果。归集完成后会员余额保持原入账结果 |

出站请求的 `Idempotency-Key` 与 JSON `reference` 相同。接受请求可返回 200/202，网关收到重复编号时保留相同链上操作并重发已知终态回调。在超时或结果未知时继续按原编号核对。只在确认资金转移未发生且不会再发生时报告 `failed`，例如确认原交易未广播且已终止或链上已最终失败。归集确认失败后，管理员可安排下一次尝试，获得新编号。网关应查询链上状态并校验最终性，确保报告失败的前次尝试不会随后成功。

回调发送到 `POST /api/v1/payments/callback`，请求头 `Content-Type: application/json`、`X-Payment-Timestamp`（Unix 秒，允许五分钟偏差）、`X-Payment-Signature`（`HMAC-SHA256(secret, timestamp + "." + exactRawBody)` 的小写十六进制）。接受后返回 204，同样事务可重复通知。临时失败重试时使用新时间戳计算签名。

| 事件 `type` | 其他字段 |
| --- | --- |
| `deposit` | `network`、`token`、`contract`、`address`（会员充值地址）、`transaction_hash`、`transfer_index`（交易内转账索引，0 起）、`amount`（十进制字符串，最多 18 位小数）、`confirmations` |
| `payout` | `reference`、`status`（`completed` 或 `failed`）、`address`（原收款地址）、`amount_cents`（原申请金额）。成功时 `transaction_hash` 必填，失败可附 `failure_reason` |
| `sweep` | `reference`、`status`（`completed` 或 `failed`）、`network`、`address`（原归集地址）。成功时 `transaction_hash` 必填 |

交易哈希支持 64 位十六进制及可选 `0x` 前缀。充值回调在收到转账时发布一次，随后更新确认数，达到后台要求后幂等入账。确认阈值按首次检测时的合约设置保存。网关在转账达到约定链上最终性时报告入账阈值，并重新验证先前检测的事件。未知会员地址或未知合约返回 404，信息冲突或终态不一致返回 409。签名错误返回 401。

### 自有签名服务

配置 `PAYMENTS_CUSTODY_URL`（自有签名服务 HTTPS 根地址）和 `PAYMENTS_CUSTODY_TOKEN`（仅后台服务使用的凭据）。签名服务在自有服务器生成并加密保存 TRC20、BEP20 私钥，持有独立加密主密钥。Laravel 只保存公开充值地址和 `key_reference`，接受签名结果的回调继续使用配置的支付回调密钥。已配置自有签名服务后，新地址申请和新批次归集使用该服务。用于查链的 `/deposit-checks`、充值回调和出款沿用原网关协议。

| 请求 | 字段和结果 |
| --- | --- |
| `POST /addresses` | `reference=address:{network}:{member_id}`、`network`、`member_reference`。返回 `address` 和 `key_reference`，同一编号返回同一个地址和编号。 |
| `POST /addresses/resolve` | `reference=resolve-address:{network}:{member_id}`、`network`、`member_reference`、数据库中的原 `address`。在签名服务用原私钥核验地址，成功后返回同一个地址和其 `key_reference`。没有匹配的私钥时返回失败。 |
| `POST /sweeps` | 原归集字段，再附 `key_reference` 和 `fee_payer=platform`。按全额 `amount` 提交代币转账，平台独立提供链上手续费；来源地址、链、合约和目标地址必须匹配签名服务的授权。 |

签名服务用 `key_` 加 8–80 位字母、数字、下划线或短横返回不含私钥的编号，私钥和密文留在签名服务。新归集批次确认时锁定签名服务，超时重试时使用原签名服务和原编号；以前已发出的批次继续走原网关。新配置上线前，使用两条链的测试地址验收旧地址核验、归集手续费、链上回调和超时重复提交。会员钱包沿用整数美分精度，充值记录保留原始链上金额。

平台人员从归集预览查看来源地址，手工向 TRC20 地址转入 TRX、向 BEP20 地址转入 BNB，再经二次验证发起归集。自有签名服务检查来源地址已确认的手续费余额。余额不足时，后台显示「待补手续费」，达到费用要求后继续处理原批次。充值和代币归集均按原始到账金额处理。

自有签名和查链服务的双测试网部署与验收见 [chain-service/README.md](../chain-service/README.md)。
