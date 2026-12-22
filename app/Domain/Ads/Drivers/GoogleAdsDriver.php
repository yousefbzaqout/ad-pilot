<?php

namespace App\Domain\Ads\Drivers;

use App\Domain\Ads\Contracts\AdPlatformDriverInterface;
use App\Domain\Ads\Exceptions\AdPlatformException;
use App\Domain\Ads\Exceptions\DriverExecutionException;
use App\Domain\Social\Models\ConnectedAccount;
use Illuminate\Support\Facades\Http;

class GoogleAdsDriver implements AdPlatformDriverInterface
{
    public function fetchCampaigns(ConnectedAccount $account): array
    {
        $this->assertAccountReady($account);

        if ($this->isSandbox()) {
            return [
                [
                    'id' => 'g_camp_101',
                    'name' => 'Search - Core Product Launch',
                    'status' => 'ACTIVE',
                    'budget' => 500.00,
                    'currency' => 'USD',
                ],
            ];
        }

        $this->assertLiveConfigured();

        $customerId = $account->platform_account_id;

        $response = Http::timeout(30)
            ->retry(2, 500, throw: false)
            ->withToken($account->access_token)
            ->withHeaders([
                'developer-token' => config('services.google_ads.developer_token'),
                'Content-Type' => 'application/json',
            ])
            ->post("https://googleads.googleapis.com/v26/customers/{$customerId}/googleAds:searchStream", [
                'query' => 'SELECT campaign.id, campaign.name, campaign.status, campaign_budget.amount_micros FROM campaign',
            ]);

        if ($response->failed()) {
            throw new AdPlatformException(
                message: 'Google Ads API Error: '.$response->body(),
                platform: 'google_ads',
                statusCode: $response->status(),
                responseBody: $response->body(),
            );
        }

        return $response->json() ?? [];
    }

    public function fetchCampaignMetrics(
        ConnectedAccount $account,
        string $externalCampaignId,
        string $startDate,
        string $endDate
    ): array {
        $this->assertAccountReady($account);

        if ($this->isSandbox()) {
            return [
                'spend' => 120.50,
                'impressions' => 15400,
                'clicks' => 850,
                'conversions' => 42,
                'ctr' => 0.0551,
                'cpc' => 0.14,
                'roas' => 3.20,
            ];
        }

        $this->assertLiveConfigured();

        $customerId = $account->platform_account_id;
        $query = sprintf(
            "SELECT metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.ctr, metrics.average_cpc, metrics.conversions_value FROM campaign WHERE campaign.id = %s AND segments.date BETWEEN '%s' AND '%s'",
            preg_replace('/\D/', '', $externalCampaignId),
            $startDate,
            $endDate
        );

        $response = Http::timeout(30)
            ->retry(2, 500, throw: false)
            ->withToken($account->access_token)
            ->withHeaders([
                'developer-token' => config('services.google_ads.developer_token'),
                'Content-Type' => 'application/json',
            ])
            ->post("https://googleads.googleapis.com/v26/customers/{$customerId}/googleAds:searchStream", [
                'query' => $query,
            ]);

        if ($response->failed()) {
            throw new AdPlatformException(
                message: 'Google Ads metrics API Error: '.$response->body(),
                platform: 'google_ads',
                statusCode: $response->status(),
                responseBody: $response->body(),
            );
        }

        $rows = $response->json() ?? [];
        $first = is_array($rows[0]['results'][0]['metrics'] ?? null)
            ? $rows[0]['results'][0]['metrics']
            : ($rows[0]['metrics'] ?? []);

        $spendMicros = (float) ($first['costMicros'] ?? $first['cost_micros'] ?? 0);
        $spend = $spendMicros / 1_000_000;
        $impressions = (int) ($first['impressions'] ?? 0);
        $clicks = (int) ($first['clicks'] ?? 0);
        $conversions = (float) ($first['conversions'] ?? 0);
        $conversionValue = (float) ($first['conversionsValue'] ?? $first['conversions_value'] ?? 0);

        return [
            'spend' => round($spend, 2),
            'impressions' => $impressions,
            'clicks' => $clicks,
            'conversions' => (int) $conversions,
            'ctr' => (float) ($first['ctr'] ?? ($impressions > 0 ? $clicks / $impressions : 0)),
            'cpc' => round(((float) ($first['averageCpc'] ?? $first['average_cpc'] ?? 0)) / 1_000_000, 4),
            'roas' => $spend > 0 ? round($conversionValue / $spend, 4) : 0,
        ];
    }

    public function updateCampaignStatus(
        ConnectedAccount $account,
        string $externalCampaignId,
        string $status
    ): bool {
        $this->assertAccountReady($account);

        if ($this->isSandbox()) {
            return true;
        }

        $this->assertLiveConfigured();

        $customerId = $account->platform_account_id;
        $resourceName = "customers/{$customerId}/campaigns/".preg_replace('/\D/', '', $externalCampaignId);
        $googleStatus = strtoupper($status) === 'ACTIVE' ? 'ENABLED' : 'PAUSED';

        $response = Http::timeout(30)
            ->retry(2, 500, throw: false)
            ->withToken($account->access_token)
            ->withHeaders([
                'developer-token' => config('services.google_ads.developer_token'),
                'Content-Type' => 'application/json',
            ])
            ->post("https://googleads.googleapis.com/v26/customers/{$customerId}/campaigns:mutate", [
                'operations' => [[
                    'update' => [
                        'resourceName' => $resourceName,
                        'status' => $googleStatus,
                    ],
                    'updateMask' => 'status',
                ]],
            ]);

        if ($response->failed()) {
            throw new AdPlatformException(
                message: 'Google Ads status update failed: '.$response->body(),
                platform: 'google_ads',
                statusCode: $response->status(),
                responseBody: $response->body(),
            );
        }

        return true;
    }

    public function updateCampaignBudget(
        ConnectedAccount $account,
        string $externalCampaignId,
        float $newBudget
    ): bool {
        $this->assertAccountReady($account);

        if ($this->isSandbox()) {
            return true;
        }

        throw DriverExecutionException::liveNotConfigured('google_ads budget mutate (campaign_budget resource write required)');
    }

    private function isSandbox(): bool
    {
        return (bool) config('services.google_ads.sandbox_enabled', true);
    }

    private function assertLiveConfigured(): void
    {
        if (! config('services.google_ads.developer_token')) {
            throw DriverExecutionException::liveNotConfigured('google_ads');
        }
    }

    private function assertAccountReady(ConnectedAccount $account): void
    {
        if (! $account->access_token || $account->isExpired()) {
            throw new AdPlatformException(
                message: 'Google Ads Access Token is invalid or expired.',
                platform: 'google_ads',
            );
        }
    }
}
