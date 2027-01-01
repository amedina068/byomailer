<?php

namespace Tests\Feature;

use App\Models\EmailCredential;
use App\Models\EmailIdentity;
use App\Models\User;
use App\Services\SesConfigurationSetService;
use App\Services\SsrfGuard;
use App\Services\TrackingDomainVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A tracking domain with a CNAME record that goes to SES through the proxy of
 * Cloudflare. The Caddy proxy does not take part.
 */
class DirectTrackingDomainTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'track.example.com';

    private User $user;

    private EmailIdentity $identity;

    private MockInterface $ses;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.tracking_proxy.ip' => null]);

        $this->user = User::factory()->create();
        EmailCredential::factory()->for($this->user)->create(['region' => 'eu-west-1']);
        $this->identity = EmailIdentity::factory()->for($this->user)->withConfigurationSet()->create([
            'region' => 'eu-west-1',
            'custom_tracking_domain' => self::DOMAIN,
            'custom_tracking_domain_verified_at' => null,
        ]);

        $this->ses = Mockery::mock(SesConfigurationSetService::class);
        $this->app->instance(SesConfigurationSetService::class, $this->ses);

        $guard = new SsrfGuard;
        $guard->setDnsResolver(fn (): string => '203.0.114.20');
        $this->app->instance(SsrfGuard::class, $guard);

        $this->fakeDns([]);
    }

    public function test_a_domain_that_reaches_ses_is_activated_with_no_proxy(): void
    {
        $this->fakeSesAnswer('eu-west-1');
        $this->ses->shouldReceive('putTrackingOptions')
            ->once()
            ->with($this->identity->configuration_set_name, self::DOMAIN, Mockery::any(), Mockery::any(), 'eu-west-1', null)
            ->andReturn(['success' => true]);

        $this->check()->assertOk()->assertJson(['verified' => true]);

        $this->assertNotNull($this->identity->refresh()->custom_tracking_domain_verified_at);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/healthz'));
        $this->assertNull(Cache::get(TrackingDomainVerifier::tlsAllowCacheKey(self::DOMAIN)));
    }

    public function test_the_direct_record_also_works_when_a_proxy_is_configured(): void
    {
        config(['services.tracking_proxy.ip' => '203.0.113.10']);
        $this->fakeDns([DNS_A => [['ip' => '203.0.114.20']]]);
        $this->fakeSesAnswer('eu-west-1');
        $this->ses->shouldReceive('putTrackingOptions')->once()->andReturn(['success' => true]);

        $this->check()->assertOk()->assertJson(['verified' => true]);
    }

    public function test_a_domain_that_does_not_reach_ses_waits(): void
    {
        Http::fake(['*' => Http::response('Not found', 404)]);
        $this->ses->shouldNotReceive('putTrackingOptions');

        $response = $this->check()->assertOk()->assertJson(['verified' => false]);

        $response->assertJsonMissingPath('error');
        $this->assertNull($this->identity->refresh()->custom_tracking_domain_verified_at);
    }

    public function test_a_record_for_another_region_gives_the_correct_value(): void
    {
        $this->fakeSesAnswer('us-east-1');
        $this->ses->shouldNotReceive('putTrackingOptions');

        $error = $this->check()->assertUnprocessable()->json('error');

        $this->assertStringContainsString('us-east-1', $error);
        $this->assertStringContainsString('r.eu-west-1.awstrack.me', $error);
    }

    public function test_a_record_that_skips_cloudflare_explains_the_certificate(): void
    {
        $this->fakeDns([DNS_CNAME => [['target' => 'r.eu-west-1.awstrack.me']]]);
        Http::fake(fn () => Http::failedConnection('no alternative certificate subject name matches'));
        $this->ses->shouldNotReceive('putTrackingOptions');

        $error = $this->check()->assertUnprocessable()->json('error');

        $this->assertStringContainsString('orange cloud', $error);
    }

    public function test_a_firewall_that_blocks_the_domain_gives_an_error(): void
    {
        Http::fake(['*' => Http::response('Just a moment...', 403, ['cf-mitigated' => 'challenge'])]);
        $this->ses->shouldNotReceive('putTrackingOptions');

        $error = $this->check()->assertUnprocessable()->json('error');

        $this->assertStringContainsString('firewall', $error);
    }

    public function test_a_live_direct_domain_is_active_again_after_a_second_save(): void
    {
        $this->identity->update(['custom_tracking_domain_verified_at' => now()]);
        $this->fakeSesAnswer('eu-west-1');
        $this->ses->shouldReceive('putTrackingOptions')->once()->andReturn(['success' => true]);

        $this->actingAs($this->user)->putJson(
            route('identities.update-custom-tracking-domain', $this->identity),
            ['enabled' => true, 'custom_tracking_domain' => self::DOMAIN],
        )->assertOk();

        $this->check()->assertOk()->assertJson(['verified' => true]);
    }

    public function test_a_domain_that_changes_during_the_check_is_not_activated(): void
    {
        Http::fake(function () {
            EmailIdentity::query()->withoutGlobalScopes()->whereKey($this->identity->id)
                ->update(['custom_tracking_domain' => 'other.example.com']);

            return Http::response('', 200, ['x-amz-ses-region' => 'eu-west-1']);
        });
        $this->ses->shouldNotReceive('putTrackingOptions');

        $this->check()->assertOk()->assertJson(['verified' => false]);

        $this->assertNull($this->identity->refresh()->custom_tracking_domain_verified_at);
    }

    public function test_the_identity_page_gets_the_cname_value_of_the_region(): void
    {
        $this->actingAs($this->user)
            ->get(route('identities.show', $this->identity))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('identity.custom_tracking_cname_target', 'r.eu-west-1.awstrack.me')
                ->where('identity.custom_tracking_a_record_ip', null));
    }

    private function check(): TestResponse
    {
        return $this->actingAs($this->user)->post(route('identities.check-custom-tracking-domain', $this->identity));
    }

    private function fakeSesAnswer(string $region): void
    {
        Http::fake(['https://'.self::DOMAIN.'/favicon.ico*' => Http::response('', 200, ['x-amz-ses-region' => $region])]);
    }

    /**
     * @param  array<int, array<int, array<string, string>>>  $records
     */
    private function fakeDns(array $records): void
    {
        $verifier = $this->app->make(TrackingDomainVerifier::class);
        $verifier->setDnsResolver(fn (string $domain, int $type): array => $records[$type] ?? []);
        $this->app->instance(TrackingDomainVerifier::class, $verifier);
    }
}
