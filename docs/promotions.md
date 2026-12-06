# 会员活动与团队 API

本页所有路径都以 `/api/v1` 开头。发送 `Accept: application/json` 和 `Authorization: Bearer <token>`。成功响应示例均省略外层 `{"data": ...}`。金额以整数美分返回，100 美分等于 1 USD。日期为 UTC ISO 8601。未登录返回 `401`，不存在的比赛或不支持的任务路径返回 `404`，请求参数错误或业务条件未满足返回 `422`。前端仅在成功响应且 `credited_cents > 0` 时显示到账金额。

## 代理争霸

| 方法 | 路径 | 用途 |
|---|---|---|
| GET | `/activities/agent-contest` | 获取当前比赛。两期之间返回上一期。首次开赛前可返回下一场 |
| GET | `/activities/agent-contest/{contest}` | 按期获取比赛，例如查询上期是否已过期 |
| POST | `/activities/agent-contest/{contest}/claim` | 领取指定期奖金，请求体为空 |

GET 响应示例

```json
{
  "status": "settled",
  "contest": {
    "id": 12,
    "number": "2026-W49",
    "starts_at": "2026-12-01T00:00:00.000000Z",
    "ends_at": "2026-12-07T00:00:00.000000Z",
    "next_starts_at": "2026-12-08T00:00:00.000000Z",
    "settled_at": "2026-12-07T00:00:03.000000Z",
    "prize_cents": 100000
  },
  "podium": [
    {"rank": 1, "phone": "138****1234", "activated_count": 3, "prize_cents": 50000},
    {"rank": 2, "phone": "139****5678", "activated_count": 0, "prize_cents": 30000},
    {"rank": 3, "phone": "136****9012", "activated_count": 0, "prize_cents": 20000}
  ],
  "rankings": [
    {"rank": 1, "phone": "138****1234", "activated_count": 3, "prize_cents": 50000},
    {"rank": 2, "phone": "139****5678", "activated_count": 0, "prize_cents": 30000},
    {"rank": 3, "phone": "136****9012", "activated_count": 0, "prize_cents": 20000}
  ],
  "my_rank": {"rank": 1, "phone": "138****1234", "activated_count": 3, "prize_cents": 50000, "claim_status": "claimable"}
}
```

| `status` | 界面行为 |
|---|---|
| `unconfigured` | 尚未配置，`contest` 为 `null` |
| `upcoming` | 倒计时使用 `starts_at` |
| `active` | 倒计时使用 `ends_at`，使用接口实时榜单 |
| `confirming` | 显示「排名确认中」，倒计时使用 `next_starts_at` |
| `settled` | 展示最终榜单，倒计时使用 `next_starts_at` |
| `closed` | 展示最终榜单，领奖期限已过 |

`podium` 最多三行。开赛前或定榜前，每个位置仍可返回名次奖金，此时 `phone` 和 `activated_count` 为 `null`，`rankings` 为空。定榜后 `rankings` 含前三名及其他真实上榜会员。未上榜时 `my_rank: null`。奖金状态 `none` 表示此名次无奖金，`pending` 表示待定榜，`claimable` 表示可领取，`claimed` 表示已领取，`expired` 表示逾期。仅在 `claimable` 时展示领取操作。

POST 成功返回 `{"contest_id":12,"claim_status":"claimed","credited_cents":50000,"balance_cents":92000}`。同会员、同一期的重复领取返回此前入账金额和当前余额。下期开始时间到达时，未领取奖金过期。

## 砸金蛋

| 方法 | 路径 | 参数 |
|---|---|---|
| GET | `/activities/golden-egg` | 无 |
| POST | `/activities/golden-egg/smash` | `{"request_id":"egg-action-N7c6"}` |

GET 响应示例

```json
{
  "round": {"id": 5, "number": 2, "target_cents": 1000, "progress_cents": 999, "chances": 1, "status": "in_progress"},
  "recent_winners": [{"phone": "138****1234", "credited_cents": 1000, "won_at": "2026-12-02T08:00:00.000000Z"}],
  "invite_url": "https://front.example/?invite=INVITE123"
}
```

POST 满额后响应示例

```json
{
  "awarded_cents": 1,
  "progress_cents": 1000,
  "credited_cents": 1000,
  "balance_cents": 3300,
  "completed_round": {"id": 5, "number": 2, "target_cents": 1000, "progress_cents": 1000, "chances": 0, "status": "completed"},
  "round": {"id": 8, "number": 3, "target_cents": 1000, "progress_cents": 0, "chances": 0, "status": "in_progress"}
}
```

未满额时 `credited_cents` 为 0，`completed_round` 为 `null`。结果弹窗用 `awarded_cents` 和 `progress_cents`，主页面用 `round`。中奖滚动信息来自最近 20 条实际满额到账记录。`round.chances` 含每轮免费首砸、每日免费机会和邀请机会，按此顺序使用。每日机会在新加坡时间 00:00 刷新，不累积，也不会随轮次重置。每轮免费首砸至少保留一分差额，避免靠连续开启新轮重复入账。每位新好友第一次完成注册为邀请者当前轮增加一次机会。无机会返回 `422`。每次操作创建独立的 `request_id`，网络重试沿用同一个值，支持最长 64 个字符的字母、数字、`_` 和 `-`。重试保留原操作的结算结果，并返回最新的余额和当前轮。

## 邀请任务

| 方法 | 路径 | 参数 |
|---|---|---|
| GET | `/activities/invite-tasks` | 无 |
| POST | `/activities/invite-tasks/{kind}/claim` | `kind` 为 `rental` 或 `investment`。请求体为 `{"tier_id":3}` |

GET 响应示例

```json
{
  "rental": {"tier_id": 3, "position": 1, "progress": 3, "target": 3, "reward_cents": 1000, "status": "claimable"},
  "investment": {"tier_id": 4, "position": 1, "progress": 1, "target": 2, "reward_cents": 1500, "status": "in_progress"}
}
```

两类任务均返回一张卡。状态为 `in_progress`、`claimable`、`completed` 或 `unconfigured`。全部领取或尚未配置时 `tier_id`、`position`、`target`、`reward_cents` 为 `null`，`progress` 为 0。领取成功返回 `credited_cents`、`balance_cents` 和响应结构与 GET 相同的 `tasks`。按响应刷新两张卡。出租资格在首次审核通过时记录，投资资格在首次购买成功时记录。领取时当前类的进度清零，领取前已达标的额外人数也计入已结束的档位。重试提交同一个 `tier_id`，以便读取该档的领取结果。

## 团队与返佣

| 方法 | 路径 | 参数 |
|---|---|---|
| GET | `/team` | `level` 为 1、2 或 3，默认 1。可传 `page`，默认 1 |
| POST | `/team/commission/claim` | `{"request_id":"commission-action-Ef34"}` |

GET 响应示例

```json
{
  "total_members": 10,
  "level": 2,
  "claimable_cents": 1200,
  "rates_bps": {"1": 800, "2": 300, "3": 100},
  "members": [
    {"phone": "138****1236", "registered_at": "2026-12-02T06:00:00.000000Z", "active": true, "commission_cents": 300}
  ],
  "pagination": {"page": 1, "per_page": 30, "total": 3, "last_page": 1}
}
```

`total_members` 与 `claimable_cents` 均统计三个层级。`pagination.total` 统计所选层级。`commission_cents` 包含该成员已领取和未领取的历史返佣。`rates_bps` 返回当前配置，100 基点是 1%。每笔实际到账按当时的层级比例计算，并四舍五入至美分。投资发放的金额包含每笔一并到账的本金。

POST 成功返回 `{"credited_cents":1200,"balance_cents":6200,"claimable_cents":0}`。一次转入三个层级可领取金额。没有可领取金额返回 `422`。每次操作的 `request_id` 要求与砸蛋一致，重试沿用同一个值。

## 管理后台

在 Filament 的「会员活动」中设置比赛、邀请任务档位、金蛋额度及三级佣金比例。比赛按 UTC 配置，开赛后设置锁定。调度器每分钟运行 `promotions:settle-contests`。管理员也可在比赛列表点「确认最终排名」，随后在比赛详情查看最终排名和领取时间。排名以结束时刻为界，出租到期时间恰好等于结束时间的账号已到期。奖金池按 50%、30%、20% 分配，以最大余数补齐不足一美分的差额，余数相同时名次靠前者优先。补位奖金无需入账，由平台保留。

邀请任务以后台创建顺序追加档位，已有会员领取的档位锁定。金蛋目标和首砸比例保存到每轮记录，修改只作用于后续新轮。返佣比例作用于后续实际到账流水。初始配置的金蛋目标为 10 USD、首砸比例 90%，三级返佣初始为 0。比赛和任务档位由管理员配置后向会员开放。
