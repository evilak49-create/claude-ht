<?php

namespace Tests\Feature;

use App\Filament\Resources\InvestmentProjectResource\Pages\ManageInvestmentProjects;
use App\Filament\Resources\RentalProjectResource\Pages\ManageRentalProjects;
use App\Filament\Resources\SiteContentResource\Pages\ManageSiteContent;
use App\Models\Administrator;
use App\Models\ContentSource;
use App\Models\InvestmentProject;
use App\Models\RentalProject;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminImageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->actingAs(Administrator::query()->create([
            'name' => 'Content Editor', 'email' => 'images@example.test', 'password' => 'test-password',
        ]), 'admin');
    }

    public function test_administrator_can_upload_project_icons_and_a_support_avatar(): void
    {
        Livewire::test(ManageRentalProjects::class)
            ->callAction('create', [
                'name' => 'Rental project', 'icon_url' => [UploadedFile::fake()->image('rental.png')],
                'cost_cents' => 10000, 'daily_cents' => 600, 'days' => 30, 'sort_order' => 0,
                'is_open' => false, 'show_on_home' => true,
            ])->assertHasNoActionErrors();
        $rentalIcon = RentalProject::query()->sole()->icon_url;
        $this->assertStoredImage($rentalIcon, 'rental-projects');
        $this->getJson('/api/v1/rentals/showcase')->assertJsonPath('data.0.icon_url', $rentalIcon);

        Livewire::test(ManageInvestmentProjects::class)
            ->callAction('create', [
                'name' => 'Investment project', 'icon_url' => [UploadedFile::fake()->image('investment.jpg')],
                'price_cents' => 10000, 'daily_cents' => 600, 'days' => 30, 'sort_order' => 0,
            ])->assertHasNoActionErrors();
        $this->assertStoredImage(InvestmentProject::query()->sole()->icon_url, 'investment-projects');

        $avatar = ContentSource::findOrFail('support.avatar_url');
        Livewire::test(ManageSiteContent::class)
            ->callAction(TestAction::make('edit')->table($avatar), [
                'source_text' => [UploadedFile::fake()->image('avatar.png')],
            ])->assertHasNoActionErrors();
        $this->assertStoredImage($avatar->refresh()->source_text, 'support');
        $this->getJson('/api/v1/content')->assertJsonPath('data.support.avatar_url.text', $avatar->source_text);
    }

    public function test_legacy_icons_survive_edits_and_non_images_are_rejected(): void
    {
        $oldIcon = 'https://example.test/legacy-icon.png';
        $project = RentalProject::query()->create([
            'name' => 'Rental project', 'icon_url' => $oldIcon,
            'cost_cents' => 10000, 'daily_cents' => 600, 'days' => 30, 'application_fields' => [],
        ]);

        Livewire::test(ManageRentalProjects::class)
            ->callAction(TestAction::make('edit')->table($project), ['name' => 'Updated rental project'])
            ->assertHasNoActionErrors();
        $this->assertSame($oldIcon, $project->refresh()->icon_url);

        Livewire::test(ManageRentalProjects::class)
            ->callAction(TestAction::make('edit')->table($project), [
                'icon_url' => [UploadedFile::fake()->create('document.pdf', 5, 'application/pdf')],
            ])->assertHasActionErrors(['icon_url']);
        $this->assertSame($oldIcon, $project->refresh()->icon_url);
    }

    private function assertStoredImage(string $url, string $directory): void
    {
        $this->assertStringStartsWith('/storage/images/'.$directory.'/', $url);
        Storage::disk('public')->assertExists(substr($url, strlen('/storage/')));
    }
}
