<?php

namespace App\Services;

use App\Exceptions\AwsCredentialsException;
use App\Models\EmailIdentity;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TrackingDomainVerifier
{
    public const TLS_ALLOW_CACHE_TTL_SECONDS = 600;

    public const WARM_HTTP_TIMEOUT_SECONDS = 35;

    private ?Closure $dnsResolver = null;

    public function __construct(
        private SesConfigurationSetService $configService,
        private SesCredentials $credentials,
        private SesTrackingProbe $probe,
        private SsrfGuard $ssrfGuard,
    ) {}

    public static function tlsAllowCacheKey(string $domain): string
    {
        return 'tracking-domain-tls-allow:'.strtolower($domain);
    }

    /**
     * Set a custom DNS resolver for testing.
     *
     * @param  Closure(string, int): (array<int, array<string, mixed>>|false)  $resolver
     */
    public function setDnsResolver(Closure $resolver): void
    {
        $this->dnsResolver = $resolver;
    }

    /**
     * A tracking domain has one of two records: an A record with the IP address
     * of the Caddy proxy, or a CNAME record that reaches SES through a CDN.
     *
     * @return array{verified: bool, error?: string}
     */
    public function verify(EmailIdentity $identity): array
    {
        $credential = $identity->user->sesCredential;

        if (! $credential) {
            return ['verified' => false, 'error' => 'No SES credentials found.'];
        }

        $domain = (string) $identity->custom_tracking_domain;

        if ($domain === '') {
            return ['verified' => false, 'error' => 'No tracking domain configured.'];
        }

        $usesProxy = $this->pointsAtProxy($domain);

        if (! $usesProxy) {
            $direct = $this->checkDirect($domain, $credential->region);

            if (! $direct['verified']) {
                return $direct;
            }
        }

        if ($identity->custom_tracking_domain_verified_at) {
            return ['verified' => true];
        }

        return Cache::lock("tracking-domain-activate:{$identity->id}", 30)->get(
            fn () => $this->activate($identity->fresh(), $domain, $usesProxy)
        ) ?: ['verified' => false, 'error' => 'Could not acquire lock. Another verification may be in progress.'];
    }

    private function pointsAtProxy(string $domain): bool
    {
        $proxyIp = config('services.tracking_proxy.ip');

        if (! $proxyIp) {
            return false;
        }

        return in_array($proxyIp, array_column($this->resolveDns($domain, DNS_A) ?: [], 'ip'), true);
    }

    /**
     * The domain must reach SES over HTTPS in the region of the credential.
     * A result with no error means that the domain waits for its DNS record.
     *
     * @return array{verified: bool, error?: string}
     */
    private function checkDirect(string $domain, string $region): array
    {
        $answer = $this->probe->probe($domain);

        if ($answer['region'] === $region) {
            return ['verified' => true];
        }

        if ($answer['region'] !== null) {
            return [
                'verified' => false,
                'error' => "The domain reaches SES in {$answer['region']}, but your AWS region is {$region}. Change the value of the CNAME record to ".SesTrackingProbe::hostFor($region).'.',
            ];
        }

        if ($answer['status'] === 403) {
            return [
                'verified' => false,
                'error' => 'A firewall blocks the domain. In your CDN, add a rule that skips the firewall for this domain. Then try again.',
            ];
        }

        if ($answer['status'] === null && $this->skipsCdn($domain)) {
            return [
                'verified' => false,
                'error' => 'The record points straight at AWS, and AWS has no HTTPS certificate for your domain. In Cloudflare, turn on the proxy (orange cloud) for the record. Then try again.',
            ];
        }

        return ['verified' => false];
    }

    /**
     * A CDN that serves the domain hides the CNAME record behind its own IP
     * addresses. A visible record to SES means that no CDN serves the domain.
     */
    private function skipsCdn(string $domain): bool
    {
        $targets = array_column($this->resolveDns($domain, DNS_CNAME) ?: [], 'target');

        return Str::endsWith(strtolower(rtrim($targets[0] ?? '', '.')), '.awstrack.me');
    }

    /**
     * Activate the custom tracking domain on SES and mark it as verified.
     *
     * @return array{verified: bool, error?: string}
     */
    private function activate(EmailIdentity $identity, string $domain, bool $usesProxy): array
    {
        if ($identity->custom_tracking_domain !== $domain) {
            return ['verified' => false];
        }

        if ($identity->custom_tracking_domain_verified_at) {
            return ['verified' => true];
        }

        if (! $identity->configuration_set_name) {
            return [
                'verified' => false,
                'error' => 'No configuration set found.',
            ];
        }

        $credential = $identity->user->sesCredential;

        if (! $credential) {
            return ['verified' => false, 'error' => 'No SES credentials found.'];
        }

        if ($usesProxy) {
            $warm = $this->warmTls($domain);

            if (! $warm['ok']) {
                return ['verified' => false, 'error' => $warm['error']];
            }
        }

        try {
            $aws = $this->credentials->for($credential);
        } catch (AwsCredentialsException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        $result = $this->configService->putTrackingOptions(
            $identity->configuration_set_name,
            $domain,
            $aws->getAccessKeyId(),
            $aws->getSecretKey(),
            $credential->region,
            $aws->getSecurityToken()
        );

        if (! $result['success']) {
            Cache::forget(self::tlsAllowCacheKey($domain));

            return [
                'verified' => false,
                'error' => $result['error'],
            ];
        }

        $identity->update(['custom_tracking_domain_verified_at' => now()]);

        return ['verified' => true];
    }

    /**
     * Caddy must serve /healthz locally (no proxy to AWS) — otherwise
     * a 200 from awstrack.me's catch-all would falsely confirm cert issuance.
     *
     * @return array{ok: bool, error?: string}
     */
    private function warmTls(string $domain): array
    {
        $cacheKey = self::tlsAllowCacheKey($domain);
        $url = "https://{$domain}/healthz";
        Cache::put($cacheKey, true, self::TLS_ALLOW_CACHE_TTL_SECONDS);

        try {
            $response = Http::timeout(self::WARM_HTTP_TIMEOUT_SECONDS)
                ->connectTimeout(10)
                ->withoutRedirecting()
                ->withOptions(['curl' => $this->ssrfGuard->pinnedCurlOptions($url)])
                ->withHeaders(['User-Agent' => 'BYOMailer-TLS-Warmer/1.0'])
                ->get($url);
        } catch (Throwable $e) {
            Cache::forget($cacheKey);

            Log::warning('Tracking domain TLS warm exception', [
                'domain' => $domain,
                'exception' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error' => 'Could not reach tracking domain over HTTPS. Check that DNS has propagated and try again in a minute.',
            ];
        }

        if (! $response->successful()) {
            Cache::forget($cacheKey);

            Log::warning('Tracking domain TLS warm non-2xx', [
                'domain' => $domain,
                'status' => $response->status(),
            ]);

            return [
                'ok' => false,
                'error' => 'Tracking domain HTTPS check failed (status '.$response->status().'). Retry in a minute; certificate issuance can take a moment.',
            ];
        }

        return ['ok' => true];
    }

    /**
     * @return array<int, array<string, mixed>>|false
     */
    private function resolveDns(string $hostname, int $type): array|false
    {
        if ($this->dnsResolver) {
            return ($this->dnsResolver)($hostname, $type);
        }

        return dns_get_record($hostname, $type);
    }
}
