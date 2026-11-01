<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\MenuManagement;
use App\Filament\Resources\Articles\ArticleResource;
use App\Filament\Resources\ArticleTasks\ArticleTaskResource;
use App\Filament\Resources\LibraryGames\Pages\EditLibraryGame;
use App\Filament\Resources\LibraryGames\Pages\ListLibraryGames;
use App\Filament\Resources\LibraryProviders\Pages\ManageLibraryProviders;
use App\Filament\Resources\Sites\SiteResource;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\LibraryGame;
use App\Models\LibraryProvider;
use App\Models\User;
use App\Support\Settings;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminMenuUsersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($this->admin);
    }

    public function test_menu_names_groups_and_order_can_be_edited(): void
    {
        $this->assertArrayHasKey('site_resource', MenuManagement::items());

        Livewire::test(MenuManagement::class)
            ->set('data.groups.系统', '系统设置')
            ->set('data.items.site_resource.label', '我的站点')
            ->set('data.items.site_resource.sort', '9')
            ->set('data.items.article_resource.label', '文章列表')
            ->set('data.items.article_resource.group', '站点')
            ->call('save');

        $this->assertSame('我的站点', SiteResource::getNavigationLabel());
        $this->assertSame(9, SiteResource::getNavigationSort());
        $this->assertSame('站点', ArticleResource::getNavigationGroup());
        $this->assertSame('文章列表', ArticleTaskResource::getNavigationParentItem(), 'the queue stays under the renamed item');
        $this->assertSame('系统设置', MenuManagement::getNavigationGroup());
        $this->assertSame(['系统' => '系统设置'], Settings::get('admin_menu')['groups']);

        $this->get('https://admin.test/admin/menu')->assertOk()->assertSee('我的站点')->assertSee('系统设置');

        Livewire::test(MenuManagement::class)->callAction('reset');
        $this->assertSame([], Settings::get('admin_menu'));
    }

    public function test_group_names_must_stay_unique(): void
    {
        Livewire::test(MenuManagement::class)->set('data.groups.系统', '站点')->call('save');

        $this->assertSame([], Settings::get('admin_menu'));
    }

    public function test_admin_accounts_can_be_managed(): void
    {
        $this->get('https://admin.test/admin/users')->assertOk()->assertSee($this->admin->username);

        Livewire::test(ManageUsers::class)
            ->callAction('create', ['name' => 'Ana', 'username' => 'ana', 'role' => User::ROLE_EDITOR, 'password' => 'secret123'])
            ->assertHasNoActionErrors();
        $ana = User::where('username', 'ana')->sole();
        $this->assertTrue(password_verify('secret123', $ana->password));
        $this->assertFalse($ana->isAdmin());

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make(EditAction::getDefaultName())->table($ana), ['name' => 'Ana B', 'password' => ''])
            ->assertHasNoActionErrors();
        $this->assertSame('Ana B', $ana->fresh()->name);
        $this->assertTrue(password_verify('secret123', $ana->fresh()->password), 'an empty password keeps the old one');

        Livewire::test(ManageUsers::class)->callAction(TestAction::make(DeleteAction::getDefaultName())->table($ana));
        $this->assertNull(User::find($ana->id));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_EDITOR]));
        $this->get('https://admin.test/admin/users')->assertForbidden();
    }

    public function test_the_last_admin_keeps_the_role(): void
    {
        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make(EditAction::getDefaultName())->table($this->admin), ['role' => User::ROLE_EDITOR])
            ->assertHasActionErrors(['role']);

        $this->assertTrue($this->admin->fresh()->isAdmin());
    }

    public function test_game_library_lists_imports_and_edits_games(): void
    {
        LibraryGame::create(['key' => 'aviator', 'title' => 'Aviator', 'provider' => 'Spribe', 'data' => ['rtp' => '97%', 'types' => ['crash']], 'source' => 'ai', 'is_active' => true]);
        Livewire::test(ListLibraryGames::class)->assertSee('Aviator')
            ->callAction('import', ['lines' => "Fortune Tiger | PG Soft | 96,81% | Média\nx\n"])->assertHasNoActionErrors();
        $tiger = LibraryGame::firstWhere('key', 'fortunetiger');
        $this->assertSame(['manual', 'PG Soft', '96.81%'], [$tiger->source, $tiger->provider, $tiger->data['rtp']]);
        $this->assertSame(2, LibraryGame::count(), 'too-short names are skipped');

        $aviator = LibraryGame::firstWhere('key', 'aviator');
        Livewire::test(EditLibraryGame::class, ['record' => $aviator->id])
            ->fillForm(['data.rtp' => '97.1%'])->call('save')->assertHasNoFormErrors();
        $aviator->refresh();
        $this->assertSame(['manual', '97.1%', ['crash']], [$aviator->source, $aviator->data['rtp'], $aviator->data['types']]);
        Livewire::test(EditLibraryGame::class, ['record' => $aviator->id])
            ->fillForm(['title' => 'FORTUNE TIGER'])->call('save')->assertHasFormErrors(['title']);
    }

    public function test_provider_library_lists_and_adds_providers(): void
    {
        LibraryProvider::create(['key' => 'pgsoft', 'name' => 'PG Soft', 'data' => ['founded' => '2015'], 'source' => 'import']);
        Livewire::test(ManageLibraryProviders::class)->assertSee('PG Soft')
            ->callAction('create', ['name' => 'JILI'])->assertHasNoActionErrors();
        $this->assertSame('manual', LibraryProvider::firstWhere('key', 'jili')?->source);
    }

    public function test_login_uses_a_plain_account_name_and_two_step_login_is_optional(): void
    {
        auth()->logout();
        User::factory()->create(['username' => 'boss', 'email' => null, 'password' => 'secret123', 'role' => User::ROLE_ADMIN]);

        Livewire::test(Login::class)
            ->set('data.username', 'boss')->set('data.password', 'wrong')->call('authenticate')
            ->assertHasErrors(['data.username']);
        Livewire::test(Login::class)
            ->set('data.username', 'boss')->set('data.password', 'secret123')->call('authenticate')
            ->assertHasNoErrors()->assertRedirect();
        $this->assertSame('boss', auth()->user()->username);

        // Two-step login is not forced by default: the panel opens without binding an authenticator.
        $this->assertFalse((bool) Settings::get('mfa_required'));
        $this->get('https://admin.test/admin')->assertOk();

        // Binding one anyway works without an e-mail address (the authenticator shows the account name).
        $this->assertSame('boss', auth()->user()->getAppAuthenticationHolderName());
        $this->assertStringStartsWith('data:', AppAuthentication::make()->generateQrCodeDataUri('JBSWY3DPEHPK3PXP'));
    }
}
