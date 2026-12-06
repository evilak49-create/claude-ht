<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Support\AdminAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminProLayoutTest extends TestCase
{
    use RefreshDatabase;

    public static function roleNavigation(): array
    {
        return [
            AdminAccess::ADMINISTRATOR => ['/admin', ['资金管理', '内容管理', '系统管理'], []],
            AdminAccess::FINANCE => ['/admin', ['资金管理', '会员管理'], ['内容管理', '系统管理']],
            AdminAccess::OPERATOR => ['/admin', ['出租管理', '内容管理'], ['资金管理', '系统管理']],
            AdminAccess::CUSTOMER_SERVICE => ['/admin/members', ['会员管理', '客服管理'], ['数据概览', '资金管理', '系统管理']],
        ];
    }

    #[DataProvider('roleNavigation')]
    public function test_navigation_and_overview_use_the_existing_role_permissions(string $path, array $shown, array $hidden): void
    {
        $role = $this->dataName();
        $admin = Administrator::query()->create([
            'name' => $role, 'email' => $role.'@example.test', 'password' => 'local-password', 'role' => $role,
        ]);
        $this->actingAs($admin, 'admin');
        $response = $this->get($path)->assertOk()
            ->assertSee('data-ops-tabs data-account="'.$admin->id.'"', false)
            ->assertSee('data-ops-tab-list', false)
            ->assertSee('data-ops-close-all-tabs hidden', false)
            ->assertSee('aria-label="关闭全部标签页"', false)
            ->assertSee('/js/admin-workspace.js', false);
        $response->assertSee('data-admin-pro-shell', false)
            ->assertSee('admin-pro-layout-'.$admin->id, false);
        preg_match('/id="admin-pro-layout-data" hidden data-layout="([^"]+)"/', $response->getContent(), $matches);
        $navigation = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        $labels = array_column($navigation['groups'], 'label');
        foreach ($shown as $label) {
            $this->assertContains($label, $labels);
        }
        foreach ($hidden as $label) {
            $this->assertNotContains($label, $labels);
        }
        if (in_array($role, [AdminAccess::OPERATOR, AdminAccess::CUSTOMER_SERVICE], true)) {
            $this->get('/admin/payments/withdrawals')->assertForbidden();
        }
        if ($role === AdminAccess::OPERATOR) {
            preg_match('/id="admin-pro-dashboard" data-layout="([^"]+)"/', $response->getContent(), $matches);
            $dashboard = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('withdrawals', $dashboard['summary']);
            $this->assertArrayNotHasKey('pending', $dashboard['summary']);
            $this->assertNotContains('待审核提现', array_column($dashboard['tasks'], 'label'));
        }
    }
}
