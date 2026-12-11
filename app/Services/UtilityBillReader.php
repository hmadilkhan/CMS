<?php

namespace App\Services;

use Anthropic\Client;
use Carbon\CarbonImmutable;

/**
 * Reads a residential electricity bill (PDF) with Claude for the public Solar
 * Quote page, and turns what it read into the yearly usage the quote is sized
 * from. See docs/solar-quote.md, "Upload your bill".
 *
 * read() is the paid API call. summarize() is plain arithmetic on its result,
 * kept apart so it can be tested without the API.
 */
class UtilityBillReader
{
    public const PROMPT = <<<'TXT'
You read a US residential electricity bill (PDF) for a solar installer, who sizes a solar system from it.
Return only what the bill shows; use null when a value is not on the bill. Never guess.

- is_utility_bill: false when the document is not an electricity bill (then leave the rest null/empty).
- utility: the utility company. rate_plan: the rate schedule exactly as printed (e.g. "DOMESTIC", "TOU-D-4-9PM", "E-TOU-C").
- is_tou: true when the rate is time-of-use. has_solar_nem: true when the bill shows net metering / NEM / NBT / solar generation.
- cca_name: a Community Choice Aggregator that supplies generation (e.g. Clean Power Alliance, Orange County Power Authority), else null.
- service_city / service_zip: of the service address (not the mailing address).
- billing_start / billing_end: YYYY-MM-DD. billing_days: days in the period.
- total_kwh: electricity used in this billing period (net kWh if net metered).
- imported_kwh / exported_kwh: for a net-metered bill, the kWh delivered from the grid and the kWh sent to the grid this period, when shown.
- current_charges: this period's new electricity charges (delivery + generation, including a CCA's generation charges if billed on this bill), NOT including a previous balance.
- amount_due: the total amount due printed on the bill.
- baseline_kwh: the baseline allowance in kWh, if shown.
- history: the past-usage history the bill shows (usually a bar chart of 12-13 months).
  history_unit says whether the values are kWh per day (daily average) or kWh per month.
  history_source: "table" if the numbers are printed, "chart" if you read them from bar heights.
  When reading bars, use the axis tick values to estimate each bar's height carefully. month = the month the bar is labelled with, as YYYY-MM.
  Skip months marked as no data. Include the current month.
- If the PDF holds more than one bill, use the most recent one and say so in notes.
- notes: anything that makes the figures less reliable (scanned/blurry, several meters, net metering, missing pages, one-time credits), else "".
TXT;

    public function enabled(): bool
    {
        return (bool) config('solar_quote.bill.enabled') && filled(config('services.anthropic.api_key'));
    }

    /**
     * What Claude read from the PDF.
     *
     * @return array{data: array, model: string, input_tokens: int, output_tokens: int}
     *
     * @throws \RuntimeException when the bill could not be read
     */
    public function read(string $pdf): array
    {
        $client = new Client(
            apiKey: (string) config('services.anthropic.api_key'),
            requestOptions: ['timeout' => (float) config('solar_quote.bill.timeout', 150), 'maxRetries' => 2],
        );

        $message = $client->beta->messages->create(
            maxTokens: 16000,
            messages: [[
                'role' => 'user',
                'content' => [
                    ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($pdf)]],
                    ['type' => 'text', 'text' => self::PROMPT],
                ],
            ]],
            model: (string) config('solar_quote.bill.model', 'claude-opus-5-5'),
            outputConfig: [
                'effort' => (string) config('solar_quote.bill.effort', 'high'),
                'format' => ['type' => 'json_schema', 'schema' => self::schema()],
            ],
            // If a safety classifier declines, the API retries on a fallback model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        if ($message->stopReason !== 'end_turn') {
            throw new \RuntimeException('Bill not read: stop reason '.($message->stopReason ?? 'none'));
        }

        $text = collect($message->content)->filter(fn ($block) => ($block->type ?? null) === 'text')->map(fn ($block) => $block->text)->implode('');
        $data = json_decode($text, true);

        if (! is_array($data)) {
            throw new \RuntimeException('Bill not read: the answer was not JSON');
        }

        return [
            'data' => $data,
            'model' => $message->model,
            'input_tokens' => $message->usage->inputTokens,
            'output_tokens' => $message->usage->outputTokens,
        ];
    }

    /**
     * The yearly usage and rate a quote can be sized from.
     *
     * Basis, best first: 12 months of history (summed); 3-11 months (their
     * average x 12); one billing period (kWh per day x 365). A net-metered
     * bill shows what the home took from the grid after its own solar, not
     * what it uses, so it is not used to size a system.
     *
     * @param  array  $utilities  [{id, name, rate}] as SolarQuoteService::utilities()
     */
    public static function summarize(array $data, array $utilities): array
    {
        $utility = self::matchUtility($data['utility'] ?? null, $utilities);
        $summary = [
            'usable' => false,
            'utility_name' => $data['utility'] ?? null,
            'utility_company_id' => $utility['id'] ?? null,
            'rate_plan' => $data['rate_plan'] ?? null,
            'billing_end' => $data['billing_end'] ?? null,
            'has_solar' => (bool) ($data['has_solar_nem'] ?? false),
            'months' => [],
            'basis' => null,
            'message' => null,
        ];

        if (($data['is_utility_bill'] ?? true) === false) {
            return ['message' => 'That file does not look like an electric bill. Upload your latest electric bill as a PDF, or enter your monthly bill below.'] + $summary;
        }

        if ($summary['has_solar']) {
            return ['message' => 'Your bill shows solar panels already on your home, so it does not show everything your home uses. Enter your average monthly bill before solar below, and our team will size the system with you.'] + $summary;
        }

        $months = self::monthlyKwh($data);
        $summary['months'] = $months;
        $count = count($months);
        $totalKwh = (float) ($data['total_kwh'] ?? 0);
        $days = (int) ($data['billing_days'] ?? 0);

        if ($count >= 12) {
            $annual = array_sum(array_column($months, 'kwh'));
            $summary['basis'] = 'history_12';
        } elseif ($count >= 3) {
            $annual = array_sum(array_column($months, 'kwh')) / $count * 12;
            $summary['basis'] = 'history_partial';
        } elseif ($totalKwh > 0 && $days >= 20) {
            $annual = $totalKwh / $days * 365;
            $summary['basis'] = 'one_period';
        } else {
            return ['message' => 'We could not find your electricity use on that bill. Enter your average monthly bill below instead.'] + $summary;
        }

        $charges = (float) ($data['current_charges'] ?? 0);
        $billRate = $totalKwh > 0 && $charges > 0 ? $charges / $totalKwh : null;
        $useBillRate = $billRate !== null
            && $billRate >= (float) config('solar_quote.bill.rate_min', 0.10)
            && $billRate <= (float) config('solar_quote.bill.rate_max', 0.80);
        $rate = $useBillRate ? $billRate : ($utility['rate'] ?? (float) config('solar_quote.tariff.default_rate', 0.33));

        return [
            'usable' => true,
            'annual_kwh' => (int) round($annual),
            'monthly_kwh' => (int) round($annual / 12),
            'rate' => round($rate, 3),
            'rate_source' => $useBillRate ? 'bill' : 'utility',
            'monthly_bill' => (int) round($annual * $rate / 12),
        ] + $summary;
    }

    /**
     * The bill's history as kWh per calendar month, oldest first, last 12.
     *
     * @return array<int, array{month: string, kwh: int}>
     */
    public static function monthlyKwh(array $data): array
    {
        $perDay = ($data['history_unit'] ?? null) === 'kwh_per_day';
        $months = [];

        foreach ($data['history'] ?? [] as $point) {
            $month = (string) ($point['month'] ?? '');
            $value = (float) ($point['value'] ?? 0);

            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $value <= 0) {
                continue;
            }

            $kwh = $perDay ? $value * CarbonImmutable::createFromFormat('!Y-m', $month)->daysInMonth : $value;
            $months[$month] = ['month' => $month, 'kwh' => (int) round($kwh)];
        }

        ksort($months);

        return array_values(array_slice($months, -12));
    }

    /** The utility_companies row a bill's utility name refers to, if any. */
    public static function matchUtility(?string $name, array $utilities): ?array
    {
        if (! filled($name)) {
            return null;
        }

        $normal = fn (string $value) => trim(preg_replace('/[^a-z0-9]+/', ' ', str_replace('&', ' and ', mb_strtolower($value))));
        $wanted = [$normal($name)];

        foreach (config('solar_quote.bill.utility_aliases', []) as $alias => $fragment) {
            if (preg_match('/(^|[^a-z0-9&])'.preg_quote(mb_strtolower($alias), '/').'([^a-z0-9&]|$)/', mb_strtolower($name))) {
                $wanted[] = $normal($fragment);
            }
        }

        foreach ($utilities as $utility) {
            $candidate = $normal((string) $utility['name']);

            foreach ($wanted as $text) {
                if ($text !== '' && (str_contains($candidate, $text) || str_contains($text, $candidate))) {
                    return $utility;
                }
            }
        }

        return null;
    }

    public static function schema(): array
    {
        $num = ['anyOf' => [['type' => 'number'], ['type' => 'null']]];
        $str = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        $bool = ['anyOf' => [['type' => 'boolean'], ['type' => 'null']]];
        $properties = [
            'is_utility_bill' => ['type' => 'boolean'],
            'utility' => $str,
            'rate_plan' => $str,
            'is_tou' => $bool,
            'has_solar_nem' => $bool,
            'cca_name' => $str,
            'service_city' => $str,
            'service_zip' => $str,
            'billing_start' => $str,
            'billing_end' => $str,
            'billing_days' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]],
            'total_kwh' => $num,
            'imported_kwh' => $num,
            'exported_kwh' => $num,
            'current_charges' => $num,
            'amount_due' => $num,
            'baseline_kwh' => $num,
            'history_unit' => ['type' => 'string', 'enum' => ['kwh_per_day', 'kwh_per_month', 'none']],
            'history_source' => ['type' => 'string', 'enum' => ['table', 'chart', 'none']],
            'history' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => ['month' => ['type' => 'string'], 'value' => ['type' => 'number']],
                'required' => ['month', 'value'],
            ]],
            'notes' => ['type' => 'string'],
        ];

        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => array_keys($properties)];
    }
}
