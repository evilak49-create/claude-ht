<?php

namespace App\Filament\Pages;

use App\Models\PromotionSetting;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class TeamRateSettings extends SystemSettingsPage
{
    protected static ?string $title = '团队配置';

    protected static ?int $navigationSort = 40;

    private const LEVELS = [
        'level_one_bps' => '一级返佣',
        'level_two_bps' => '二级返佣',
        'level_three_bps' => '三级返佣',
    ];

    public function mount(): void
    {
        $settings = PromotionSetting::current();
        $rates = [];
        foreach (array_keys(self::LEVELS) as $field) {
            $rates[$field] = $settings->{$field} / 100;
        }
        $this->form->fill($rates);
    }

    public function form(Schema $schema): Schema
    {
        $fields = [];
        foreach (self::LEVELS as $attribute => $label) {
            $fields[] = TextInput::make($attribute)->label($label)->numeric()->required()
                ->minValue(0)->maxValue(100)->step(0.01)->regex('/\A[0-9]+(?:\.[0-9]{1,2})?\z/')->suffix('%');
        }

        return $schema->statePath('data')->components([
            Section::make('三级返佣比例')->description('平台按每笔实际发放的租赁佣金另付返佣，上级会员手动领取。新比例自下一笔发放生效。')
                ->schema($fields)->columns(3),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        PromotionSetting::current()->update(array_map(fn ($percent): int => (int) round((float) $percent * 100), $data));
        Notification::make()->success()->title('团队返佣比例已保存')->send();
    }
}
