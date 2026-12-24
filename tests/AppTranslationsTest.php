<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Support\Facades\Validator;
use NarimanGardi\DisposableGuard\Contracts\DomainStore;
use NarimanGardi\DisposableGuard\Rules\NotDisposable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The application's own lang directory can override and extend the
 * translations without touching the package.
 */
class AppTranslationsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $lang = $this->temporaryDirectory.'/lang';

        $this->writeLang($lang.'/vendor/disposable-guard/fr/validation.php', 'Remplacé par le projet.');
        $this->writeLang($lang.'/vendor/disposable-guard/de/validation.php', 'Wegwerf-Adressen sind nicht erlaubt.');
        $this->writeLang($lang.'/es/validation.php', 'No se permiten correos desechables en :attribute.');

        $app->useLangPath($lang);
    }

    protected function writeLang(string $path, string $line): void
    {
        mkdir(dirname($path), 0755, true);
        file_put_contents($path, "<?php\n\nreturn ['not_disposable' => ".var_export($line, true)."];\n");
    }

    public static function ruleForms(): array
    {
        return [
            'rule object' => [fn () => new NotDisposable],
            'string rule' => [fn () => 'not_disposable'],
        ];
    }

    protected function messageIn(string $locale, \Closure $rule): string
    {
        $this->app->make(DomainStore::class)->replace(['mailinator.com']);
        $this->app->setLocale($locale);

        return Validator::make(['email' => 'a@mailinator.com'], ['email' => [$rule()]])->errors()->first('email');
    }

    #[DataProvider('ruleForms')]
    public function test_a_shipped_language_can_be_overridden_in_lang_vendor(\Closure $rule): void
    {
        $this->assertSame('Remplacé par le projet.', $this->messageIn('fr', $rule));
    }

    #[DataProvider('ruleForms')]
    public function test_a_new_language_can_be_added_in_lang_vendor(\Closure $rule): void
    {
        $this->assertSame('Wegwerf-Adressen sind nicht erlaubt.', $this->messageIn('de', $rule));
    }

    #[DataProvider('ruleForms')]
    public function test_a_new_language_can_be_added_in_the_apps_own_validation_file(\Closure $rule): void
    {
        $this->assertSame('No se permiten correos desechables en email.', $this->messageIn('es', $rule));
    }

    #[DataProvider('ruleForms')]
    public function test_languages_that_were_not_overridden_still_come_from_the_package(\Closure $rule): void
    {
        $this->assertSame(
            'This email address is not allowed. Please use a valid, non-disposable email.',
            $this->messageIn('en', $rule)
        );
        $this->assertStringContainsString('البريد الإلكتروني', $this->messageIn('ar', $rule));
    }
}
