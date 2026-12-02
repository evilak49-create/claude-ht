# 租赁网管理后台

后台使用 Laravel 13 和 Filament 5。管理员在 `/admin/login` 使用邮箱和密码登录，登录后进入 `/admin`。会员端使用 `/api/v1`，接口请求、金额单位、状态和各模块示例见 [API 文档](docs/API.md)。

## 本地启动

需要 PHP 8.3 或更新版本、Composer，以及已启用的 `pdo_sqlite`、`intl` 和 `zip` 扩展。Windows 上可用 `php --ini` 查找 PHP 配置文件，并在其中启用 `extension=pdo_sqlite`。用 `php -m` 查看已加载的扩展。

从项目根目录进入 `Admin`。首次初始化时执行以下命令。

```powershell
Set-Location Admin
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
php -r 'file_exists("database/database.sqlite") || touch("database/database.sqlite");'
php artisan migrate
php artisan make:filament-user --panel=admin
```

根据命令提示输入管理员姓名、邮箱和密码。后续启动只需在 `Admin` 目录运行：

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

打开 [管理后台登录页](http://127.0.0.1:8000/admin/login)，使用刚创建的账号登录。已有 `.env` 和数据库的工作区只需执行 `php artisan migrate` 更新数据库。邀请地址的域名通过 `MEMBER_FRONTEND_URL` 配置。

## 运营与后台任务

- 「出租与投资」管理项目、申请字段、租金和周期，审核出租申请，查询投资订单及处理异常。后台项目配置金额以整数美分录入，例如 500 表示 5 USD。
- 「会员与账务」查询会员、邀请关系、余额和逐笔资金流水。
- 「资金」管理网络、代币合约、充值记录和归集，审核提现。充提默认关闭。使用实际的支付适配网关、网络归集地址和代币合约配置后才开放，协议见 [充值和提现接口](docs/payments.md)。
- 「会员活动」配置代理争霸、金蛋、邀请任务和三级返佣。版本初始值和开放条件见 [活动与团队](docs/promotions.md)。
- 「内容与客服」管理语言包、共享租赁条款、首页和关于页面、帮助文章及客服资料。译文及 AI 客服使用支持 Chat Completions 的服务，配置见 [内容与客服](docs/content-support.md)。

本地分别在两个终端运行以下命令。调度器处理租金、投资发放、活动定榜及支付任务，队列处理内容翻译。

```powershell
php artisan schedule:work
php artisan queue:work
```

线上由进程管理器运行队列 worker，并每分钟执行一次 `php artisan schedule:run`。支付和 AI 的真实服务需要独立配置。测试使用隔离数据库和 HTTP 测试响应。

## 验证

```powershell
php artisan test
php artisan route:list --path=api/v1
php artisan schedule:list
```
