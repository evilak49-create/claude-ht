<?php

namespace Tests\Feature;

use App\Filament\Pages\AuthorizationSettings;
use App\Filament\Resources\RentalAccountResource\Pages\ListRentalAccounts;
use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Filament\Resources\RentalProjectResource\Pages\CreateRentalProject;
use App\Jobs\ReviewRentalMailbox;
use App\Models\Administrator;
use App\Models\RentalAccount;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Services\ContentCatalog;
use App\Services\RentalMailbox;
use App\Services\RentalOutlook;
use App\Services\RentalWorkflow;
use App\Support\AdminAccess;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RentalAccountInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_approval_adds_a_mailbox_account_once(): void
    {
        $application = $this->application(['account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail']);
        $operator = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password']);

        app(RentalWorkflow::class)->review($application->id, $operator->id, true);

        $account = RentalAccount::query()->sole();
        $this->assertSame($application->id, $account->rental_application_id);
        $this->assertSame('member@gmail.com', $account->email);
        $this->assertSame('idle', $account->status);
        $this->assertNull($account->subscription_ends_on);
    }

    public function test_due_accounts_expire_on_the_following_business_day(): void
    {
        $this->travelTo(now()->parse('2026-12-15T15:59:00Z'));
        $application = $this->application(['account_email' => 'member@outlook.com', 'mailbox_provider' => 'outlook']);
        $account = RentalAccount::register($application, '2026-12-15');
        $account->markRented();

        $this->artisan('rental:expire-accounts')->assertSuccessful();
        $this->assertSame('rented', $account->refresh()->status);

        $this->travelTo(now()->parse('2026-12-15T16:00:00Z'));
        $this->artisan('rental:expire-accounts')->assertSuccessful();
        $this->assertSame('expired', $account->refresh()->status);
    }

    public function test_same_project_mailbox_is_reserved_until_rejection(): void
    {
        Bus::fake([ReviewRentalMailbox::class]);
        $project = RentalProject::query()->create([
            'name' => 'Mail subscription', 'daily_cents' => 100, 'days' => 30, 'application_fields' => [],
            'official_mail_domain' => 'example.test', 'is_open' => true,
        ]);
        $terms = app(ContentCatalog::class)->publish('rental.terms', 'Test terms');
        $user = User::factory()->create();
        $payload = [
            'project_id' => $project->id, 'daily_cents' => 100, 'days' => 30, 'terms_version' => $terms->version,
            'terms_accepted' => true, 'account_data' => ['email' => 'Member@gmail.com', 'app_password' => 'aaaa bbbb cccc dddd'],
        ];
        $url = '/api/v1/rentals/applications';
        $id = $this->withToken($user->issueApiToken())->withHeader('Idempotency-Key', 'mail-first')->postJson($url, $payload)
            ->assertCreated()->assertJsonMissingPath('data.mailbox_credentials')->json('data.id');
        Bus::assertDispatched(ReviewRentalMailbox::class);
        $application = RentalApplication::query()->findOrFail($id);
        $this->assertSame('member@gmail.com', $application->account_email);
        $this->assertStringNotContainsString('aaaabbbbccccdddd', $application->getRawOriginal('mailbox_credentials'));

        $this->withHeader('Idempotency-Key', 'mail-duplicate')->postJson($url, $payload)
            ->assertConflict()->assertJsonPath('code', 'rental_mailbox_in_use');
        $operator = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password']);
        app(RentalWorkflow::class)->review($id, $operator->id, false, 'Rejected for test');
        $this->withHeader('Idempotency-Key', 'mail-retry')->postJson($url, $payload)->assertCreated();
        $this->assertDatabaseCount('rental_applications', 2);
    }

    public function test_mailbox_submission_is_supported_before_a_project_configures_automatic_review(): void
    {
        $project = RentalProject::query()->create([
            'name' => 'Manual review', 'daily_cents' => 100, 'days' => 30, 'is_open' => true,
            'application_fields' => RentalProject::DEFAULT_FIELDS,
        ]);
        $terms = app(ContentCatalog::class)->publish('rental.terms', 'Test terms');
        $user = User::factory()->create();
        $id = $this->withToken($user->issueApiToken())->withHeader('Idempotency-Key', 'mail-unconfigured')
            ->postJson('/api/v1/rentals/applications', [
                'project_id' => $project->id, 'daily_cents' => 100, 'days' => 30, 'terms_version' => $terms->version,
                'terms_accepted' => true, 'mailbox_submission' => true,
                'account_data' => ['email' => 'member@gmail.com', 'app_password' => 'aaaa bbbb cccc dddd'],
            ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        $application = RentalApplication::query()->findOrFail($id);
        $this->assertSame('gmail', $application->mailbox_provider);
        $this->assertSame('failed', $application->mail_review_result);
        $this->assertSame('项目未配置订阅日期正则', $application->mail_review_reason);
    }

    public function test_unconfigured_outlook_only_accepts_gmail_dot_com_for_mailbox_applications(): void
    {
        config(['rental-mail.outlook' => ['client_id' => 'incomplete', 'client_secret' => '']]);
        Bus::fake();
        $project = RentalProject::query()->create([
            'name' => 'Mailbox rental', 'daily_cents' => 100, 'days' => 30, 'application_fields' => [],
            'official_mail_domain' => 'example.test', 'is_open' => true,
        ]);
        $terms = app(ContentCatalog::class)->publish('rental.terms', 'Test terms');
        $this->withToken(User::factory()->create()->issueApiToken())
            ->getJson('/api/v1/rentals/projects/'.$project->id)->assertOk()->assertJsonPath('data.outlook_authorization', false);
        $payload = [
            'project_id' => $project->id, 'daily_cents' => 100, 'days' => 30, 'terms_version' => $terms->version,
            'terms_accepted' => true,
        ];
        foreach (['outlook.com', 'googlemail.com', 'gmail.com.example.test'] as $domain) {
            $this->withHeader('Idempotency-Key', 'mailbox-'.$domain)->postJson('/api/v1/rentals/applications', $payload + [
                'account_data' => ['email' => 'member@'.$domain, 'app_password' => 'aaaa bbbb cccc dddd'],
            ])->assertUnprocessable()->assertJsonValidationErrors('account_data.email')
                ->assertJsonFragment(['account_data.email' => ['请使用 @gmail.com 邮箱。']]);
        }
        $this->assertDatabaseCount('rental_applications', 0);
        $this->withHeader('Idempotency-Key', 'gmail-only')->postJson('/api/v1/rentals/applications', $payload + [
            'account_data' => ['email' => 'member@GMAIL.COM', 'app_password' => 'aaaa bbbb cccc dddd'],
        ])->assertCreated();
        $this->assertDatabaseHas('rental_applications', ['account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail']);
    }

    public function test_automatic_review_uses_latest_subscription_match_and_strict_threshold(): void
    {
        $this->travelTo(now()->parse('2026-12-07T01:00:00Z'));
        $application = $this->application(['account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail']);
        $application->rentalProject->update(['minimum_subscription_days' => 7, 'subscription_date_pattern' => 'subscription expires on ([^<\\n]+)']);
        $mailbox = $this->mock(RentalMailbox::class);
        $mailbox->shouldReceive('messages')->twice()->andReturnUsing(function () {
            yield ['html' => '<p>Promotion</p>', 'authenticated' => true];
            yield ['html' => '<p>Sua assinatura expira em 15 de dezembro de 2026</p>', 'authenticated' => true];
            yield ['html' => '<p>Your subscription expires on 2026-12-31</p>', 'authenticated' => true];
        });
        $blocked = $application->replicate();
        $blocked->save();
        $job = new ReviewRentalMailbox($application->id);
        $job->handle($mailbox, app(RentalWorkflow::class));
        $this->assertSame('active', $application->refresh()->status);
        $this->assertSame('success', $application->mail_review_result);
        $this->assertSame('2026-12-15', $application->rentalAccount->subscription_ends_on->toDateString());

        $application->rentalProject->update(['minimum_subscription_days' => 8]);
        (new ReviewRentalMailbox($blocked->id))->handle($mailbox, app(RentalWorkflow::class));
        $this->assertSame('pending', $blocked->refresh()->status);
        $this->assertSame('failed', $blocked->mail_review_result);
        $this->assertNull($blocked->rentalAccount);
    }

    public function test_outlook_authorization_returns_to_application_and_verifies_mailbox(): void
    {
        config(['app.url' => 'https://rental.example.test', 'rental-mail.outlook' => ['client_id' => 'demo-id', 'client_secret' => 'demo-secret']]);
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'access', 'refresh_token' => 'refresh']),
            'graph.microsoft.com/*' => Http::response(['mail' => 'member@outlook.com']),
        ]);
        $project = RentalProject::query()->create([
            'name' => 'Mail subscription', 'daily_cents' => 100, 'days' => 30, 'application_fields' => [],
            'official_mail_domain' => 'example.test', 'is_open' => true,
        ]);
        $user = User::factory()->create();
        $data = ['project_id' => $project->id, 'email' => 'member@outlook.com'];
        $url = $this->withToken($user->issueApiToken())->postJson('/api/v1/rentals/outlook/authorize', $data)
            ->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
        $this->assertSame('S256', $parameters['code_challenge_method']);
        $this->get('/api/v1/rentals/outlook/callback?'.http_build_query(['state' => $parameters['state'], 'code' => 'oauth-result']))
            ->assertRedirect('https://rental.example.test/?rental_outlook=success#/rent/'.$project->id);
        $this->assertSame(['refresh_token' => 'refresh'], app(RentalOutlook::class)->credential($user->id, $project->id, $data['email']));
        $this->assertNull(app(RentalOutlook::class)->credential($user->id + 1, $project->id, $data['email']));
    }

    public function test_admin_can_open_authorization_config_and_inventory_dialog(): void
    {
        $operator = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password']);
        $this->actingAs($operator, 'admin');
        Livewire::test(AuthorizationSettings::class)->assertSee('Outlook 邮箱授权');
        $application = $this->application(['account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail']);
        $record = RentalAccount::register($application, null);
        $this->mock(RentalMailbox::class)->shouldReceive('invitation')->atLeast()->once()->andReturn('https://example.test/invite/team');
        $component = Livewire::test(ListRentalAccounts::class);
        $actions = $component->instance()->getTable()->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(\Filament\Actions\ActionGroup::class, $actions[0]);
        $this->assertSame('操作', $actions[0]->getLabel());
        $this->assertSame(['提取链接', '标记已出租', '标记为过期', '最新邮件'], array_values(array_map(
            fn ($action) => $action->getLabel(), $actions[0]->getActions(),
        )));
        $component->mountAction(TestAction::make('invitation')->table($record))
            ->assertActionMounted(TestAction::make('invitation')->table($record));
        $modal = $component->invade()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('member@gmail.com', $modal);
        $this->assertStringContainsString('https://example.test/invite/team', $modal);
        $this->assertStringNotContainsString('https://', RentalMailbox::preview('<p><a href="https://example.test">text</a><img src="https://example.test/pixel"></p>'));
    }

    public function test_link_action_only_accepts_official_delegated_invitations(): void
    {
        $application = $this->application(['account_email' => 'member@outlook.com', 'mailbox_provider' => 'outlook']);
        $application->rentalProject->update(['official_mail_domain' => 'example.test', 'official_invitation_pattern' => '(https://[^ ]+)']);
        $mailbox = $this->partialMock(RentalMailbox::class);
        $mailbox->shouldReceive('messages')->once()->andReturnUsing(function () {
            yield ['authenticated' => true, 'html' => '<a href="https://example.test/login">Sign in</a>'];
            yield ['authenticated' => true, 'html' => '<a href="https://external.test/invite/team">External invite</a>'];
            yield ['authenticated' => true, 'html' => '<a href="https://example.test/invite/team">Team invite</a>'];
        });

        $this->assertSame('https://example.test/invite/team', $mailbox->invitation($application));
    }

    public function test_mail_preview_preserves_full_subject_and_rich_text_in_both_admin_entries(): void
    {
        $operator = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password']);
        $this->actingAs($operator, 'admin');
        $application = $this->application(['account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail']);
        $account = RentalAccount::register($application, null);
        $subject = 'Complete official email subject with no abbreviation';
        $html = '<style>.bill{color:#345678}</style><table class="bill"><tr><td style="padding:24px"><strong>完整正文</strong><a href="https://example.test/magic-link#private">Sign in</a></td></tr></table><script>window.fixtureUnsafeScript=true</script>';
        $mail = $this->partialMock(RentalMailbox::class);
        $mail->shouldReceive('messages')->andReturnUsing(function () use ($subject, $html) {
            yield ['subject' => $subject, 'html' => $html];
            yield ['subject' => 'Older official message', 'html' => '<p>Older body</p>'];
        });

        $details = $this->get(\App\Filament\Resources\RentalApplicationResource::getUrl('mail', ['record' => $application]));
        $details->assertOk()->assertSee($subject)->assertSee('Older official message')->assertSee('完整正文')
            ->assertSee('padding:24px')->assertSee('.bill{color:#345678}')->assertSee('sandbox=""', false)
            ->assertDontSee('magic-link#private')->assertDontSee('fixtureUnsafeScript');

        $testAction = TestAction::make('latestMail')->table($account);
        $component = Livewire::test(ListRentalAccounts::class)->mountAction($testAction)->assertActionMounted($testAction);
        $modal = $component->invade()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString($subject, $modal);
        $this->assertStringContainsString('padding:24px', $modal);
        $this->assertStringContainsString('sandbox=""', $modal);
        $this->assertStringNotContainsString('Older official message', $modal);
        $this->assertStringNotContainsString('magic-link#private', $modal);
        $this->assertStringContainsString('Content-Security-Policy', RentalMailbox::preview(''));
    }

    public function test_application_details_show_and_copy_the_saved_gmail_application_password(): void
    {
        $operator = Administrator::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password']);
        $this->actingAs($operator, 'admin');
        $application = $this->application([
            'account_email' => 'member@gmail.com', 'mailbox_provider' => 'gmail',
            'mailbox_credentials' => ['app_password' => 'aaaabbbbccccdddd'],
            'account_data' => ['email' => 'member@gmail.com', 'legacy_note' => "first line\nsecond line"],
            'application_fields' => [['key' => 'email', 'label' => '邮箱', 'type' => 'email']],
        ]);

        $component = Livewire::test(ListRentalApplications::class)
            ->mountAction(TestAction::make('details')->table($application));
        $details = $component->invade()->getMountedActionSchema()->getComponent('account_details')->getState()->toHtml();
        $this->assertStringContainsString('member@gmail.com', $details);
        $this->assertStringContainsString('应用专用密码', $details);
        $this->assertStringContainsString('>aaaabbbbccccdddd</bdi>', $details);
        $this->assertStringContainsString('legacy_note', $details);
        $this->assertStringContainsString("first line\nsecond line", $details);
        $this->assertStringContainsString('aria-label="复制应用专用密码"', $details);
        $this->assertStringContainsString('navigator.clipboard.writeText(\'aaaabbbbccccdddd\')', $details);
        $this->assertStringContainsString('已复制', $details);

        $readOnly = Administrator::query()->create([
            'name' => 'Support', 'email' => 'support@example.test', 'password' => 'password', 'role' => AdminAccess::CUSTOMER_SERVICE,
        ]);
        $this->actingAs($readOnly, 'admin');
        $readOnlyComponent = Livewire::test(ListRentalApplications::class)
            ->mountAction(TestAction::make('details')->table($application));
        $this->assertNull($readOnlyComponent->invade()->getMountedActionSchema()->getComponent('account_details')?->getState());
        $readOnlyComponent->assertDontSee('aaaabbbbccccdddd')->assertDontSee('复制应用专用密码');

        $this->actingAs($operator, 'admin');
        app(RentalWorkflow::class)->review($application->id, $operator->id, false, 'Test rejection');
        $rejected = Livewire::test(ListRentalApplications::class)
            ->mountAction(TestAction::make('details')->table($application->refresh()));
        $rejectedDetails = $rejected->invade()->getMountedActionSchema()->getComponent('account_details')->getState()->toHtml();
        $this->assertStringContainsString('<dt>应用专用密码</dt>', $rejectedDetails);
        $this->assertStringNotContainsString('aaaabbbbccccdddd', $rejectedDetails);
        $this->assertStringNotContainsString('复制应用专用密码', $rejectedDetails);

        Livewire::test(CreateRentalProject::class)->assertSee('链接正则')->assertSee('日期正则')
            ->assertDontSee('登录链接正则')->assertDontSee('订阅日期正则');
    }

    private function application(array $attributes): RentalApplication
    {
        $project = RentalProject::query()->create([
            'name' => 'Mail subscription', 'daily_cents' => 100, 'days' => 30, 'application_fields' => [],
        ]);

        return RentalApplication::query()->create($attributes + [
            'user_id' => User::factory()->create()->id, 'rental_project_id' => $project->id,
            'project_name' => $project->name, 'cost_cents' => 0, 'daily_cents' => 100, 'days' => 30,
            'account_data' => [], 'application_fields' => [], 'terms_version' => 1,
        ]);
    }
}
