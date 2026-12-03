<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionEvent;
use Illuminate\Http\Request;

/**
 * Aktivita předplatných: úplný seznam událostí (zrušení, pauzy, obnovení…) s filtry.
 * Na dashboardu je z něj jen posledních pár událostí.
 */
class ActivityController extends Controller
{
    /** Volby období (dny); 0 = celá historie */
    public const PERIODS = [7, 30, 90, 365, 0];

    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function index(Request $request)
    {
        $days = (int) $request->query('obdobi', 30);
        $days = in_array($days, self::PERIODS, true) ? $days : 30;

        $type = in_array($request->query('typ'), SubscriptionEvent::TYPES, true) ? $request->query('typ') : null;
        $source = in_array($request->query('zdroj'), SubscriptionEvent::SOURCES, true) ? $request->query('zdroj') : null;
        $search = trim((string) $request->query('hledat', ''));

        $base = SubscriptionEvent::query()
            ->when($days > 0, fn ($q) => $q->where('occurred_at', '>=', now()->subDays($days)))
            ->when($source, fn ($q) => $q->where('source', $source))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q) use ($search) {
                    $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('subscription', fn ($s) => $s->where('subscription_number', 'like', "%{$search}%"));
                });
            });

        // Počty podle typu pro štítky filtru (bez filtru typu, ať je vidět celé rozložení)
        $typeCounts = (clone $base)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $events = (clone $base)
            ->with(['subscription:id,subscription_number,user_id', 'user:id,name,email'])
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.activity.index', compact('events', 'typeCounts', 'days', 'type', 'source', 'search'));
    }
}
