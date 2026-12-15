<?php

namespace Tests\Feature;

use App\Models\ContactLead;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\User;
use App\Support\ImageVariants;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiAuditTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => 'super_admin', 'is_active' => true], $attrs));
    }

    private function category(): ProjectCategory
    {
        return ProjectCategory::create(['slug' => 'apps', 'name_en' => 'Apps', 'name_ar' => 'تطبيقات', 'is_active' => true]);
    }

    private function validLead(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Sara',
            'email' => 'sara@example.com',
            'service' => 'events',
            'budget' => 'discuss',
            'message' => 'We are opening a new branch in Riyadh.',
        ], $overrides);
    }

    // Audit 4: guests without Accept: application/json get 401 JSON, not 500

    public function test_protected_routes_without_accept_header_return_401_json(): void
    {
        foreach (['/api/v1/leads', '/api/v1/admin/projects'] as $uri) {
            $response = $this->call('GET', $uri, [], [], [], ['HTTP_ACCEPT' => 'text/html']);
            $response->assertStatus(401);
            $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
            $this->assertSame('Unauthenticated.', $response->json('message'));
        }
    }

    // Audit 22: malformed JSON is a 400 with a clear message

    public function test_malformed_json_body_returns_400(): void
    {
        $response = $this->call('POST', '/api/v1/contact', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{"name": "Sara", ');

        $response->assertStatus(400);
        $this->assertStringContainsString('Malformed JSON', $response->json('message'));
        $this->assertSame(0, ContactLead::count());
    }

    // Audit 10: a name of spaces fails on the name field, in the visitor's language

    public function test_blank_name_returns_field_error_in_english_and_arabic(): void
    {
        $en = $this->postJson('/api/v1/contact', $this->validLead(['name' => '     ']), ['Accept-Language' => 'en']);
        $en->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->assertSame('The name field is required.', $en->json('errors.name.0'));

        $ar = $this->postJson('/api/v1/contact', $this->validLead(['name' => '     ']), ['Accept-Language' => 'ar']);
        $ar->assertStatus(422);
        $this->assertSame('حقل الاسم مطلوب.', $ar->json('errors.name.0'));
    }

    public function test_long_name_is_rejected_on_the_name_field(): void
    {
        $this->postJson('/api/v1/contact', $this->validLead(['name' => str_repeat('a', 256)]))
            ->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    // Audit 12: events, casting and post are valid services

    public function test_new_services_are_accepted(): void
    {
        foreach (['events', 'casting', 'post'] as $service) {
            $this->postJson('/api/v1/contact', $this->validLead(['service' => $service]))->assertCreated();
        }
        $this->assertSame(3, ContactLead::count());
    }

    // Audit 8: a project cannot be saved without a category

    public function test_project_category_is_required_on_create_and_update(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->admin());
        $cat = $this->category();

        $this->postJson('/api/v1/admin/projects', [
            'title' => 'No Category',
            'image' => UploadedFile::fake()->image('cover.jpg', 1200, 800),
        ])->assertStatus(422)->assertJsonValidationErrors(['project_category_id']);

        $project = Project::create([
            'slug' => 'oma', 'title' => 'OMA', 'category' => 'Apps',
            'project_category_id' => $cat->id, 'image' => 'projects/oma.jpg',
        ]);
        $this->postJson("/api/v1/admin/projects/{$project->id}", ['_method' => 'PUT', 'project_category_id' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['project_category_id']);
        $this->assertSame($cat->id, $project->fresh()->project_category_id);
    }

    // Audit 1: uploads get WebP copies at 400/800/1600 and keep the original

    public function test_upload_writes_webp_variants_and_keeps_original(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->admin());
        $cat = $this->category();

        $response = $this->postJson('/api/v1/admin/projects', [
            'title' => 'Places',
            'project_category_id' => $cat->id,
            'image' => UploadedFile::fake()->image('cover.jpg', 2000, 1000),
            'tags' => ['Branding'],
            'tags_ar' => ['هوية'],
        ])->assertCreated();

        $project = Project::firstOrFail();
        Storage::disk('public')->assertExists($project->getRawOriginal('image'));
        $raw = $project->rawImageVariants();
        $this->assertSame(2000, $raw['width']);
        $this->assertSame(1000, $raw['height']);
        $this->assertSame(['400', '800', '1600'], array_map('strval', array_keys($raw['webp'])));
        foreach ($raw['webp'] as $path) {
            Storage::disk('public')->assertExists($path);
        }
        $this->assertStringEndsWith(basename($raw['webp']['800']), $response->json('image_variants.webp.800'));
        $this->assertStringContainsString('/storage/projects/variants/', $response->json('image_variants.webp.800'));
        $this->assertSame(['هوية'], $response->json('tags_ar'));
    }

    public function test_small_images_are_not_upscaled(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('projects/small.png', UploadedFile::fake()->image('small.png', 600, 300)->getContent());

        $variants = ImageVariants::generate('projects/small.png');
        $this->assertSame(['400', '600'], array_map('strval', array_keys($variants['webp'])));
    }

    // Audit 7: hidden projects and renamed slugs

    public function test_hidden_projects_are_not_public_and_legacy_slug_resolves(): void
    {
        $cat = $this->category();
        Project::create(['slug' => 'falafelcom', 'title' => 'Falafelcom', 'category' => 'Apps', 'project_category_id' => $cat->id, 'image' => 'projects/f.jpg']);
        Project::create(['slug' => 'places-app', 'title' => 'Places App', 'category' => 'Apps', 'image' => 'https://images.unsplash.com/x.jpg', 'is_active' => false]);

        $list = $this->getJson('/api/v1/projects')->assertOk()->json();
        $this->assertSame(['falafelcom'], array_column($list, 'slug'));
        $this->getJson('/api/v1/projects/places-app')->assertNotFound();
        $this->getJson('/api/v1/projects/flafelcom')->assertOk()->assertJsonPath('slug', 'falafelcom');
    }

    public function test_data_migration_hides_stock_photos_and_merges_falafelcom_without_deleting(): void
    {
        $cat = $this->category();
        Project::create(['slug' => 'flafelcom', 'title' => 'Flafelcom', 'category' => 'Apps', 'project_category_id' => $cat->id, 'image' => 'projects/real.jpg']);
        Project::create(['slug' => 'falafelcom', 'title' => 'Falafelcom', 'category' => 'Branding', 'image' => 'https://images.unsplash.com/photo-1.jpg?w=800']);
        Project::create(['slug' => 'places-app', 'title' => 'Places App', 'category' => 'App', 'image' => 'https://images.unsplash.com/photo-2.jpg?w=800']);

        $migration = require database_path('migrations/2026_12_13_000002_hide_placeholder_projects_and_merge_falafelcom.php');
        $migration->up();

        $this->assertSame(3, Project::count());
        $public = Project::where('is_active', true)->get();
        $this->assertSame(['Falafelcom'], $public->pluck('title')->all());
        $this->assertSame('falafelcom', $public->first()->slug);
        $this->assertSame('projects/real.jpg', $public->first()->getRawOriginal('image'));
        $this->assertSame(0, Project::where('is_active', true)->where('image', 'like', '%unsplash%')->count());
        $this->assertSame(1, Project::where('title', 'Falafelcom')->count() - Project::where('title', 'Falafelcom')->where('is_active', false)->count());
    }

    public function test_optimize_command_builds_variants_for_stored_images_only(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('projects/cover.jpg', UploadedFile::fake()->image('cover.jpg', 1800, 1200)->getContent());
        $cat = $this->category();
        $stored = Project::create(['slug' => 'oma', 'title' => 'OMA', 'category' => 'Apps', 'project_category_id' => $cat->id, 'image' => 'projects/cover.jpg']);
        $remote = Project::create(['slug' => 'remote', 'title' => 'Remote', 'category' => 'Apps', 'image' => 'https://images.unsplash.com/x.jpg']);

        $this->artisan('projects:optimize-images')->assertSuccessful();

        $this->assertSame(['400', '800', '1600'], array_map('strval', array_keys($stored->fresh()->rawImageVariants()['webp'])));
        Storage::disk('public')->assertExists('projects/cover.jpg');
        $this->assertNull($remote->fresh()->rawImageVariants());
        $this->assertSame('https://images.unsplash.com/x.jpg', $remote->fresh()->getRawOriginal('image'));
    }

    // Audit 18: optional 2FA does not change login for accounts that never enabled it

    public function test_login_without_two_factor_is_unchanged(): void
    {
        $this->admin(['email' => 'a@clyx.agency', 'password' => 'secret-pass']);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@clyx.agency', 'password' => 'secret-pass'])
            ->assertOk()->assertJsonPath('user.two_factor_enabled', false);
    }

    public function test_two_factor_setup_confirm_and_login(): void
    {
        $admin = $this->admin(['email' => 'b@clyx.agency', 'password' => 'secret-pass']);
        Sanctum::actingAs($admin);

        $secret = $this->postJson('/api/v1/auth/two-factor/setup')->assertOk()->json('secret');
        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::code($secret)])
            ->assertOk()->assertJsonPath('two_factor_enabled', true);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => 'b@clyx.agency', 'password' => 'secret-pass'])
            ->assertStatus(422)->assertJsonPath('two_factor_required', true);
        $this->postJson('/api/v1/auth/login', ['email' => 'b@clyx.agency', 'password' => 'secret-pass', 'code' => '123456'])
            ->assertStatus(422)->assertJsonValidationErrors(['code']);
        $this->postJson('/api/v1/auth/login', ['email' => 'b@clyx.agency', 'password' => 'secret-pass', 'code' => Totp::code($secret)])
            ->assertOk()->assertJsonPath('user.two_factor_enabled', true);
    }

    public function test_only_super_admin_can_turn_on_two_factor(): void
    {
        // SQLite keeps the original role enum (super_admin, admin); MySQL renames admin to staff
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson('/api/v1/auth/two-factor/setup')->assertForbidden();
    }
}
