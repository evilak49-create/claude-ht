# 自有签名与查链服务

Node.js 24、SQLite、TronWeb 和 ethers。服务仅绑定 `127.0.0.1`，通过 HTTPS 提供分配地址、查链复核、归集和分段私钥出款接口。

- 测试环境使用 TRON Nile 和 BNB Smart Chain Testnet（链 ID 97）。
- 生产环境使用 TRON 主网和 BNB Smart Chain（链 ID 56），只配置两条链的 USDT。使用独立的 Unix 用户、监听端口、数据库、加密主密钥、接口令牌和回调密钥。设置 `CHAIN_MODE=mainnet`、`CHAIN_CALLBACK_ORIGIN` 和生产配置文件。已绑定的测试钱包库无法在主网打开。
- 生产后台通过 `PAYMENTS_CUSTODY_URL`、`PAYMENTS_CUSTODY_TOKEN`、`PAYMENTS_CUSTODY_CA` 和 `PAYMENTS_WEBHOOK_SECRET` 对接。TronGrid 接入密钥可通过 `CHAIN_TRON_API_KEY_FILE` 配置。
- BEP20 主网可配置 `networks.BEP20.receiptRpc`，默认使用 BNB Chain 官方节点。主节点查交易回执返回 HTTP 403 时，备用节点仅接收交易哈希用于查询。扫描、签名和交易广播仍使用原节点。

## 服务和密钥

- `rental-chain-test.service` 运行签名、查链、回调和归集。
- `rental-chain-backend-test.service` 运行独立 Laravel 账本，使用单独数据库和回调凭据。
- `CHAIN_MASTER_FILE` 是部署时生成的 32 字节随机密钥文件。钱包库用 AES-256-GCM 加密私钥，并绑定钱包编号、会员归属、网络和地址。服务凭据、主密钥、数据库和 TLS 私钥均在仓库之外，受服务器文件权限保护。测试备份恢复需要数据库和主密钥。
- `/addresses/resolve` 仅返回匹配成员和网络且已能用私钥验证的公开地址。签名服务和 Laravel 都使用不含私钥的编号；任何 HTTP 接口均不返回私钥。
- `/deposit-checks` 接收会员的到款查询。后台按交易哈希发起复核时，服务按网络、已登记合约及会员地址核对已确认的转账，并通过原回调流程重新送达结果。
- 平台钱包和归集目标由本地钱包库生成。签名服务核验每笔充值的回调、合约、金额、来源和目标。新批次使用匹配币种和网络的默认付款账户签名补充 TRX 或 BNB。签名服务把本批次的临时密钥片段加密保管一小时，Laravel 只记录批次授权状态。手续费确认后才签代币转账。旧批次可沿原流程完成。签名交易在广播前落库，回执不明时沿用原哈希。
- 每次自动补费按实际代币转账估算所需的链上费用。BEP20 使用归集地址的 BNB 余额；TRC20 同时检查可用能量和带宽。原地址足够时跳过补费，余额不足时只补差额。第一次广播前再次核对余额，发现新增到账时等待确认；同一归集地址的在途交易完成后再处理下一笔。
- 新批次按同一网络、来源地址和代币合约合并关联流水。签名服务按转账签名时的 `balanceOf` 读取并一次转出全部代币余额。签名金额随原交易保存，用于核对回执。实际金额与关联流水合计分别展示。链上余额为零时结束任务，无需补费或广播转账。
- 出款支持配置中两条链的 USDT。私钥可在任意位置拆为两段。登记提交的第一段由签名服务加密保管，审核提交的第二段仅用于本次签名。签名服务依次拼接，校验完整私钥及其对应的付款地址，再保存已签名的交易用于广播和确认。完整私钥可带 `0x` 前缀。生产付款地址须持有对应的 USDT，以及对应链的 TRX 或 BNB。

| 内部接口 | 请求字段 | 行为 |
| --- | --- | --- |
| `POST /payout-keys` | `reference=payout-key:{network}:{address}`、`network`、`address`、`key_prefix` | 返回 `key_reference`。同一地址及同一密钥片段可以重复登记。 |
| `POST /payout-keys/replace` | 登记接口的同一组字段，`key_prefix` 为第一段的新值 | 替换该地址现有的加密密钥片段，编号保持原值。下次审核时使用与新分段对应的第二段。 |
| `POST /payouts/authorize` | `reference=withdrawal:{id}`、`network`、`token=USDT`、`source_address`、`address`、`amount_cents`、`key_suffix` | 返回 202 表示已保存一笔已签名交易。仅在链上确认来源、收款方、合约和金额后报告成功。结果不明时继续核对原交易。 |
| `POST /sweep-funding/authorize` | `reference=sweep-batch:{id}`、`network`、`token`、`source_address`、`address`、`key_suffix` | 校验默认付款地址对应的密钥和签名服务的归集目标，返回 `authorized`。只授权该批次和网络。 |
| `POST /sweeps` | `fee_payer=payout_account`、`funding_batch=sweep-batch:{id}`、`credits` 数组，每项包含 `source_transaction_hash`、`source_transfer_index`、`amount` | 新批次每个来源地址和合约创建一笔归集合约交易。逐笔核验 `credits` 后先查全额代币余额，再检查手续费余额。旧批次继续接受单条流水字段。 |
| `POST /sweep-funding/status` | `reference=sweep-batch:{id}`、`network` | 返回归集任务阶段、异常类别、手续费和归集交易哈希，以及签名金额 `signed_amount`。 |

全额归集成功回调附带 `actual_amount`。余额为零时，回调使用 `status=empty`、`actual_amount="0"` 和空交易哈希。

## 验收入口

1. 运行 `npm ci` 和 `npm test`。部署服务依赖时使用 `npm ci --omit=dev`；`npm run build:test-token` 可重新编译合约，合约构造函数限制 Nile 和 BSC 测试网的链 ID。
2. 将 `testnet.example.json` 作为服务端配置模板。TRON 可配置 Nile 水龙头公布的测试 USDT 合约，或在有测试 TRX 后用 `deploy-nile-token.mjs` 部署验收代币；BSC 可在平台钱包获 tBNB 后用 `deploy-test-token.mjs` 部署本项目的测试代币。设置实际测试合约后重启签名服务。配置和密钥文件权限至少与独立服务用户相符。
3. 用 `operator.mjs balances` 查看两条测试链的平台手续费钱包。测试网资产只转入对应测试网的公开地址，保持与主网资金隔离。
4. 在隔离 Laravel 测试环境运行 `operator.php setup <network> USDT <contract> <treasury> <confirmations>`，取得会员测试充值地址。
5. 用 `operator.mjs send-test-deposit <network> USDT <member> <amount> <test-id>` 从平台测试钱包发起测试充值。重复使用相同测试编号会查同一笔交易。
6. 等待查链和 Laravel 签名回调，运行 `operator.php status` 确认入账金额和充值哈希。然后运行 `operator.php approve-sweep <network> USDT` 执行隔离测试管理员的二次验证归集命令，再用 `status` 核对归集哈希和会员余额。链上可见回执才算通过公网测试网验收。
