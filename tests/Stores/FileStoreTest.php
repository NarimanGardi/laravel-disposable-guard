<?php

namespace NarimanGardi\DisposableGuard\Tests\Stores;

use NarimanGardi\DisposableGuard\Stores\FileStore;
use NarimanGardi\DisposableGuard\Tests\TestCase;

class FileStoreTest extends TestCase
{
    protected function store(): FileStore
    {
        return new FileStore($this->temporaryDirectory.'/nested/domains.txt');
    }

    public function test_a_missing_file_is_empty_and_contains_nothing(): void
    {
        $store = $this->store();

        $this->assertTrue($store->isEmpty());
        $this->assertSame(0, $store->count());
        $this->assertFalse($store->containsAny(['mailinator.com']));
    }

    public function test_it_finds_the_first_middle_and_last_domain(): void
    {
        $store = $this->store();
        $store->replace(['mailinator.com', 'yopmail.com', '0815.ru', 'guerrillamail.com', 'tempmail.dev']);

        foreach (['0815.ru', 'guerrillamail.com', 'mailinator.com', 'tempmail.dev', 'yopmail.com'] as $domain) {
            $this->assertTrue($store->containsAny([$domain]), $domain);
        }
    }

    public function test_it_does_not_match_absent_or_partial_domains(): void
    {
        $store = $this->store();
        $store->replace(['mailinator.com', 'yopmail.com']);

        foreach (['gmail.com', 'mailinator.co', 'mailinator.comm', 'ailinator.com', 'mail', '', '00', 'zzz.zz'] as $domain) {
            $this->assertFalse($store->containsAny([$domain]), $domain);
        }
    }

    public function test_contains_any_matches_when_one_of_several_is_listed(): void
    {
        $store = $this->store();
        $store->replace(['mailinator.com']);

        $this->assertTrue($store->containsAny(['a.b.mailinator.com', 'b.mailinator.com', 'mailinator.com']));
        $this->assertFalse($store->containsAny(['a.gmail.com', 'gmail.com']));
        $this->assertFalse($store->containsAny([]));
    }

    public function test_replace_sorts_deduplicates_and_counts(): void
    {
        $store = $this->store();

        $this->assertSame(3, $store->replace(['b.com', 'a.com', 'b.com', '', 'c.com']));
        $this->assertSame(3, $store->count());
        $this->assertFalse($store->isEmpty());
        $this->assertSame("a.com\nb.com\nc.com\n", file_get_contents($this->temporaryDirectory.'/nested/domains.txt'));
    }

    public function test_replace_swaps_the_whole_list_and_leaves_no_temporary_files(): void
    {
        $store = $this->store();
        $store->replace(['old.com']);
        $store->replace(['new.com']);

        $this->assertFalse($store->containsAny(['old.com']));
        $this->assertTrue($store->containsAny(['new.com']));
        $this->assertSame(['domains.txt'], array_values(array_diff(scandir($this->temporaryDirectory.'/nested'), ['.', '..'])));
    }

    public function test_replacing_with_nothing_empties_the_list(): void
    {
        $store = $this->store();
        $store->replace(['old.com']);
        $store->replace([]);

        $this->assertTrue($store->isEmpty());
        $this->assertFalse($store->containsAny(['old.com']));
    }

    public function test_a_single_domain_list_works(): void
    {
        $store = $this->store();
        $store->replace(['only.com']);

        $this->assertTrue($store->containsAny(['only.com']));
        $this->assertFalse($store->containsAny(['a.com']));
        $this->assertFalse($store->containsAny(['z.com']));
    }

    public function test_every_domain_of_a_large_list_is_found_and_no_other(): void
    {
        mt_srand(20261224);

        $random = function (): string {
            $length = mt_rand(1, 40);
            $name = '';

            for ($i = 0; $i < $length; $i++) {
                $name .= 'abcdefghijklmnopqrstuvwxyz0123456789-.'[mt_rand(0, 37)];
            }

            return $name.'.'.['com', 'net', 'io', 'co.uk', 'x'][mt_rand(0, 4)];
        };

        $listed = [];
        while (count($listed) < 5000) {
            $listed[$random()] = true;
        }

        $absent = [];
        while (count($absent) < 2000) {
            $domain = $random();
            if (! isset($listed[$domain])) {
                $absent[$domain] = true;
            }
        }

        $store = $this->store();
        $store->replace(array_map('strval', array_keys($listed)));

        foreach (array_keys($listed) as $domain) {
            $this->assertTrue($store->containsAny([(string) $domain]), (string) $domain);
        }

        foreach (array_keys($absent) as $domain) {
            $this->assertFalse($store->containsAny([(string) $domain]), (string) $domain);
        }

        mt_srand();
    }
}
