# Filament Preflight · 0.1.0-alpha.1

[Turkish guide](README.tr.md)

Save the **Contact** settings while the **General** draft is incomplete. Browse **10,000 orders** in a read-only table whose rendered rows stay within three pages. The two helpers work independently.

## Install from this checkout

In an existing Filament 5 application with Livewire 4, point Composer at the local `filament` directory. Replace the example path with the path relative to your app. Add this entry to the repositories in your application `composer.json`, then run the command below.

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../saas-preflight/filament",
            "options": {
                "versions": {"tosundebug/filament-preflight": "0.1.0-alpha.1"}
            }
        }
    ]
}
```

```sh
composer require tosundebug/filament-preflight:0.1.0-alpha.1
```

No service provider or migrations to register. The examples are standalone Livewire component source files. Copy the one you need to your app, change its namespace and adapt the queries and authorization. The package does not register routes or create a database. Do not expose the demo IDs as tenant or access checks.

## One tab, one write

[Settings.php](examples/Settings.php) uses a demo row in `settings(id, title, email)` and the `manage-demo` gate. Give each tab a server-defined key such as `contact`, a named Filament schema method `contactForm(Schema $schema)`, and a public array with the same state path, `contact`. Fill each schema on mount. Declare the allowed fields and writer on the server.

```php
use TosunDebug\FilamentPreflight\SettingsTab;

$contact = new SettingsTab(
    'contact', 'Contact', 'Save contact', ['email'],
    fn () => Gate::allows('update', $account),
    fn (array $data) => $account->update($data),
);
```

Add `$contact->component($this)` to `Tabs::make('Settings')->tabs([...])`. The embedded action binds its own form. A separate dispatch button can use `SettingsTab::save($this, $key, $this->tabs())` with a fixed server registry. Use distinct keys. Never resolve arbitrary methods from a client-supplied key. Authorize loading the record separately. Each save checks the permission again, rejects extra or nested fields, then validates and dehydrates only the named form. Unknown tab keys produce a validation error on `tab`. The sibling draft stays in Livewire state.

Use scalar or null fields. Relationships, files, repeaters and before-dehydration hooks are outside this contract. The writer owns transactions and any concurrency checks. For a real application, scope every read and write to the authenticated user and tenant.

## Bounded read-only table

[Orders.php](examples/Orders.php) uses `orders(id, tenant, reference)`. Its Next and Back actions shift a server-side window by one page. Changing the prefix resets it to page one. Only the page number and filter need to persist between requests.

```php
use TosunDebug\FilamentPreflight\RowWindow;

$query = DB::table('orders')->where('tenant', $tenantId)->select('id', 'reference');
$window = RowWindow::read($query, page: 3, size: 50);
$table->paginated(false)->records(fn () => $window->records);
```

Supply a tenant-scoped, unpaginated Laravel query builder with a unique integer `id` column. The helper clones the builder, orders by ascending ID and fetches at most three pages in one query. Page size is 1–100. Records are keyed by ID. At size 50, page one returns rows 1–100 and page three returns rows 51–200 for contiguous IDs starting at 1. Adjacent windows overlap by design. `hasNext` and `hasPrevious` describe the center page. An out-of-range page returns no rows. Reset to the first page when the underlying scope changes.

This is explicit navigation. It does not implement automatic scrolling, browser-side virtualization or selection across windows. Offset pagination may shift during concurrent inserts or deletes. The bound applies to row count. Project only needed fields to control bytes. No browser memory benchmark was run.

## Verify

From this package directory, with PHP 8.4, Composer 2, intl, mbstring, DOM, zip and PDO SQLite:

```sh
composer validate --strict
composer install --no-interaction --prefer-dist --no-plugins --no-scripts --no-progress
composer test
```

The [Testbench suite](tests/IntegrationTest.php) exercises both examples with isolated in-memory fixtures. It runs a Filament save action, checks authorization and preserved drafts, traverses 200 center pages, and parses rendered HTML with DOM/XPath after navigation and filtering. The lock file was tested locally with Laravel 12.78.0, Filament 5.12.7 and Livewire 4.4.14.
