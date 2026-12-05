<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use Closure;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Forms\Components\OneTimeCodeInput;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

class AdminAppAuthentication extends AppAuthentication
{
    public function getChallengeFormComponents(Authenticatable $user): array
    {
        return [
            OneTimeCodeInput::make('code')
                ->label('Google Authenticator 验证码')
                ->submitOnCompletion()
                ->required()
                ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $code, Closure $fail) use ($user): void {
                    if (! $user instanceof Administrator || ! is_string($code) || ! $user->consumeTotp($code)) {
                        $fail('验证码无效或已使用，请输入新的验证码。');
                    }
                }),
        ];
    }
}
