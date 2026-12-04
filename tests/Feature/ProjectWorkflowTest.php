<?php

namespace Tests\Feature;

use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Models\Administrator;
use App\Models\HelpArticle;
use App\Models\InvestmentOrder;
use App\Models\InvestmentProject;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\ContentCatalog;
use App\Services\Wallet;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_previews_only_featured_closed_projects_without_member_credentials(): void
    {
        $attributes = ['cost_cents' => 1000, 'daily_cents' => 100, 'days' => 5, 'application_fields' => [
            ['key' => 'account', 'label' => '账户', 'type' => 'text', 'required' => true],
        ]];
        $preview = RentalProject::query()->create($attributes + [
            'name' => '演示预览', 'is_open' => false, 'show_on_home' => true, 'sort_order' => 30,
            'icon_url' => '/storage/images/rental-projects/preview.webp',
        ]);
        RentalProject::query()->create($attributes + ['name' => '未公开项目', 'is_open' => false]);
        $open = RentalProject::query()->create($attributes + [
            'name' => '开放项目', 'is_open' => true, 'show_on_home' => true,
            'icon_url' => '/storage/images/rental-projects/open.webp',
        ]);

        $this->getJson('/api/v1/rentals/showcase')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $preview->id)
            ->assertJsonPath('data.0.icon_url', $preview->icon_url)
            ->assertJsonPath('data.0.is_open', false)
            ->assertJsonMissingPath('data.0.application_fields');
        $this->getJson('/api/v1/rentals/projects')->assertUnauthorized();

        $member = User::factory()->create();
        $this->withToken($member->issueApiToken())->getJson('/api/v1/rentals/projects')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id)
            ->assertJsonPath('data.0.icon_url', $open->icon_url);

        $this->withHeader('Idempotency-Key', 'closed-preview-application')
            ->postJson('/api/v1/rentals/applications', [
                'project_id' => $preview->id, 'daily_cents' => 100, 'days' => 5, 'terms_version' => 1,
                'terms_accepted' => true, 'account_data' => ['account' => 'test'],
            ])->assertConflict()->assertJsonPath('code', 'project_closed');
        $this->assertDatabaseCount('rental_applications', 0);
    }

    public function test_rental_project_only_exposes_a_published_registration_tutorial(): void
    {
        $member = User::factory()->create();
        $article = HelpArticle::query()->create([
            'slug' => 'rental-registration', 'title' => '账号注册教程', 'body' => '注册步骤',
            'type' => HelpArticle::REGISTRATION_TUTORIAL, 'published' => false,
        ]);
        $project = RentalProject::query()->create([
            'name' => '测试出租', 'cost_cents' => 0, 'daily_cents' => 600, 'days' => 30,
            'application_fields' => [], 'registration_tutorial_id' => $article->id,
        ]);
        $url = "/api/v1/rentals/projects/{$project->id}";
        $this->withToken($member->issueApiToken())->getJson($url)->assertOk()
            ->assertJsonPath('data.registration_tutorial_slug', null);

        $article->update(['published' => true]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.registration_tutorial_slug', $article->slug);
        $this->getJson("/api/v1/help/articles/{$article->slug}")->assertOk()->assertJsonPath('data.body.text', '注册步骤');

        $article->update(['type' => HelpArticle::HELP_CENTER]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.registration_tutorial_slug', null);

        $article->delete();
        $this->assertNull($project->refresh()->registration_tutorial_id);
        $this->getJson($url)->assertOk()->assertJsonPath('data.registration_tutorial_slug', null);
    }

    public function test_rental_review_and_settlement_keep_the_application_snapshot(): void
    {
        $this->travelTo(now()->parse('2026-12-02T01:00:00Z'));
        $staff = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => 'test-password']);
        $member = User::factory()->create();
        $project = RentalProject::query()->create([
            'name' => '演示出租', 'cost_cents' => 0, 'daily_cents' => 500, 'days' => 2, 'application_fields' => [
                ['key' => 'account', 'label' => '帐号', 'type' => 'text', 'required' => true],
                ['key' => 'secret', 'label' => '密码', 'type' => 'password', 'required' => true],
            ],
            'icon_url' => '/storage/images/rental-projects/original.webp',
        ]);
        $terms = app(ContentCatalog::class)->publish('rental.terms', '测试租赁条款');
        $this->withToken($member->issueApiToken());
        $this->getJson("/api/v1/rentals/projects/{$project->id}")
            ->assertOk()->assertJsonPath('data.return_percent', null)->assertJsonPath('data.terms.version', $terms->version)
            ->assertJsonPath('data.icon_url', $project->icon_url);

        $payload = [
            'project_id' => $project->id,
            'daily_cents' => 499,
            'days' => 2,
            'terms_version' => $terms->version,
            'terms_accepted' => true,
            'account_data' => ['account' => 'example', 'secret' => ' secret value '],
        ];
        $this->withHeader('Idempotency-Key', 'new-rental-application')
            ->postJson('/api/v1/rentals/applications', $payload)->assertConflict()->assertJsonPath('code', 'project_quote_changed');
        $this->assertDatabaseCount('rental_applications', 0);

        $payload['daily_cents'] = 500;
        $response = $this->postJson('/api/v1/rentals/applications', $payload)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.account_data')
            ->assertJsonPath('data.icon_url', $project->icon_url);
        $id = $response->json('data.id');
        $this->assertStringNotContainsString('secret value', DB::table('rental_applications')->find($id)->account_data);
        $this->assertSame(' secret value ', RentalApplication::query()->findOrFail($id)->account_data['secret']);
        $this->postJson('/api/v1/rentals/applications', $payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('rental_applications', 1);

        $project->update(['daily_cents' => 777, 'days' => 3, 'icon_url' => '/storage/images/rental-projects/replacement.webp']);
        $this->getJson("/api/v1/rentals/applications/{$id}")->assertOk()->assertJsonPath('data.icon_url', $project->icon_url);
        $this->actingAs($staff, 'admin');
        Livewire::test(ListRentalApplications::class)
            ->callAction(TestAction::make('approve')->table($id))
            ->assertHasNoActionErrors();
        $application = RentalApplication::query()->findOrFail($id);
        $this->assertSame('2026-12-03T04:00:00.000000Z', $application->next_payout_at->toISOString());
        $this->getJson('/api/v1/rentals/applications?status=active&date_from=2026-12-02&date_to=2026-12-02')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.icon_url', $project->icon_url)
            ->assertJsonPath('meta.status_counts.active', 1)->assertJsonPath('meta.active_daily_cents', 500)
            ->assertJsonPath('meta.received_cents', 0)->assertJsonPath('data.0.expires_at', '2026-12-04T04:00:00.000000Z');
        $project->update(['icon_url' => null]);
        $this->getJson("/api/v1/rentals/applications/{$id}")->assertOk()->assertJsonPath('data.icon_url', null);
        $this->artisan('rental:settle')->expectsOutput('0 payouts posted.')->assertSuccessful();

        $this->travelTo(now()->parse('2026-12-04T04:00:00Z'));
        $this->artisan('rental:settle')->expectsOutput('2 payouts posted.')->assertSuccessful();
        $this->artisan('rental:settle')->expectsOutput('0 payouts posted.')->assertSuccessful();
        $this->getJson("/api/v1/rentals/applications/$id")->assertOk()
            ->assertJsonPath('data.status', 'expired')->assertJsonPath('data.received_cents', 1000);
        $this->getJson('/api/v1/rentals/applications?status=active&date_from=2026-12-02&date_to=2026-12-02')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.status_counts.expired', 1)
            ->assertJsonPath('meta.active_daily_cents', 0)->assertJsonPath('meta.received_cents', 1000);
        $this->getJson('/api/v1/rentals/applications?date_from=2026-12-03&date_to=2026-12-03')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.received_cents', 0);
        $this->assertSame(1000, $member->fresh()->balance_cents);
    }

    public function test_buying_validates_quote_handles_retries_and_finishes_with_inclusive_date_filters(): void
    {
        $this->travelTo(now()->parse('2026-12-01T16:10:00Z'));
        $member = User::factory()->create();
        app(Wallet::class)->credit($member->id, 50000, 'deposit', 'test-credit');
        $project = InvestmentProject::query()->create(['name' => '测试项目', 'price_cents' => 10000, 'daily_cents' => 6000, 'days' => 2]);
        $input = [
            'project_id' => $project->id, 'price_cents' => 10000, 'daily_cents' => 6000, 'days' => 2, 'shares' => 3,
        ];
        $this->withToken($member->issueApiToken())->withHeader('Idempotency-Key', 'purchase-example');
        $one = $this->postJson('/api/v1/investments/orders', $input)->assertCreated()->assertJsonPath('data.balance_cents', 20000)->json('data.id');
        $this->postJson('/api/v1/investments/orders', $input)->assertCreated()->assertJsonPath('data.id', $one);
        $this->postJson('/api/v1/investments/orders', array_replace($input, ['shares' => 1]))
            ->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->withHeader('Idempotency-Key', 'purchase-without-funds')->postJson('/api/v1/investments/orders', $input)
            ->assertConflict()->assertJsonPath('code', 'insufficient_balance');
        $this->assertDatabaseCount('investment_orders', 1);
        $this->assertSame('2026-12-03T04:00:00.000000Z', InvestmentOrder::query()->findOrFail($one)->next_payout_at->toISOString());
        $this->getJson('/api/v1/investments/orders')
            ->assertOk()->assertJsonPath('data.0.end_at', '2026-12-04T04:00:00.000000Z')
            ->assertJsonPath('meta.status_counts.active', 1)->assertJsonPath('meta.received_cents', 0);

        $project->update(['daily_cents' => 3000]);
        $this->travelTo(now()->parse('2026-12-04T04:00:00Z'));
        $this->artisan('rental:settle')->expectsOutput('2 payouts posted.')->assertSuccessful();
        $this->getJson('/api/v1/investments/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/investments/orders?status=completed&date_from=2026-12-02&date_to=2026-12-02')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.paid_days', 2)->assertJsonPath('data.0.received_cents', 36000);
        $this->getJson('/api/v1/investments/orders?status=active&all_dates=1')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.status_counts.completed', 1)
            ->assertJsonPath('meta.received_cents', 36000);
        $this->assertSame(56000, $member->fresh()->balance_cents);
        $this->assertSame(2, WalletEntry::query()->where('type', 'investment')->count());
        $other = User::factory()->create();
        $this->withToken($other->issueApiToken())->getJson("/api/v1/investments/orders/$one")->assertNotFound();
    }
}
