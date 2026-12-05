<?php

namespace Tests\Feature;

use App\Filament\Resources\RentalProjectResource\Pages\CreateRentalProject;
use App\Filament\Resources\RentalProjectResource\Pages\EditRentalProject;
use App\Filament\Resources\RentalProjectResource\Pages\ManageRentalProjects;
use App\Filament\Resources\SiteContentResource\Pages\EditSiteContent;
use App\Models\Administrator;
use App\Models\ContentSource;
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
        Livewire::test(CreateRentalProject::class)
            ->fillForm([
                'name' => 'Rental project', 'icon_url' => [UploadedFile::fake()->image('rental.png')],
                'cost_cents' => 10000, 'daily_cents' => 600, 'days' => 30, 'sort_order' => 0,
                'is_open' => false, 'show_on_home' => true,
                'description' => '<p><strong>Project description</strong><script>alert(1)</script></p>',
            ])->call('create')->assertHasNoFormErrors();
        $rentalIcon = RentalProject::query()->sole()->icon_url;
        $this->assertStoredImage($rentalIcon, 'rental-projects');
        $this->getJson('/api/v1/rentals/showcase')->assertJsonPath('data.0.icon_url', $rentalIcon)
            ->assertJsonPath('data.0.description.text', 'Project description')
            ->assertJsonPath('data.0.description.html', '<p><strong>Project description</strong></p>');

        $avatar = ContentSource::findOrFail('support.avatar_url');
        Livewire::test(EditSiteContent::class, ['record' => $avatar->getRouteKey()])
            ->fillForm([
                'source_text' => [UploadedFile::fake()->image('avatar.png')],
            ])->call('save')->assertHasNoFormErrors();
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

        Livewire::test(ManageRentalProjects::class)->assertTableColumnDoesNotExist('icon_url');

        Livewire::test(EditRentalProject::class, ['record' => $project->id])
            ->fillForm(['name' => 'Updated rental project'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($oldIcon, $project->refresh()->icon_url);

        Livewire::test(EditRentalProject::class, ['record' => $project->id])
            ->fillForm([
                'icon_url' => [UploadedFile::fake()->create('document.pdf', 5, 'application/pdf')],
            ])->call('save')->assertHasFormErrors(['icon_url']);
        $this->assertSame($oldIcon, $project->refresh()->icon_url);
    }

    private function assertStoredImage(string $url, string $directory): void
    {
        $this->assertStringStartsWith('/storage/images/'.$directory.'/', $url);
        Storage::disk('public')->assertExists(substr($url, strlen('/storage/')));
    }
}
