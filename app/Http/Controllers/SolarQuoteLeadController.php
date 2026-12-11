<?php

namespace App\Http\Controllers;

use App\Models\SolarQuote;
use App\Models\SolarQuoteBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * CRM side of the public Solar Quote tool: the quotes visitors sized and
 * submitted (docs/solar-quote.md). Gated by the "Solar Quotes" permission.
 */
class SolarQuoteLeadController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $search = trim((string) $request->query('search'));

        $quotes = SolarQuote::query()
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';
                $digits = preg_replace('/\D/', '', $search);
                $query->where(function ($query) use ($like, $digits) {
                    $query->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) like ?", [$like])
                        ->orWhere('email', 'like', $like)
                        ->orWhere('address', 'like', $like)
                        ->orWhere('reference', 'like', $like);
                    if (strlen($digits) >= 3) {
                        $query->orWhereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') like ?", ['%'.$digits.'%']);
                    }
                });
            })
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $counts = SolarQuote::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('solar-quotes.index', compact('quotes', 'counts', 'status', 'search'));
    }

    public function show(SolarQuote $solarQuote)
    {
        return view('solar-quotes.show', [
            'quote' => $solarQuote->load('utilityCompany', 'bills'),
            'mapsKey' => config('solar_quote.google.maps_key'),
        ]);
    }

    /** The bill the homeowner uploaded (private disk), opened in the browser. */
    public function bill(SolarQuote $solarQuote, SolarQuoteBill $bill)
    {
        abort_unless($bill->solar_quote_id === $solarQuote->id && Storage::disk(SolarQuoteBill::DISK)->exists($bill->path), 404);

        return Storage::disk(SolarQuoteBill::DISK)->response($bill->path, $solarQuote->reference.'-bill.pdf', [
            'Content-Type' => 'application/pdf',
        ], 'inline');
    }

    public function update(Request $request, SolarQuote $solarQuote)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(SolarQuote::STATUSES))],
            'staff_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $solarQuote->update($data);

        return redirect()->route('solar-quotes.show', $solarQuote)->with('success', 'Quote updated.');
    }
}
