<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportExchange extends Model
{
    public const STATES = ['answered' => 'AI 已回复', 'failed' => 'AI 失败', 'handoff' => '转人工', 'processing' => '等待回复'];

    public const HANDOFF_REASONS = [
        'requested' => '访客要求人工客服',
        'disabled' => 'AI 接待已关闭',
        'unavailable' => 'AI 服务未配置',
        'unsupported' => '需要人工处理',
        'timeout' => 'AI 连接超时或中断',
        'provider_error' => 'AI 回复失败',
    ];

    protected $fillable = [
        'request_id', 'question', 'answer', 'language', 'state', 'answered_at',
        'handoff_reason', 'handoff_url', 'handoff_label', 'handoff_clicked_at',
    ];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'handoff_clicked_at' => 'datetime'];
    }
}
