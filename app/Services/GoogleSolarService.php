<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google's Solar API (buildingInsights:findClosest) and Geocoding, for the
 * public Solar Quote tool.
 *
 * Every Solar API call is billed, so results are cached per location (a miss -
 * "no building here" - is cached for a day too) and the browser never calls
 * Google with the server key: it asks Laravel, which keeps only what the tool
 * draws and prices with.
 */
class GoogleSolarService
{
    private const ENDPOINT = 'https://solar.googleapis.com/v1/buildingInsights:findClosest';

    private const GEOCODE = 'https://maps.googleapis.com/maps/api/geocode/json';

    /**
     * The trimmed building insights for the house closest to a point, or
     * ['found' => false, 'reason' => ...] when Google has none.
     */
    public function buildingInsights(float $lat, float $lng): array
    {
        // v2: panels in Google's order (entries before were re-sorted by kWh).
        $key = sprintf('solar_quote:bi2:%.5f,%.5f', $lat, $lng);

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        $result = $this->fetch($lat, $lng);

        // A network/quota failure is not cached, so the next visitor retries.
        if (($result['reason'] ?? null) !== 'error') {
            $ttl = $result['found']
                ? now()->addDays(max(1, (int) config('solar_quote.google.cache_days', 30)))
                : now()->addDay();
            Cache::put($key, $result, $ttl);
        }

        return $result;
    }

    /** A US street address as {lat, lng, address, city, state, zip}, or null. */
    public function geocode(string $address): ?array
    {
        $apiKey = config('solar_quote.google.server_key');

        if (! $apiKey) {
            return null;
        }

        try {
            $response = Http::timeout((int) config('solar_quote.google.timeout', 15))->get(self::GEOCODE, [
                'address' => $address,
                'components' => 'country:US',
                'key' => $apiKey,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Solar quote geocode failed: '.$e->getMessage());

            return null;
        }

        $first = $response->json('results.0');

        if (! $response->successful() || ! $first) {
            return null;
        }

        return [
            'lat' => (float) data_get($first, 'geometry.location.lat'),
            'lng' => (float) data_get($first, 'geometry.location.lng'),
            'address' => (string) ($first['formatted_address'] ?? $address),
        ] + self::addressParts($first['address_components'] ?? []);
    }

    /** city / state / zip out of Google address_components (Geocoding or Places). */
    public static function addressParts(array $components): array
    {
        $parts = ['city' => null, 'state' => null, 'zip' => null];

        foreach ($components as $component) {
            $types = $component['types'] ?? [];

            if (in_array('locality', $types, true) || (! $parts['city'] && in_array('sublocality', $types, true))) {
                $parts['city'] = $component['long_name'] ?? null;
            } elseif (in_array('administrative_area_level_1', $types, true)) {
                $parts['state'] = $component['short_name'] ?? null;
            } elseif (in_array('postal_code', $types, true)) {
                $parts['zip'] = $component['long_name'] ?? null;
            }
        }

        return $parts;
    }

    private function fetch(float $lat, float $lng): array
    {
        $apiKey = config('solar_quote.google.server_key');

        if (! $apiKey) {
            return ['found' => false, 'reason' => 'no_key'];
        }

        try {
            $response = Http::timeout((int) config('solar_quote.google.timeout', 15))->get(self::ENDPOINT, [
                'location.latitude' => round($lat, 6),
                'location.longitude' => round($lng, 6),
                'requiredQuality' => strtoupper((string) config('solar_quote.google.required_quality', 'MEDIUM')),
                'key' => $apiKey,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Solar API request failed: '.$e->getMessage());

            return ['found' => false, 'reason' => 'error'];
        }

        if ($response->status() === 404) {
            return ['found' => false, 'reason' => 'not_found'];
        }

        if (! $response->successful()) {
            Log::warning('Solar API returned '.$response->status().': '.mb_substr($response->body(), 0, 300));

            return ['found' => false, 'reason' => 'error'];
        }

        return $this->trim($response->json() ?? []);
    }

    /** Keep only what the tool needs; Google's payload is large. */
    private function trim(array $data): array
    {
        $potential = $data['solarPotential'] ?? [];
        $maxPanels = (int) ($potential['maxArrayPanelsCount'] ?? 0);

        if ($maxPanels < 1) {
            return ['found' => false, 'reason' => 'no_roof'];
        }

        $segments = [];
        foreach ($potential['roofSegmentStats'] ?? [] as $segment) {
            $segments[] = [
                'pitch' => round((float) ($segment['pitchDegrees'] ?? 0), 1),
                'azimuth' => round((float) ($segment['azimuthDegrees'] ?? 0), 1),
                'area_m2' => round((float) data_get($segment, 'stats.areaMeters2', 0), 1),
            ];
        }

        $panels = [];
        foreach (array_slice($potential['solarPanels'] ?? [], 0, (int) config('solar_quote.google.max_panels_kept', 200)) as $panel) {
            $panels[] = [
                'lat' => (float) data_get($panel, 'center.latitude'),
                'lng' => (float) data_get($panel, 'center.longitude'),
                'portrait' => ($panel['orientation'] ?? 'LANDSCAPE') === 'PORTRAIT',
                'kwh' => round((float) ($panel['yearlyEnergyDcKwh'] ?? 0), 2),
                'segment' => (int) ($panel['segmentIndex'] ?? 0),
            ];
        }

        // Kept in Google's order: its N-panel layout (solarPanelConfigs) is the
        // first N of this list. Re-sorting by kWh broke that layout.

        $date = $data['imageryDate'] ?? null;

        return [
            'found' => true,
            'center' => [
                'lat' => (float) data_get($data, 'center.latitude'),
                'lng' => (float) data_get($data, 'center.longitude'),
            ],
            'imagery_quality' => $data['imageryQuality'] ?? null,
            'imagery_date' => $date ? sprintf('%04d-%02d', $date['year'] ?? 0, $date['month'] ?? 1) : null,
            'max_panels' => min($maxPanels, count($panels) ?: $maxPanels),
            'max_array_area_m2' => round((float) ($potential['maxArrayAreaMeters2'] ?? 0), 1),
            'roof_area_m2' => round((float) data_get($potential, 'wholeRoofStats.areaMeters2', 0), 1),
            'max_sunshine_hours' => round((float) ($potential['maxSunshineHoursPerYear'] ?? 0)),
            'carbon_kg_per_mwh' => round((float) ($potential['carbonOffsetFactorKgPerMwh'] ?? 0), 1),
            'panel' => [
                'watts' => (float) ($potential['panelCapacityWatts'] ?? 400),
                'height_m' => (float) ($potential['panelHeightMeters'] ?? 1.879),
                'width_m' => (float) ($potential['panelWidthMeters'] ?? 1.045),
            ],
            'segments' => $segments,
            'panels' => $panels,
        ];
    }
}
