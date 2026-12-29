<?php

declare(strict_types=1);

namespace TosunDebug\FilamentPreflight\Tests;

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use TosunDebug\FilamentPreflight\Examples\Orders;
use TosunDebug\FilamentPreflight\Examples\Settings;
use TosunDebug\FilamentPreflight\RowWindow;
use TosunDebug\FilamentPreflight\SettingsTab;

final class IntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            \Livewire\LivewireServiceProvider::class,
            \BladeUI\Icons\BladeIconsServiceProvider::class,
            \BladeUI\Heroicons\BladeHeroiconsServiceProvider::class,
            \RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider::class,
            \Filament\Support\SupportServiceProvider::class,
            \Filament\Schemas\SchemasServiceProvider::class,
            \Filament\Actions\ActionsServiceProvider::class,
            \Filament\Forms\FormsServiceProvider::class,
            \Filament\Infolists\InfolistsServiceProvider::class,
            \Filament\Notifications\NotificationsServiceProvider::class,
            \Filament\QueryBuilder\QueryBuilderServiceProvider::class,
            \Filament\Tables\TablesServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertTrue(class_exists(SettingsTab::class), 'Tab-local save API missing');
        $this->assertTrue(class_exists(RowWindow::class), 'Table window API missing');
        require_once __DIR__.'/../examples/Settings.php';
        require_once __DIR__.'/../examples/Orders.php';
    }

    private function settings(): \Livewire\Features\SupportTesting\Testable
    {
        DB::statement('CREATE TABLE settings (id INTEGER PRIMARY KEY, title TEXT, email TEXT)');
        DB::table('settings')->insert([
            'id' => 1, 'title' => 'Original', 'email' => 'old@example.org',
        ]);
        \Illuminate\Support\Facades\Gate::define('manage-demo', fn ($user = null) => true);

        return Livewire::test(Settings::class)
            ->assertSee('General')->assertSee('Contact')->assertSee('Save general')
            ->assertSee('Save contact');
    }

    public function test_general_tab_keeps_the_invalid_contact_draft_and_stored_address(): void
    {
        $this->settings()
            ->set('contact.email', 'unfinished')
            ->set('general.title', 'Updated')
            ->call('saveTab', 'general')
            ->assertHasNoErrors()
            ->assertSet('contact.email', 'unfinished');

        $this->assertSame(['id' => 1, 'title' => 'Updated', 'email' => 'old@example.org'],
            (array) DB::table('settings')->first());
    }

    public function test_embedded_filament_action_runs_with_an_unfinished_sibling(): void
    {
        $this->settings()->set('contact.email', 'unfinished')
            ->set('general.title', 'From action')
            ->call('mountAction', 'saveGeneral', [], ['schemaComponent' => 'form.general'])
            ->assertHasNoErrors()
            ->assertSet('contact.email', 'unfinished');
        $this->assertSame('From action', DB::table('settings')->value('title'));
        $this->assertSame('old@example.org', DB::table('settings')->value('email'));
    }

    public function test_contact_validation_then_save_ignores_empty_general_tab(): void
    {
        $host = $this->settings()->set('general.title', '')
            ->set('contact.email', 'invalid')->call('saveTab', 'contact')
            ->assertHasErrors(['contact.email' => 'email']);
        $this->assertSame('old@example.org', DB::table('settings')->value('email'));
        $host->set('contact.email', 'new@example.org')->call('saveTab', 'contact')
            ->assertHasNoErrors()->assertSet('general.title', '');
        $this->assertSame('new@example.org', DB::table('settings')->value('email'));
        $this->assertSame('Original', DB::table('settings')->value('title'));
    }

    public function test_extra_fields_and_unknown_tabs_never_reach_the_writer(): void
    {
        $host = $this->settings()->set('general.title', 'Rejected')
            ->set('general.email', 'other@example.org');
        $host->call('saveTab', 'general')->assertHasErrors(['general']);
        $host->call('saveTab', 'unregistered')->assertHasErrors(['tab']);
        $this->assertSame('Original', DB::table('settings')->value('title'));
        $this->assertSame('old@example.org', DB::table('settings')->value('email'));
    }

    public function test_permission_is_checked_again_on_save(): void
    {
        $host = $this->settings()->set('general.title', 'Rejected');
        \Illuminate\Support\Facades\Gate::define('manage-demo', fn ($user = null) => false);
        $host->call('saveTab', 'general')->assertForbidden();
        $this->assertSame('Original', DB::table('settings')->value('title'));
    }

    private function orders(): void
    {
        DB::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, tenant INTEGER, reference TEXT)');
        foreach (array_chunk(range(1, 10000), 200) as $ids) {
            DB::table('orders')->insert(array_map(fn (int $id) => [
                'id' => $id, 'tenant' => 1, 'reference' => sprintf('order-%05d', $id),
            ], $ids));
        }
        DB::table('orders')->insert(['id' => 10001, 'tenant' => 2, 'reference' => 'outside']);
    }

    public function test_entire_dataset_has_no_gaps_or_duplicates_in_center_pages(): void
    {
        $this->orders();
        $query = DB::table('orders')->where('tenant', 1)->select(['id', 'reference']);
        $ids = [];
        for ($page = 1; $page <= 200; $page++) {
            $window = RowWindow::read($query, $page);
            $this->assertLessThanOrEqual(150, count($window->records));
            $this->assertSame($page > 1, $window->hasPrevious);
            $this->assertSame($page < 200, $window->hasNext);
            array_push($ids, ...array_slice(array_keys($window->records), $page === 1 ? 0 : 50, 50));
        }
        $this->assertSame(range(1, 10000), $ids);
        $this->assertNull($query->limit);
        $this->assertNull($query->offset);
    }

    public function test_livewire_moves_in_both_directions_and_replaces_records(): void
    {
        $this->orders();
        $host = Livewire::test(Orders::class)->assertSee('order-00001')
            ->assertSee('order-00100')->assertDontSee('order-00101')
            ->call('forward')->call('forward')
            ->assertDontSee('order-00001')->assertSee('order-00200')
            ->assertDontSee('order-00201')->assertDontSee('outside');
        $this->assertCount(150, $host->instance()->getTableRecords());
        $this->assertStringNotContainsString('order-', json_encode($host->snapshot, JSON_THROW_ON_ERROR));
        $this->assertSame(3, $host->get('windowPage'));
        $host->call('back')->assertSee('order-00001')->assertDontSee('order-00200');
    }

    private function renderedRows(string $html): array
    {
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $nodes = (new \DOMXPath($doc))->query('//table/tbody/tr');
        $rows = [];
        foreach ($nodes as $node) {
            $rows[] = trim($node->textContent);
        }

        return $rows;
    }

    public function test_rendered_rows_are_replaced_on_navigation_and_filter_change(): void
    {
        $this->orders();
        $host = Livewire::test(Orders::class);
        $references = fn (int $from, int $to) => array_map(
            fn (int $id) => sprintf('order-%05d', $id), range($from, $to),
        );
        $this->assertSame($references(1, 100), $this->renderedRows($host->html()));
        $host->call('forward')->call('forward');
        $this->assertSame($references(51, 200), $this->renderedRows($host->html()));
        $host->call('back');
        $this->assertSame($references(1, 150), $this->renderedRows($host->html()));
        $host->set('prefix', 'order-0999')->assertSet('windowPage', 1);
        $this->assertSame($references(9990, 9999), $this->renderedRows($host->html()));
        $host->call('forward')->assertSet('windowPage', 1);
        $host->set('prefix', 'outside')->assertDontSee('outside', escape: false);
        $this->assertSame([], $this->renderedRows($host->html()));
        $host->set('prefix', '');
        $this->assertSame($references(1, 100), $this->renderedRows($host->html()));
    }

    public function test_partial_end_empty_filter_and_invalid_bounds(): void
    {
        $this->orders();
        $query = DB::table('orders')->where('id', '<=', 101);
        $window = RowWindow::read($query, 3);
        $this->assertSame(range(51, 101), array_keys($window->records));
        $this->assertFalse($window->hasNext);
        $this->assertSame([], RowWindow::read($query, 4)->records);
        $this->assertSame([], RowWindow::read($query->where('id', '<', 0), 1)->records);
        foreach ([[0, 5], [1, 0], [1, 101], [PHP_INT_MAX, 2]] as [$page, $size]) {
            try {
                RowWindow::read($query, $page, $size);
                $this->fail('Invalid pagination accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_duplicate_ids_do_not_overwrite_records(): void
    {
        DB::statement('CREATE TABLE non_unique (id INTEGER)');
        DB::table('non_unique')->insert([['id' => 2], ['id' => 2]]);
        $this->expectException(\UnexpectedValueException::class);
        RowWindow::read(DB::table('non_unique'), 1);
    }

    public function test_group_limit_is_rejected_before_it_replaces_the_window_offset(): void
    {
        $this->orders();
        $query = DB::table('orders')->where('tenant', 1);
        $this->assertSame(range(21, 50), array_keys(RowWindow::read($query, 4, 10)->records));

        $this->expectException(\InvalidArgumentException::class);
        RowWindow::read($query->groupLimit(1, 'tenant'), 4, 10);
    }

    public function test_an_existing_limit_is_never_silently_widened(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RowWindow::read(DB::table('orders')->limit(1), 1);
    }
}
