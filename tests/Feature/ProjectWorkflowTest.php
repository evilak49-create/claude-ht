<?php

namespace Tests\Feature;

use App\Filament\Resources\MemberResource;
use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Models\Administrator;
use App\Models\HelpArticle;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Services\ContentCatalog;
use App\Support\AdminAccess;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_rental_applications_start_unfiltered_with_latest_submissions_first(): void
    {
        $admin = Administrator::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'admin');

        $member = User::factory()->create();
        $project = RentalProject::query()->create(['name' => 'Project', 'daily_cents' => 100, 'days' => 30, 'application_fields' => []]);
        $attributes = [
            'user_id' => $member->id, 'rental_project_id' => $project->id, 'project_name' => $project->name,
            'cost_cents' => 0, 'daily_cents' => 100, 'days' => 30, 'account_data' => [],
            'application_fields' => [], 'terms_version' => 1,
        ];
        $latestPending = RentalApplication::query()->create($attributes + ['status' => 'pending', 'created_at' => '2026-12-06 00:00:00']);
        $older = RentalApplication::query()->create($attributes + ['status' => 'rejected', 'created_at' => '2026-12-05 00:00:00']);
        $latestCancelled = RentalApplication::query()->create($attributes + ['status' => 'cancelled', 'created_at' => $latestPending->created_at]);

        Livewire::test(ListRentalApplications::class)
            ->assertCanSeeTableRecords([$latestCancelled, $latestPending, $older], inOrder: true)
            ->filterTable('status', 'rejected')
            ->assertCanSeeTableRecords([$older])
            ->assertCanNotSeeTableRecords([$latestPending, $latestCancelled]);

        $details = Livewire::test(ListRentalApplications::class)
            ->mountAction(TestAction::make('details')->table($older))
            ->assertActionMounted(TestAction::make('details')->table($older));
        $submission = $details->invade()->getMountedActionSchema()->getComponent('submission_origin');
        $this->assertNull($submission->getState());
        $this->assertSame('未记录', $submission->getPlaceholder());
    }

    public function test_home_visibility_is_independent_of_application_status_without_member_credentials(): void
    {
        $attributes = ['cost_cents' => 1000, 'daily_cents' => 100, 'days' => 5, 'application_fields' => [
            ['key' => 'account', 'label' => '账户', 'type' => 'text', 'required' => true],
        ]];
        $preview = RentalProject::query()->create($attributes + [
            'name' => '演示预览', 'is_open' => false, 'show_on_home' => true, 'sort_order' => 30,
            'icon_url' => '/storage/images/rental-projects/preview.webp',
        ]);
        RentalProject::query()->create($attributes + ['name' => '未公开项目', 'is_open' => false, 'show_on_home' => false]);
        $open = RentalProject::query()->create($attributes + [
            'name' => '开放项目', 'is_open' => true, 'show_on_home' => true,
            'icon_url' => '/storage/images/rental-projects/open.webp',
        ]);

        $this->getJson('/api/v1/rentals/showcase')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $open->id)
            ->assertJsonPath('data.1.id', $preview->id)
            ->assertJsonPath('data.1.icon_url', $preview->icon_url)
            ->assertJsonPath('data.1.is_open', false)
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
        $member = User::factory()->create([
            'phone' => '+6580001111', 'telegram' => '@RentalMember', 'whatsapp' => '+6581234567',
            'registration_ip' => '1.1.1.1', 'registration_country' => 'SG',
        ]);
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
        $response = $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->withHeader('X-Forwarded-For', '1.1.1.1')
            ->postJson('/api/v1/rentals/applications', $payload)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.account_data')
            ->assertJsonMissingPath('data.submission_ip')->assertJsonMissingPath('data.submission_country')
            ->assertJsonPath('data.icon_url', $project->icon_url);
        $id = $response->json('data.id');
        $this->assertStringNotContainsString('secret value', DB::table('rental_applications')->find($id)->account_data);
        $this->assertSame(' secret value ', RentalApplication::query()->findOrFail($id)->account_data['secret']);
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->postJson('/api/v1/rentals/applications', $payload)
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('rental_applications', 1);
        $this->assertDatabaseHas('rental_applications', ['id' => $id, 'submission_ip' => '8.8.8.8', 'submission_country' => 'US']);

        $originalIcon = $project->icon_url;
        $project->update(['daily_cents' => 777, 'days' => 3, 'icon_url' => '/storage/images/rental-projects/replacement.webp']);
        $this->getJson("/api/v1/rentals/applications/{$id}")->assertOk()->assertJsonPath('data.icon_url', $originalIcon);
        $this->actingAs($staff, 'admin');
        $details = Livewire::test(ListRentalApplications::class)
            ->call('loadTable')
            ->assertSeeHtml('href="https://t.me/RentalMember"')
            ->assertSeeHtml('href="https://wa.me/6581234567"')
            ->assertSeeHtml('target="_blank" rel="noopener noreferrer"')
            ->assertDontSee('secret value')
            ->mountAction(TestAction::make('details')->table($id))
            ->assertActionMounted(TestAction::make('details')->table($id));
        $schema = $details->invade()->getMountedActionSchema();
        $this->assertSame($member->phone, $schema->getComponent('applicant')->getState());
        $this->assertSame(MemberResource::getUrl('view', ['record' => $member]), $schema->getComponent('applicant')->getUrl());
        $this->assertSame('1.1.1.1 / 澳大利亚', $schema->getComponent('registration_origin')->getState());
        $this->assertSame('8.8.8.8 / 美国', $schema->getComponent('submission_origin')->getState());
        $contacts = $schema->getComponent('contacts')->getState()->toHtml();
        $this->assertStringContainsString('href="https://t.me/RentalMember"', $contacts);
        $this->assertStringContainsString('href="https://wa.me/6581234567"', $contacts);
        $accountDetails = $schema->getComponent('account_details')->getState()->toHtml();
        $this->assertStringContainsString('aria-label="复制帐号"', $accountDetails);
        $this->assertStringContainsString('aria-label="复制密码"', $accountDetails);
        $this->assertStringContainsString('writeText('.Js::from('example')->toHtml().')', $accountDetails);
        $this->assertStringContainsString('writeText('.Js::from(' secret value ')->toHtml().')', $accountDetails);
        $this->assertStringContainsString('已复制', $accountDetails);

        $finance = Administrator::query()->create([
            'name' => 'Finance', 'email' => 'finance@example.com', 'password' => 'test-password', 'role' => AdminAccess::FINANCE,
        ]);
        $this->actingAs($finance, 'admin');
        $restricted = Livewire::test(ListRentalApplications::class)
            ->mountAction(TestAction::make('details')->table($id))
            ->assertActionMounted(TestAction::make('details')->table($id));
        $this->assertNull($restricted->invade()->getMountedActionSchema()->getComponent('account_details'));

        $this->actingAs($staff, 'admin');
        Livewire::test(ListRentalApplications::class)
            ->callAction([TestAction::make('details')->table($id), 'approve'])
            ->assertHasNoActionErrors();
        $application = RentalApplication::query()->findOrFail($id);
        $this->assertSame('2026-12-03T04:00:00.000000Z', $application->next_payout_at->toISOString());
        $this->getJson('/api/v1/rentals/applications?status=active&date_from=2026-12-02&date_to=2026-12-02')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.icon_url', $originalIcon)
            ->assertJsonPath('meta.status_counts.active', 1)->assertJsonPath('meta.active_daily_cents', 500)
            ->assertJsonPath('meta.received_cents', 0)->assertJsonPath('data.0.expires_at', '2026-12-04T04:00:00.000000Z');
        $project->update(['icon_url' => null]);
        $this->getJson("/api/v1/rentals/applications/{$id}")->assertOk()->assertJsonPath('data.icon_url', $originalIcon);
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

    public function test_retired_investment_api_rejects_new_and_historical_requests(): void
    {
        $this->withToken(User::factory()->create()->issueApiToken());
        $this->postJson('/api/v1/investments/orders')->assertNotFound();
        $this->getJson('/api/v1/investments/orders')->assertNotFound();
    }
}
