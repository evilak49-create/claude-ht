# 后台改版实施计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task.

**Goal** 按已确认的九个模块实现后台改版并同步会员端所需交互。
**Architecture** 复用 Filament 资源及 Laravel 服务，使用独立的迁移补齐字段。Vue 继续使用现有接口层与会话状态。
**Tech Stack** Laravel、Filament、SQLite、Vue、Vite。
**Spec** [后台改版需求](../../后台改版需求.md)。

## 实施顺序

- [ ] 核对分仓状态并运行现有后台测试。
- [ ] 会员及角色，覆盖临时密码、重设支付密码、禁用、权限和流水。
- [ ] 出租、商城和活动，覆盖交易快照、到点结算及返佣、提货和榜单。
- [ ] 推广和数据概览，覆盖归因、时间边界、币种与去重。
- [ ] 资金，覆盖链上唯一性、出款超时防重、退款、归集二次验证。
- [ ] 内容、客服、系统，覆盖公告免打扰、原文回退、凭证保护及账号限制。
- [ ] 集成验证，分仓推送，线上核对提交、登录入口、队列和关键业务。
