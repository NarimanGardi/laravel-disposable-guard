<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\DisposableGuardServiceProvider;
use NarimanGardi\DisposableGuard\Rules\NotDisposable;
use PHPUnit\Framework\Attributes\DataProvider;

class NotDisposableRuleTest extends TestCase
{
    protected const ENGLISH = 'This email address is not allowed. Please use a valid, non-disposable email.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(DomainStore::class)->replace(['mailinator.com', 'yopmail.com']);
    }

    /**
     * Both ways of writing the rule must behave the same.
     *
     * @return array<string, array{0: \Closure}>
     */
    public static function ruleForms(): array
    {
        return [
            'rule object' => [fn () => new NotDisposable],
            'string rule' => [fn () => 'not_disposable'],
        ];
    }

    #[DataProvider('ruleForms')]
    public function test_it_rejects_disposable_addresses(\Closure $rule): void
    {
        $validator = Validator::make(['email' => 'someone@inbox.mailinator.com'], ['email' => ['required', 'email', $rule()]]);

        $this->assertTrue($validator->fails());
        $this->assertSame([self::ENGLISH], $validator->errors()->get('email'));
    }

    #[DataProvider('ruleForms')]
    public function test_it_accepts_regular_addresses(\Closure $rule): void
    {
        $validator = Validator::make(['email' => 'someone@gmail.com'], ['email' => ['required', 'email', $rule()]]);

        $this->assertTrue($validator->passes());
    }

    #[DataProvider('ruleForms')]
    public function test_values_that_are_not_email_addresses_are_left_to_other_rules(\Closure $rule): void
    {
        foreach ([['a@mailinator.com'], 42, 'mailinator.com', 'not-an-email'] as $value) {
            $validator = Validator::make(['email' => $value], ['email' => [$rule()]]);

            $this->assertTrue($validator->passes(), var_export($value, true));
        }
    }

    #[DataProvider('ruleForms')]
    public function test_missing_and_empty_values_are_not_checked(\Closure $rule): void
    {
        $this->assertTrue(Validator::make([], ['email' => ['nullable', $rule()]])->passes());
        $this->assertTrue(Validator::make(['email' => null], ['email' => ['nullable', $rule()]])->passes());
        $this->assertTrue(Validator::make(['email' => ''], ['email' => [$rule()]])->passes());
    }

    #[DataProvider('ruleForms')]
    public function test_it_validates_each_item_of_an_array(\Closure $rule): void
    {
        $validator = Validator::make(
            ['emails' => ['ok@gmail.com', 'bad@yopmail.com', 'fine@example.org']],
            ['emails.*' => ['email', $rule()]]
        );

        $this->assertSame(['emails.1'], array_keys($validator->errors()->toArray()));
    }

    #[DataProvider('ruleForms')]
    public function test_the_message_follows_the_locale_at_validation_time(\Closure $rule): void
    {
        // Resolve the validator factory first, as a long-running worker would have.
        Validator::make(['email' => 'a@mailinator.com'], ['email' => [$rule()]])->fails();

        $expected = [
            'fr' => "Cette adresse e-mail n'est pas autorisée. Veuillez utiliser une adresse e-mail valide et non jetable.",
            'ar' => 'لا يُسمح باستخدام هذا البريد الإلكتروني. الرجاء استخدام بريد إلكتروني صالح وغير مؤقت.',
            'ckb' => 'ئەم ئیمەیڵە ڕێگەپێدراو نییە. تکایە ئیمەیڵێکی دروست و ناکاتی بەکاربهێنە.',
            'en' => self::ENGLISH,
        ];

        foreach ($expected as $locale => $message) {
            $this->app->setLocale($locale);

            $validator = Validator::make(['email' => 'a@mailinator.com'], ['email' => [$rule()]]);

            $this->assertSame($message, $validator->errors()->first('email'), $locale);
        }
    }

    #[DataProvider('ruleForms')]
    public function test_an_unsupported_locale_falls_back_to_english(\Closure $rule): void
    {
        $this->app->setLocale('de');

        $validator = Validator::make(['email' => 'a@mailinator.com'], ['email' => [$rule()]]);

        $this->assertSame(self::ENGLISH, $validator->errors()->first('email'));
    }

    #[DataProvider('ruleForms')]
    public function test_the_applications_own_validation_line_takes_precedence(\Closure $rule): void
    {
        Lang::addLines(['validation.not_disposable' => 'No throwaway address for :attribute.'], 'en');

        $validator = Validator::make(['email' => 'a@mailinator.com'], ['email' => [$rule()]]);

        $this->assertSame('No throwaway address for email.', $validator->errors()->first('email'));
    }

    public function test_the_string_rule_accepts_a_per_validator_message(): void
    {
        $validator = Validator::make(
            ['email' => 'a@mailinator.com'],
            ['email' => ['not_disposable']],
            ['email.not_disposable' => 'Custom for :attribute.']
        );

        $this->assertSame('Custom for email.', $validator->errors()->first('email'));
    }

    public function test_a_failing_store_does_not_fail_validation(): void
    {
        config(['disposable-guard.store' => 'database']);
        $this->app->forgetInstance(DomainStore::class);
        $this->app->forgetInstance(\NarimanGardi\DisposableGuard\DisposableGuard::class);

        $validator = Validator::make(['email' => 'a@mailinator.com'], ['email' => ['email', 'not_disposable', new NotDisposable]]);

        $this->assertTrue($validator->passes());
    }

    public function test_the_language_files_are_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(DisposableGuardServiceProvider::class, 'disposable-guard-lang');

        $this->assertSame([$this->app->langPath('vendor/disposable-guard')], array_values($paths));

        foreach (['en', 'ar', 'ckb', 'fr'] as $locale) {
            $this->assertFileExists(array_keys($paths)[0]."/{$locale}/validation.php");
        }
    }
}
