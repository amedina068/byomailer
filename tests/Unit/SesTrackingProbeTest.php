<?php

namespace Tests\Unit;

use App\Services\SesTrackingProbe;
use App\Services\SsrfGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SesTrackingProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resolveDomainTo('203.0.114.20');
    }

    public function test_it_reads_the_region_that_ses_sends(): void
    {
        Http::fake(['https://track.example.com/favicon.ico*' => Http::response('', 200, ['x-amz-ses-region' => 'eu-west-1'])]);

        $this->assertSame(
            ['status' => 200, 'region' => 'eu-west-1'],
            app(SesTrackingProbe::class)->probe('track.example.com'),
        );
    }

    public function test_each_request_has_a_new_url_so_a_cache_cannot_answer(): void
    {
        Http::fake(['*' => Http::response('', 200, ['x-amz-ses-region' => 'eu-west-1'])]);

        app(SesTrackingProbe::class)->probe('track.example.com');
        app(SesTrackingProbe::class)->probe('track.example.com');

        $urls = Http::recorded()->map(fn (array $pair): string => $pair[0]->url());

        $this->assertCount(2, $urls->unique());
    }

    public function test_a_server_that_is_not_ses_has_no_region(): void
    {
        Http::fake(['*' => Http::response('icon', 200)]);

        $this->assertSame(
            ['status' => 200, 'region' => null],
            app(SesTrackingProbe::class)->probe('track.example.com'),
        );
    }

    public function test_a_domain_that_does_not_answer_has_no_status(): void
    {
        Http::fake(function (Request $request): never {
            throw new ConnectionException('no alternative certificate subject name matches');
        });

        $this->assertSame(
            ['status' => null, 'region' => null],
            app(SesTrackingProbe::class)->probe('track.example.com'),
        );
    }

    public function test_it_sends_no_request_to_an_internal_address(): void
    {
        $this->resolveDomainTo('169.254.169.254');
        Http::fake();

        $this->assertSame(
            ['status' => null, 'region' => null],
            app(SesTrackingProbe::class)->probe('track.example.com'),
        );
        Http::assertNothingSent();
    }

    private function resolveDomainTo(string $ip): void
    {
        $guard = new SsrfGuard;
        $guard->setDnsResolver(fn (): string => $ip);
        $this->app->instance(SsrfGuard::class, $guard);
    }
}
