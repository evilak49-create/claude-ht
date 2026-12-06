<x-filament-panels::page>
    @php
        $currency = $network === 'TRC20' ? 'TRX' : 'BNB';
        $stages = [
            'queued' => ['等待签名服务处理', 'gray'],
            'pending' => ['检查归集地址手续费余额', 'info'],
            'waiting_fee' => ['等待归集地址手续费到账', 'warning'],
            'sending' => ['等待归集交易确认', 'info'],
            'source_busy' => ['手续费账户有待确认交易，正在等待', 'warning'],
            'fee_balance_low' => ['手续费分发地址的 '.$currency.' 余额不足', 'danger'],
            'fee_sign_unavailable' => ['手续费签名暂不可用，正在重试', 'danger'],
            'authorization_expired' => ['手续费授权已过期，请重新输入密钥', 'danger'],
            'confirming' => ['手续费交易已签名，等待链上确认', 'info'],
            'ready' => ['发送手续费前再次核对归集地址余额', 'info'],
            'funded' => ['手续费已到账，正在准备合约转账', 'info'],
            'submitting' => ['归集交易已签名，等待链上确认', 'info'],
            'verify' => ['链上结果需要核对，已暂停自动发送', 'danger'],
            'topup_shortfall' => ['补费已确认，当前手续费仍不足，需人工核对', 'danger'],
            'failed' => ['交易执行失败', 'danger'],
            'fee_failed' => ['手续费交易执行失败，未发起代币转账', 'danger'],
            'completed' => ['代币已转入归集地址', 'success'],
            'chain_unavailable' => ['暂时无法查询链上状态，正在重试', 'danger'],
            'dispatch_unconfirmed' => ['签名服务尚未确认接收任务，正在核对', 'danger'],
            'sweep_balance_mismatch' => ['旧批次曾因余额差异暂停，可按链上余额重试。', 'warning'],
            'empty' => ['链上余额为零，无需归集', 'gray'],
        ];
    @endphp
    <div class="ops-sweep ops-sweep-detail" x-data="{ sending: false, requestFailed: false }">
        <div class="ops-sweep-toolbar">
            <x-filament::link :href="\App\Filament\Pages\SweepFunds::getUrl()" icon="heroicon-o-arrow-left">返回资金归集</x-filament::link>
            <span class="ops-sweep-badge">{{ $token }} / {{ $network }}</span>
        </div>
        <x-filament::section>
            <x-slot name="heading">{{ $batch ? '批次 #'.$batch->id : '本次归集' }}</x-slot>
            <dl class="ops-sweep-preview">
                <div><dt>关联流水合计</dt><dd><bdi>{{ $summaryAmount }}</bdi> <small>{{ $token }}</small></dd></div>
                <div><dt>归集地址</dt><dd>{{ count($preview['source_addresses']) }} <small>个</small></dd></div>
                <div class="ops-sweep-destination"><dt>转入地址</dt><dd><bdi>{{ $preview['destination'] ?? '未配置' }}</bdi></dd></div>
                <div class="ops-sweep-destination"><dt>手续费分发地址</dt><dd><bdi>{{ $feeAddress ?? '未配置默认付款账户' }}</bdi></dd></div>
            </dl>
            @if ($preview['source_addresses'])
                <details class="ops-sweep-addresses">
                    <summary>查看归集地址</summary>
                    <ul>@foreach ($preview['source_addresses'] as $address)<li><bdi>{{ $address }}</bdi></li>@endforeach</ul>
                </details>
            @else
                <p class="ops-sweep-note">当前渠道没有可以发起归集的记录。</p>
            @endif
        </x-filament::section>

        <div @if ($batch && $batch->fee_authorized_at && $rows->contains(fn ($row) => ! in_array($row->sweep_status, ['completed', 'failed'], true))) wire:poll.8s.visible @endif>
            @if ($canConfirm)
                <x-filament::section>
                    <x-slot name="heading">授权归集</x-slot>
                    <form class="ops-sweep-confirm" x-on:submit.prevent="
                    if (sending) return;
                    sending = true;
                    requestFailed = false;
                    $dispatch('open-modal', { id: 'sweep-progress' });
                    const request = $wire.confirm($refs.secret.value);
                    $refs.secret.value = '';
                    try { await request } catch { requestFailed = true } finally { sending = false }
                ">
                    <div class="ops-sweep-verification">
                        <label for="sweep-key-suffix">密钥</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="sweep-key-suffix" type="password" x-ref="secret" autocomplete="off" required />
                        </x-filament::input.wrapper>
                        <p class="ops-sweep-note">请输入手续费分发地址的密钥后半段。签名服务先补足 {{ $currency }} 手续费，再从归集地址转出 {{ $token }}。</p>
                    </div>
                    <div class="ops-sweep-actions">
                        <x-filament::button type="submit" x-bind:disabled="sending">{{ $batch?->fee_authorized_at ? '重新授权手续费' : '确认归集' }}</x-filament::button>
                    </div>
                    </form>
                </x-filament::section>
            @endif
            @if ($batch)
                <x-filament::button type="button" color="gray" x-on:click="$dispatch('open-modal', { id: 'sweep-progress' })">查看归集进度</x-filament::button>
            @endif
        </div>

        <x-filament::modal id="sweep-progress" width="2xl" :close-by-clicking-away="false" sticky-footer>
            <x-slot name="heading">归集进度{{ $batch ? ' · 批次 #'.$batch->id : '' }}</x-slot>
            <div class="ops-sweep-progress" aria-live="polite">
                <p class="ops-sweep-note" x-show="sending" x-cloak>正在验证手续费分发账户的密钥</p>
                <p class="ops-sweep-error" x-show="requestFailed" x-cloak>请求未完成。请重新打开该批次查看状态。</p>
                @if ($feedback || $unavailable)
                    <p class="ops-sweep-error" role="alert">{{ $feedback ?? '暂时无法获取签名服务进度，页面会自动重试。' }}</p>
                @endif
                @if ($batch)
                    <ol class="admin-records-list" role="list">
                        <li class="admin-records-row">{{ $batch->fee_authorized_at ? '密钥已验证，归集批次已提交。' : '批次已建立，等待密钥授权。' }}</li>
                        @foreach ($groups as $group)
                            @php
                                $deposit = $group['leader'];
                                $item = $progress->get('sweep:'.$deposit->id.':'.$deposit->sweep_attempt, []);
                                $amount = $deposit->sweep_actual_amount ?? $item['signed_amount']
                                    ?? (($item['state'] ?? null) === 'empty' ? '0' : ($deposit->sweep_leader_id === null ? $group['amount'] : null));
                                $state = match (true) {
                                    ($item['state'] ?? null) === 'empty' || $deposit->sweep_actual_amount === '0' => 'empty',
                                    $deposit->sweep_status === 'completed' || ($item['state'] ?? null) === 'completed' => 'completed',
                                    ($item['last_error'] ?? null) === 'sweep_balance_mismatch' => 'sweep_balance_mismatch',
                                    $deposit->sweep_status === 'failed' || ($item['state'] ?? null) === 'failed' => ($item['stage'] ?? null) === 'failed' ? 'fee_failed' : 'failed',
                                    ! empty($item['last_error']) => 'chain_unavailable',
                                    ($item['state'] ?? null) === 'verify' => ($item['stage'] ?? null) === 'topup_shortfall' ? 'topup_shortfall' : 'verify',
                                    ! empty($item['token_hash']) => 'submitting',
                                    $item === [] && $deposit->sweep_status === 'sending' && $batch->fee_authorized_at => 'dispatch_unconfirmed',
                                    default => $item['stage'] ?? $item['state'] ?? $deposit->sweep_status,
                                };
                                [$label, $color] = $stages[$state] ?? $stages['queued'];
                            @endphp
                            <li class="admin-records-row" wire:key="sweep-progress-{{ $deposit->id }}">
                                <header class="admin-records-row-header">
                                    <strong>{{ $deposit->sweep_leader_id !== null ? $group['count'].' 笔流水 · 合并归集' : $deposit->order_no }}</strong>
                                    <x-filament::badge :color="$color">{{ $label }}</x-filament::badge>
                                </header>
                                <bdi>{{ $deposit->depositAddress?->address }}</bdi>
                                <dl class="admin-records-fields">
                                    <div><dt>归集金额</dt><dd>{{ $amount !== null ? $amount.' '.$token : '待读取链上余额' }}</dd></div>
                                    @if ($item['fee_hash'] ?? null)
                                        <div><dt>{{ in_array($item['stage'], ['funded', 'topup_shortfall'], true) ? '已确认手续费' : '手续费交易' }}</dt><dd><bdi>{{ $item['fee_hash'] }}</bdi></dd></div>
                                    @elseif (! empty($item['token_hash']) || $state === 'completed')
                                        <div><dt>手续费</dt><dd>原地址余额充足</dd></div>
                                    @endif
                                    @if ($hash = $item['token_hash'] ?? $deposit->sweep_transaction_hash)<div><dt>归集交易</dt><dd><bdi>{{ $hash }}</bdi></dd></div>@endif
                                </dl>
                                @if ($batch->fee_authorized_at && $state !== 'empty')
                                    <ul class="ops-sweep-milestones" aria-label="处理步骤" role="list">
                                        <li>1. 检查手续费</li>
                                        <li>2. {{ in_array($item['stage'] ?? null, ['funded', 'topup_shortfall'], true) ? '补费已确认' : '补费与确认' }}</li>
                                        <li>3. {{ $state === 'completed' ? '转账已确认' : '归集合约转账' }}</li>
                                    </ul>
                                @endif
                                @if ($state === 'sweep_balance_mismatch' && $deposit->sweep_status === 'failed')
                                    <div>
                                        <x-filament::button size="sm" color="gray" wire:click="retryAddress({{ $deposit->id }})"
                                            wire:loading.attr="disabled" wire:target="retryAddress">按链上余额重新归集</x-filament::button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
            <x-slot name="footerActions">
                <x-filament::button type="button" color="gray" x-on:click="$dispatch('close-modal', { id: 'sweep-progress' })">关闭</x-filament::button>
            </x-slot>
        </x-filament::modal>
    </div>
</x-filament-panels::page>
