<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use LogicException;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\DisposableGuardServiceProvider;
use NarimanGardi\DisposableGuard\Exceptions\DomainAlreadyExists;
use NarimanGardi\DisposableGuard\Exceptions\InvalidDomain;
use NarimanGardi\DisposableGuard\Facades\DisposableGuard;
use NarimanGardi\DisposableGuard\Models\CustomDomain;
use NarimanGardi\DisposableGuard\Tests\Fixtures\Admin;
use NarimanGardi\DisposableGuard\Tests\Fixtures\Staff;

class CustomDomainsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['disposable-guard.custom.enabled' => true]);

        $this->createCustomDomainsTable();

        foreach (['dg_test_admins' => 'name', 'dg_test_staff' => 'display_name'] as $table => $nameColumn) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $blueprint) use ($nameColumn) {
                $blueprint->id();
                $blueprint->string($nameColumn)->nullable();
            });
        }

        $this->app->make(DomainStore::class)->replace(['mailinator.com', 'yopmail.com']);
    }

    protected function tearDown(): void
    {
        CustomDomain::resolveAddedByNameUsing(null);
        Schema::dropIfExists('dg_test_admins');
        Schema::dropIfExists('dg_test_staff');

        parent::tearDown();
    }

    // --- effect on the check -------------------------------------------------

    public function test_a_blocked_domain_is_disposable_immediately(): void
    {
        $this->assertFalse(DisposableGuard::isDisposable('a@new-temp.io'));

        DisposableGuard::custom()->block('new-temp.io');

        $this->assertTrue(DisposableGuard::isDisposable('a@new-temp.io'));
        $this->assertTrue(DisposableGuard::isDisposable('a@sub.new-temp.io'));
        $this->assertTrue(Validator::make(['email' => 'a@new-temp.io'], ['email' => 'email|not_disposable'])->fails());
    }

    public function test_an_allowed_domain_overrides_the_downloaded_list_immediately(): void
    {
        $this->assertTrue(DisposableGuard::isDisposable('a@mailinator.com'));

        DisposableGuard::custom()->allow('mailinator.com');

        $this->assertFalse(DisposableGuard::isDisposable('a@mailinator.com'));
        $this->assertFalse(DisposableGuard::isDisposable('a@inbox.mailinator.com'));
        $this->assertTrue(DisposableGuard::isDisposable('a@yopmail.com'));
    }

    public function test_removing_an_entry_takes_effect_immediately(): void
    {
        DisposableGuard::custom()->block('new-temp.io');
        DisposableGuard::custom()->allow('mailinator.com');
        DisposableGuard::isDisposable('a@new-temp.io');

        $this->assertTrue(DisposableGuard::custom()->remove('new-temp.io'));
        $this->assertTrue(DisposableGuard::custom()->remove('MAILINATOR.com'));

        $this->assertFalse(DisposableGuard::isDisposable('a@new-temp.io'));
        $this->assertTrue(DisposableGuard::isDisposable('a@mailinator.com'));
        $this->assertFalse(DisposableGuard::custom()->remove('new-temp.io'));
        $this->assertFalse(DisposableGuard::custom()->remove('not a domain'));
    }

    public function test_a_custom_allow_wins_over_the_config_blocklist_and_config_allow_over_a_custom_block(): void
    {
        config(['disposable-guard.block' => ['blocked-in-config.com'], 'disposable-guard.allow' => ['allowed-in-config.com']]);

        DisposableGuard::custom()->allow('blocked-in-config.com');
        DisposableGuard::custom()->block('allowed-in-config.com');

        $this->assertFalse(DisposableGuard::isDisposable('a@blocked-in-config.com'));
        $this->assertFalse(DisposableGuard::isDisposable('a@allowed-in-config.com'));
    }

    public function test_entries_are_read_from_the_cache_not_the_database_on_every_check(): void
    {
        DisposableGuard::custom()->block('new-temp.io');
        DisposableGuard::isDisposable('a@new-temp.io');

        DB::enableQueryLog();
        DisposableGuard::isDisposable('b@new-temp.io');
        DisposableGuard::isDisposable('c@gmail.com');
        DisposableGuard::isDisposable('d@gmail.com');

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_works_without_result_caching(): void
    {
        config(['disposable-guard.cache.ttl' => 0]);

        DisposableGuard::custom()->block('new-temp.io');
        $this->assertTrue(DisposableGuard::isDisposable('a@new-temp.io'));

        DisposableGuard::custom()->remove('new-temp.io');
        $this->assertFalse(DisposableGuard::isDisposable('a@new-temp.io'));
    }

    public function test_it_works_together_with_the_database_store(): void
    {
        config(['disposable-guard.store' => 'database']);
        $this->app->forgetInstance(DomainStore::class);
        $this->app->forgetInstance(\NarimanGardi\DisposableGuard\DisposableGuard::class);
        DisposableGuard::clearResolvedInstances();
        $this->createDomainsTable();
        $this->app->make(DomainStore::class)->replace(['mailinator.com']);

        DisposableGuard::custom()->block('new-temp.io');
        DisposableGuard::custom()->allow('mailinator.com');

        $this->assertTrue(DisposableGuard::isDisposable('a@new-temp.io'));
        $this->assertFalse(DisposableGuard::isDisposable('a@mailinator.com'));
    }

    // --- separation from the downloaded list -----------------------------------

    public function test_the_list_update_never_touches_custom_entries_and_they_never_touch_the_list(): void
    {
        config(['disposable-guard.store' => 'database', 'disposable-guard.min_domains' => 2, 'disposable-guard.source' => 'https://lists.test/domains.txt']);
        $this->app->forgetInstance(DomainStore::class);
        $this->createDomainsTable();

        DisposableGuard::custom()->block('new-temp.io', 'seen in sign-ups');
        DisposableGuard::custom()->allow('mailinator.com');

        Http::fake(['https://lists.test/domains.txt' => Http::response("mailinator.com\nyopmail.com\nother.com\n", 200)]);
        $this->artisan('disposable-guard:update')->assertSuccessful();

        $this->assertSame(['mailinator.com', 'new-temp.io'], CustomDomain::query()->orderBy('domain')->pluck('domain')->all());
        $this->assertSame(['mailinator.com', 'other.com', 'yopmail.com'], DB::table('disposable_domains')->orderBy('domain')->pluck('domain')->all());

        DisposableGuard::custom()->remove('mailinator.com');

        $this->assertSame(3, DB::table('disposable_domains')->count());
    }

    // --- create --------------------------------------------------------------

    public function test_domains_are_normalized_and_an_email_address_is_accepted(): void
    {
        $this->assertSame('new-temp.io', DisposableGuard::custom()->block('  New-Temp.IO. ')->domain);
        $this->assertSame('other-temp.io', DisposableGuard::custom()->block('someone@Other-Temp.io')->domain);
    }

    public function test_invalid_domains_are_rejected(): void
    {
        foreach (['', 'localhost', 'not a domain', 'http://example.com', '-bad.com', 'a@'] as $value) {
            try {
                DisposableGuard::custom()->block($value);
                $this->fail("[{$value}] was accepted.");
            } catch (InvalidDomain) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, CustomDomain::query()->count());
    }

    public function test_a_domain_can_only_be_added_once(): void
    {
        DisposableGuard::custom()->block('new-temp.io');

        foreach (['block', 'allow'] as $method) {
            try {
                DisposableGuard::custom()->{$method}('NEW-TEMP.io');
                $this->fail('The duplicate was accepted.');
            } catch (DomainAlreadyExists $exception) {
                $this->assertStringContainsString('already on the custom list (as "block")', $exception->getMessage());
            }
        }

        $this->assertSame(1, CustomDomain::query()->count());
    }

    public function test_an_unknown_type_is_rejected(): void
    {
        $this->expectException(InvalidDomain::class);

        DisposableGuard::custom()->add('new-temp.io', 'maybe');
    }

    public function test_the_note_is_stored_and_blank_notes_become_null(): void
    {
        $this->assertSame('Reported by support', DisposableGuard::custom()->block('a-temp.io', 'Reported by support')->fresh()->note);
        $this->assertNull(DisposableGuard::custom()->block('b-temp.io', '   ')->fresh()->note);
        $this->assertNull(DisposableGuard::custom()->block('c-temp.io')->fresh()->note);
    }

    public function test_creating_through_the_model_is_validated_and_takes_effect_too(): void
    {
        CustomDomain::query()->create(['domain' => 'Direct-Temp.IO', 'type' => CustomDomain::BLOCK]);

        $this->assertSame('direct-temp.io', CustomDomain::query()->first()->domain);
        $this->assertTrue(DisposableGuard::isDisposable('a@direct-temp.io'));

        $this->expectException(InvalidDomain::class);
        CustomDomain::query()->create(['domain' => 'nope', 'type' => CustomDomain::BLOCK]);
    }

    // --- no editing ----------------------------------------------------------

    public function test_entries_cannot_be_edited(): void
    {
        $entry = DisposableGuard::custom()->block('new-temp.io', 'original');

        foreach ([['domain' => 'changed.io'], ['type' => 'allow'], ['note' => 'changed']] as $change) {
            try {
                $entry->fresh()->update($change);
                $this->fail('The edit was accepted.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be edited', $exception->getMessage());
            }
        }

        $stored = CustomDomain::query()->first();
        $this->assertSame(['new-temp.io', 'block', 'original'], [$stored->domain, $stored->type, $stored->note]);
    }

    public function test_deleting_through_the_model_takes_effect_immediately(): void
    {
        $entry = DisposableGuard::custom()->block('new-temp.io');
        $this->assertTrue(DisposableGuard::isDisposable('a@new-temp.io'));

        $entry->delete();

        $this->assertFalse(DisposableGuard::isDisposable('a@new-temp.io'));
    }

    // --- who added it --------------------------------------------------------

    public function test_the_authenticated_account_is_recorded_whatever_its_model(): void
    {
        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        $staff = Staff::query()->create(['display_name' => 'Sam Staff']);

        $this->actingAs($admin);
        $byAdmin = DisposableGuard::custom()->block('a-temp.io');

        $this->actingAs($staff);
        $byStaff = DisposableGuard::custom()->allow('b-temp.io');

        $this->assertTrue($byAdmin->fresh()->addedBy->is($admin));
        $this->assertTrue($byStaff->fresh()->addedBy->is($staff));
        $this->assertSame(Admin::class, $byAdmin->added_by_type);
        $this->assertSame(Staff::class, $byStaff->added_by_type);
    }

    public function test_the_account_can_be_passed_explicitly_and_wins_over_the_authenticated_one(): void
    {
        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        $staff = Staff::query()->create(['display_name' => 'Sam Staff']);

        $this->actingAs($admin);
        $entry = DisposableGuard::custom()->block('a-temp.io', null, $staff);

        $this->assertTrue($entry->fresh()->addedBy->is($staff));
    }

    public function test_nobody_is_recorded_without_an_authenticated_account(): void
    {
        $entry = DisposableGuard::custom()->block('a-temp.io')->fresh();

        $this->assertNull($entry->added_by_type);
        $this->assertNull($entry->added_by_id);
        $this->assertNull($entry->addedBy);
        $this->assertNull($entry->added_by_name);
    }

    public function test_the_name_falls_back_to_common_attributes_then_to_the_model_and_id(): void
    {
        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        $staff = Staff::query()->create(['display_name' => 'Sam Staff']);

        $this->assertSame('Dana Admin', DisposableGuard::custom()->block('a-temp.io', null, $admin)->added_by_name);
        $this->assertSame('Staff #'.$staff->id, DisposableGuard::custom()->block('b-temp.io', null, $staff)->added_by_name);
    }

    public function test_the_application_can_say_how_to_get_the_name(): void
    {
        CustomDomain::resolveAddedByNameUsing(fn ($model) => match (true) {
            $model instanceof Staff => $model->display_name,
            default => strtoupper($model->name),
        });

        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        $staff = Staff::query()->create(['display_name' => 'Sam Staff']);

        $this->assertSame('DANA ADMIN', DisposableGuard::custom()->block('a-temp.io', null, $admin)->added_by_name);
        $this->assertSame('Sam Staff', DisposableGuard::custom()->block('b-temp.io', null, $staff)->added_by_name);
    }

    public function test_the_name_is_null_when_the_account_was_deleted(): void
    {
        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        $entry = DisposableGuard::custom()->block('a-temp.io', null, $admin);

        $admin->delete();

        $this->assertNull($entry->fresh()->added_by_name);
        $this->assertTrue(DisposableGuard::isDisposable('a@a-temp.io'));
    }

    // --- listing -------------------------------------------------------------

    public function test_entries_can_be_listed_and_queried_for_an_admin_panel(): void
    {
        $admin = Admin::query()->create(['name' => 'Dana Admin']);
        DisposableGuard::custom()->block('b-temp.io', 'second', $admin);
        DisposableGuard::custom()->allow('a-partner.com', 'first', $admin);

        $this->assertSame(['a-partner.com', 'b-temp.io'], DisposableGuard::custom()->all()->pluck('domain')->all());
        $this->assertSame(['b-temp.io'], DisposableGuard::custom()->domains('block'));
        $this->assertSame(['a-partner.com'], DisposableGuard::custom()->domains('allow'));
        $this->assertSame('allow', DisposableGuard::custom()->find('A-Partner.com')->type);
        $this->assertNull(DisposableGuard::custom()->find('unknown.com'));

        $page = DisposableGuard::custom()->query()->with('addedBy')->where('type', 'block')->paginate(10);
        $this->assertSame(1, $page->total());
        $this->assertSame('Dana Admin', $page->items()[0]->added_by_name);
    }

    // --- off, broken, publishing ---------------------------------------------

    public function test_it_is_off_by_default_and_then_changes_nothing(): void
    {
        DisposableGuard::custom()->block('new-temp.io');
        config(['disposable-guard.custom.enabled' => false]);

        $this->assertFalse(DisposableGuard::isDisposable('a@new-temp.io'));

        $this->expectException(LogicException::class);
        DisposableGuard::custom()->block('other-temp.io');
    }

    public function test_the_default_config_has_it_disabled(): void
    {
        $defaults = require __DIR__.'/../config/disposable-guard.php';

        $this->assertFalse($defaults['custom']['enabled']);
    }

    public function test_a_missing_table_does_not_break_the_check(): void
    {
        Log::spy();
        $this->customDomainsTableMigration()->down();

        $this->assertTrue(DisposableGuard::isDisposable('a@mailinator.com'));
        $this->assertFalse(DisposableGuard::isDisposable('a@gmail.com'));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_table_name_and_connection_are_configurable(): void
    {
        config([
            'database.connections.second' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'disposable-guard.custom.connection' => 'second',
            'disposable-guard.custom.table' => 'manual_domains',
        ]);
        $this->customDomainsTableMigration()->up();

        DisposableGuard::custom()->block('new-temp.io');

        $this->assertSame(1, DB::connection('second')->table('manual_domains')->count());
        $this->assertTrue(DisposableGuard::isDisposable('a@new-temp.io'));

        config(['disposable-guard.custom.connection' => null, 'disposable-guard.custom.table' => 'disposable_custom_domains']);
    }

    public function test_the_migration_is_publishable_on_its_own(): void
    {
        $paths = ServiceProvider::pathsToPublish(DisposableGuardServiceProvider::class, 'disposable-guard-custom-migrations');

        $this->assertCount(1, $paths);
        $this->assertFileExists(array_keys($paths)[0]);
        $this->assertStringEndsWith('_create_disposable_custom_domains_table.php', array_values($paths)[0]);
    }
}
