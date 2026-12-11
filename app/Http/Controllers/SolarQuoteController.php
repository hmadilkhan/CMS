<?php

namespace App\Http\Controllers;

use App\Models\SolarQuote;
use App\Models\SolarQuoteBill;
use App\Services\GoogleSolarService;
use App\Services\SolarQuoteService;
use App\Services\UtilityBillReader;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The public Solar Quote tool (no login) - see docs/solar-quote.md.
 *
 * The browser sends choices; every figure is computed by SolarQuoteService,
 * and a saved quote is recomputed here rather than taken from the request.
 */
class SolarQuoteController extends Controller
{
    public function __construct(
        private SolarQuoteService $quotes,
        private GoogleSolarService $google,
        private UtilityBillReader $bills,
    )
    {
    }

    public function index()
    {
        return view('solar-quote.app', [
            'brand' => config('solar_quote.brand'),
            'mapsKey' => config('solar_quote.google.maps_key'),
            'utilities' => $this->quotes->utilities(),
            'energy' => [
                'usable_roof_share' => (float) config('solar_quote.energy.usable_roof_share'),
                'panel_footprint_m2' => (float) config('solar_quote.energy.panel_footprint_m2'),
            ],
            'defaultRate' => (float) config('solar_quote.tariff.default_rate'),
            'billUpload' => $this->bills->enabled(),
            'billMaxKb' => (int) config('solar_quote.bill.max_kb', 10240),
        ]);
    }

    /** Typed address -> point, when the browser's autocomplete was not used. */
    public function geocode(Request $request): JsonResponse
    {
        $data = $request->validate(['address' => ['required', 'string', 'min:5', 'max:255']]);
        $place = $this->google->geocode($data['address']);

        return $place
            ? response()->json(['ok' => true] + $place)
            : response()->json(['ok' => false, 'message' => 'We could not find that address. Try adding the city and ZIP code.'], 404);
    }

    /** The roof Google measured: the panels to draw and how many fit. */
    public function roof(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $insights = $this->google->buildingInsights((float) $data['lat'], (float) $data['lng']);

        if (! ($insights['found'] ?? false)) {
            return response()->json(['ok' => false, 'reason' => $insights['reason'] ?? 'not_found']);
        }

        return response()->json([
            'ok' => true,
            'center' => $insights['center'],
            'max_panels' => $insights['max_panels'],
            'usable_area_sqft' => round($insights['max_array_area_m2'] * 10.7639),
            'roof_area_sqft' => round($insights['roof_area_m2'] * 10.7639),
            'sunshine_hours' => $insights['max_sunshine_hours'],
            'imagery_quality' => $insights['imagery_quality'],
            'imagery_date' => $insights['imagery_date'],
            'panel' => $insights['panel'],
            'segments' => array_map(fn ($s) => ['azimuth' => $s['azimuth'], 'pitch' => $s['pitch']], $insights['segments']),
            'panels' => array_map(fn ($p) => [$p['lat'], $p['lng'], $p['portrait'] ? 1 : 0, $p['segment']], $insights['panels']),
        ]);
    }

    /**
     * "Upload your bill": keeps the PDF privately, has Claude read it and
     * returns the usage it shows. The browser gets a token to send with the
     * estimate; the figures it is sized from never come back from the browser.
     */
    public function bill(Request $request): JsonResponse
    {
        if (! $this->bills->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Bill upload is not available right now. Enter your monthly bill below.'], 503);
        }

        $request->validate([
            'bill' => ['required', 'file', 'mimetypes:application/pdf', 'max:'.(int) config('solar_quote.bill.max_kb', 10240)],
        ], [
            'bill.mimetypes' => 'Please upload your bill as a PDF.',
            'bill.max' => 'That file is too large. Upload a PDF under '.round(config('solar_quote.bill.max_kb', 10240) / 1024).' MB.',
        ]);

        $file = $request->file('bill');
        $pdf = (string) file_get_contents($file->getRealPath());
        $sha = hash('sha256', $pdf);
        $path = 'solar-quote-bills/'.now()->format('Y/m').'/'.Str::uuid().'.pdf';
        Storage::disk(SolarQuoteBill::DISK)->put($path, $pdf);

        $bill = new SolarQuoteBill([
            'path' => $path,
            'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'size' => strlen($pdf),
            'sha256' => $sha,
            'ip' => $request->ip(),
        ]);

        // The same file again (a second try, a back button) is not paid for twice.
        $earlier = SolarQuoteBill::query()->where('sha256', $sha)->where('status', SolarQuoteBill::STATUS_READ)
            ->where('created_at', '>=', now()->subDays((int) config('solar_quote.bill.reuse_days', 30)))
            ->latest('id')->first();

        try {
            $read = $earlier
                ? ['data' => $earlier->data, 'model' => $earlier->model, 'input_tokens' => 0, 'output_tokens' => 0]
                : $this->bills->read($pdf);
        } catch (\Throwable $e) {
            Log::warning('Solar quote bill not read: '.$e->getMessage());
            $bill->fill(['status' => SolarQuoteBill::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return response()->json(['ok' => false, 'message' => 'We could not read that bill. Enter your monthly bill below instead.'], 422);
        }

        $summary = UtilityBillReader::summarize($read['data'], $this->quotes->utilities());
        $bill->fill([
            'status' => SolarQuoteBill::STATUS_READ,
            'data' => $read['data'],
            'summary' => $summary,
            'model' => $read['model'],
            'input_tokens' => $read['input_tokens'],
            'output_tokens' => $read['output_tokens'],
        ])->save();

        return response()->json(['ok' => true, 'token' => $bill->token, 'summary' => $this->publicSummary($summary)]);
    }

    public function estimate(Request $request): JsonResponse
    {
        $estimate = $this->quotes->estimate($this->withBill($request->validate($this->choiceRules())));

        return response()->json($estimate, $estimate['ok'] ? 200 : 422);
    }

    /**
     * Writes the quote: at the contact step (`stage=details`, status started)
     * and again on submit (`stage=submit`). The browser keeps the token it got
     * back so the second call updates the same row.
     */
    public function save(Request $request): JsonResponse
    {
        // Bots fill every field; people never see this one.
        if (filled($request->input('website'))) {
            return response()->json(['ok' => true, 'token' => (string) Str::uuid(), 'reference' => 'SQ-'.strtoupper(Str::random(6))]);
        }

        $data = $request->validate($this->choiceRules() + [
            'stage' => ['required', Rule::in(['details', 'submit'])],
            'token' => ['nullable', 'uuid'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['required', 'string', 'max:30', function ($attribute, $value, $fail) {
                if (PhoneNumber::format($value) === null) {
                    $fail('Enter a 10-digit US phone number.');
                }
            }],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:20'],
            'zip' => ['nullable', 'string', 'max:20'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $data = $this->withBill($data);
        $estimate = $this->quotes->estimate($data);

        $quote = filled($data['token'] ?? null)
            ? SolarQuote::query()->where('token', $data['token'])->where('status', SolarQuote::STATUS_STARTED)->first()
            : null;
        $quote ??= new SolarQuote(['status' => SolarQuote::STATUS_STARTED]);

        $quote->fill([
            'first_name' => trim($data['first_name']),
            'last_name' => trim($data['last_name']),
            'email' => mb_strtolower(trim($data['email'])),
            'phone' => PhoneNumber::format($data['phone']),
            'address' => $data['address'],
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
            'zip' => $data['zip'] ?? null,
            'lat' => $data['lat'],
            'lng' => $data['lng'],
            'roof_source' => $estimate['roof']['source'] ?? $data['roof_mode'],
            'roof_polygons' => $data['roof_mode'] === 'manual' ? ($data['polygons'] ?? []) : null,
            'utility_company_id' => $data['utility_company_id'] ?? null,
            'monthly_bill' => $estimate['usage']['monthly_bill'] ?? $data['monthly_bill'],
            'day_share' => $data['day_share'] ?? null,
            'coverage' => $estimate['selected_coverage'] ?? ($data['coverage'] ?? null),
            'battery_tier' => $estimate['selected_battery'] ?? ($data['battery'] ?? null),
            'inverter_type_id' => $estimate['equipment']['inverter']['id'] ?? null,
            'module_type_id' => $estimate['equipment']['module']['id'] ?? null,
            'panels' => $estimate['system']['panels'] ?? null,
            'system_kw' => $estimate['system']['kw'] ?? null,
            'production_kwh' => $estimate['system']['production_kwh'] ?? null,
            'battery_kwh' => $estimate['ok'] ? collect($estimate['battery_tiers'])->firstWhere('key', $estimate['selected_battery'])['capacity_kwh'] ?? 0 : null,
            'estimate_total' => $estimate['price']['total'] ?? null,
            'estimate_low' => $estimate['price']['low'] ?? null,
            'estimate_high' => $estimate['price']['high'] ?? null,
            'estimate' => $estimate['ok'] ? $this->snapshot($estimate) : null,
            'message' => $data['message'] ?? $quote->message,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        if ($data['stage'] === 'submit') {
            $quote->status = SolarQuote::STATUS_SUBMITTED;
            $quote->submitted_at = now();
        }

        $quote->save();

        if ($data['bill_record'] ?? null) {
            $data['bill_record']->update(['solar_quote_id' => $quote->id]);
        }

        if ($data['stage'] === 'submit') {
            $this->notify($quote);
        }

        return response()->json(['ok' => true, 'token' => $quote->token, 'reference' => $quote->reference]);
    }

    private function choiceRules(): array
    {
        return [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'roof_mode' => ['required', Rule::in(['solar_api', 'manual'])],
            'polygons' => ['nullable', 'array', 'max:6', 'required_if:roof_mode,manual'],
            'polygons.*' => ['array', 'min:3', 'max:60'],
            'polygons.*.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'polygons.*.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'monthly_bill' => ['required', 'numeric', 'min:10', 'max:10000'],
            'utility_company_id' => ['nullable', 'integer'],
            'day_share' => ['nullable', 'integer', 'min:0', 'max:100'],
            'coverage' => ['nullable', 'string', 'max:10'],
            'battery' => ['nullable', 'string', 'max:20'],
            'inverter_type_id' => ['nullable', 'integer'],
            'module_type_id' => ['nullable', 'integer'],
            'bill_token' => ['nullable', 'uuid'],
        ];
    }

    /** The uploaded bill's summary, when the browser holds a token for a usable one. */
    private function withBill(array $data): array
    {
        $bill = SolarQuoteBill::usableByToken($data['bill_token'] ?? null);
        $data['bill'] = $bill?->summary;
        $data['bill_record'] = $bill;

        return $data;
    }

    /** What the page shows about a bill: usage and rate, nothing personal. */
    private function publicSummary(array $summary): array
    {
        return collect($summary)->only([
            'usable', 'annual_kwh', 'monthly_kwh', 'rate', 'rate_source', 'monthly_bill', 'utility_name',
            'utility_company_id', 'rate_plan', 'billing_end', 'months', 'basis', 'message',
        ])->all();
    }

    /** What the visitor saw, without the lists of alternatives. */
    private function snapshot(array $estimate): array
    {
        unset($estimate['choices']);

        return $estimate;
    }

    private function notify(SolarQuote $quote): void
    {
        $to = config('solar_quote.notify_emails', []);

        if (! $to) {
            return;
        }

        $lines = [
            "New solar quote {$quote->reference}",
            '',
            "Name: {$quote->full_name}",
            "Email: {$quote->email}",
            "Phone: {$quote->phone}",
            "Address: {$quote->address}",
            sprintf('Bill: $%s / month', number_format((float) $quote->monthly_bill)),
            ($quote->estimate['usage']['source'] ?? null) === 'bill'
                ? sprintf('Usage: %s kWh / year, read from the uploaded bill (in the CRM)', number_format((float) $quote->estimate['usage']['annual_kwh']))
                : '',
            sprintf('System: %d panels, %s kW, battery %s kWh', $quote->panels, $quote->system_kw, $quote->battery_kwh),
            sprintf('Estimate: $%s - $%s', number_format((float) $quote->estimate_low), number_format((float) $quote->estimate_high)),
            $quote->message ? "Message: {$quote->message}" : '',
            '',
            // The CRM's own host, not the quote tool's subdomain.
            rtrim((string) config('app.url'), '/').route('solar-quotes.show', $quote, false),
        ];

        try {
            Mail::raw(implode("\n", $lines), function ($mail) use ($to, $quote) {
                $mail->to($to)->subject("New solar quote {$quote->reference} - {$quote->full_name}");
            });
        } catch (\Throwable $e) {
            Log::warning('Solar quote notification failed: '.$e->getMessage());
        }
    }
}
