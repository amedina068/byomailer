<?php

namespace App\Services;

use App\Exceptions\SsrfException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Asks a domain for /favicon.ico over HTTPS to find the SES tracking host
 * behind it. Only SES sends the region header, so another server cannot pass.
 */
class SesTrackingProbe
{
    private const REGION_HEADER = 'x-amz-ses-region';

    private const TIMEOUT_SECONDS = 10;

    public function __construct(private SsrfGuard $ssrfGuard) {}

    /**
     * The SES tracking host of a region. A CNAME record points at this host.
     */
    public static function hostFor(string $region): string
    {
        return "r.{$region}.awstrack.me";
    }

    /**
     * The status is null when the domain has no answer over HTTPS. A
     * certificate that is not valid for the domain also gives no answer.
     *
     * @return array{status: int|null, region: string|null}
     */
    public function probe(string $domain): array
    {
        // A CDN can keep /favicon.ico. The query makes sure that SES answers.
        $url = "https://{$domain}/favicon.ico?check=".Str::lower(Str::random(12));

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions(['curl' => $this->ssrfGuard->pinnedCurlOptions($url)])
                ->withUserAgent('BYOMailer-Tracking-Probe/1.0')
                ->get($url);
        } catch (ConnectionException|SsrfException $e) {
            Log::info('Tracking domain did not answer over HTTPS', [
                'domain' => $domain,
                'exception' => $e->getMessage(),
            ]);

            return ['status' => null, 'region' => null];
        }

        return [
            'status' => $response->status(),
            'region' => $response->header(self::REGION_HEADER) ?: null,
        ];
    }
}
