<?php

namespace Tests\Feature\Settings;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The server adds the `dark` class to <html> from the appearance cookie, so
 * the first paint of a page is already in the chosen theme (QA S-13).
 */
class AppearanceThemeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->completeInstanceSetup();
    }

    public function test_the_dark_cookie_renders_the_dark_class_on_the_html_element(): void
    {
        $response = $this->withUnencryptedCookie('appearance', 'dark')->get(route('login'));

        $response->assertOk();
        $this->assertMatchesRegularExpression('/<html[^>]*class="dark"/', $response->getContent());
        $response->assertSee("const appearance = 'dark';", false);
    }

    public function test_the_light_cookie_renders_no_dark_class(): void
    {
        $response = $this->withUnencryptedCookie('appearance', 'light')->get(route('login'));

        $response->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="dark"/', $response->getContent());
        $response->assertSee("const appearance = 'light';", false);
    }

    public function test_no_cookie_follows_the_system_setting(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="dark"/', $response->getContent());
        $response->assertSee("const appearance = 'system';", false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownCookieValues(): array
    {
        return [
            'script' => ["';alert(1);//"],
            'html' => ['"><script>alert(1)</script>'],
            'other word' => ['blue'],
        ];
    }

    #[DataProvider('unknownCookieValues')]
    public function test_an_unknown_cookie_value_falls_back_to_system(string $value): void
    {
        $response = $this->withUnencryptedCookie('appearance', $value)->get(route('login'));

        $response->assertOk();
        $response->assertSee("const appearance = 'system';", false);
        $response->assertDontSee('alert(1)', false);
    }
}
