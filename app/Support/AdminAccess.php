<?php

namespace App\Support;

use App\Models\Administrator;
use App\Models\AgentContest;
use App\Models\AgentContestRanking;
use App\Models\AgentContestVirtualEntry;
use App\Models\Announcement;
use App\Models\ContentLanguage;
use App\Models\ContentSource;
use App\Models\Deposit;
use App\Models\DepositAddress;
use App\Models\DepositMethod;
use App\Models\GoldenEggRound;
use App\Models\HelpArticle;
use App\Models\InvitationTier;
use App\Models\PaymentNetwork;
use App\Models\PayoutAccount;
use App\Models\PromotionChannel;
use App\Models\PromotionDomain;
use App\Models\PromotionSetting;
use App\Models\RentalApplication;
use App\Models\RentalAccount;
use App\Models\RentalProject;
use App\Models\ShopItem;
use App\Models\ShopOrder;
use App\Models\SupportConversation;
use App\Models\User;
use App\Models\WalletEntry;
use App\Models\Withdrawal;
use App\Models\WithdrawalSetting;
use Filament\Facades\Filament;

final class AdminAccess
{
    public const ADMINISTRATOR = 'administrator';

    public const FINANCE = 'finance';

    public const OPERATOR = 'operator';

    public const CUSTOMER_SERVICE = 'customer_service';

    public const ROLES = [
        self::ADMINISTRATOR => '系统管理员',
        self::FINANCE => '财务',
        self::OPERATOR => '运营',
        self::CUSTOMER_SERVICE => '客服',
    ];

    public const ROLE_ABILITIES = [
        self::FINANCE => [
            'dashboard.view', 'members.view', 'members.payout_address', 'funds.view', 'funds.adjust',
            'funds.verify', 'funds.payout', 'funds.sweep', 'orders.view', 'promotions.view',
        ],
        self::OPERATOR => [
            'dashboard.view', 'members.view', 'members.edit', 'orders.view', 'rentals.manage',
            'projects.manage', 'promotions.view', 'promotions.manage', 'content.manage', 'support.settings',
        ],
        self::CUSTOMER_SERVICE => [
            'members.view', 'orders.view', 'support.view',
        ],
    ];

    // Standard Filament CRUD actions use this matrix. Custom actions check their own abilities.
    public const MODELS = [
        Administrator::class => ['system.manage', 'system.manage'],
        User::class => ['members.view', 'members.edit'],
        WalletEntry::class => ['funds.view', 'funds.adjust'],
        Deposit::class => ['funds.view', 'funds.verify'],
        Withdrawal::class => ['funds.view', 'funds.payout'],
        DepositAddress::class => ['funds.view', 'funds.configure'],
        DepositMethod::class => ['funds.configure', 'funds.configure'],
        PaymentNetwork::class => ['funds.configure', 'funds.configure'],
        PayoutAccount::class => ['funds.configure', 'funds.configure'],
        WithdrawalSetting::class => ['funds.configure', 'funds.configure'],
        RentalProject::class => ['projects.manage', 'projects.manage'],
        RentalApplication::class => ['orders.view', 'rentals.manage'],
        RentalAccount::class => ['rentals.manage', 'rentals.manage'],
        ShopItem::class => ['orders.view', 'rentals.manage'],
        ShopOrder::class => ['orders.view', 'rentals.manage'],
        AgentContest::class => ['promotions.view', 'promotions.manage'],
        AgentContestRanking::class => ['promotions.view', 'promotions.manage'],
        AgentContestVirtualEntry::class => ['promotions.view', 'promotions.manage'],
        InvitationTier::class => ['promotions.view', 'promotions.manage'],
        PromotionSetting::class => ['promotions.view', 'promotions.manage'],
        GoldenEggRound::class => ['promotions.view', 'promotions.manage'],
        PromotionChannel::class => ['promotions.manage', 'promotions.manage'],
        PromotionDomain::class => ['promotions.manage', 'promotions.manage'],
        ContentLanguage::class => ['content.manage', 'content.manage'],
        ContentSource::class => ['content.manage', 'content.manage'],
        HelpArticle::class => ['content.manage', 'content.manage'],
        Announcement::class => ['content.manage', 'content.manage'],
        SupportConversation::class => ['support.view', null],
    ];

    public static function allows(string $ability): bool
    {
        $admin = Filament::auth()->user();

        return $admin instanceof Administrator && $admin->allows($ability);
    }
}
