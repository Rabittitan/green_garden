<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\MembershipTier;
use App\Services\MembershipService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Trang "Hạng thành viên của tôi". */
class MembershipController extends Controller
{
    public function show(Request $request, MembershipService $membership): View
    {
        $user = $request->user()->load('tier');
        $next = $user->tier->next();
        $pendingSpend = $user->orders()->where('status', OrderStatus::Completed->value)->whereNull('spend_recorded_at')->get()->sum('spend_contribution');
        $ordersCount = $membership->qualifyingOrdersOf($user->id);
        $customerDays = $membership->customerDaysOf($user);

        return view('account.membership', [
            'user' => $user,
            'next' => $next,
            'ordersCount' => $ordersCount,
            'customerDays' => $customerDays,
            'remaining' => $next ? max(0, $next->min_spend - $user->lifetime_spend) : 0,
            'remainingOrders' => $next ? max(0, $next->min_orders - $ordersCount) : 0,
            'remainingDays' => $next ? max(0, $next->min_customer_days - $customerDays) : 0,
            'progress' => $next ? min(100, (int) floor($user->lifetime_spend * 100 / max(1, $next->min_spend))) : 100,
            'ordersProgress' => $next && $next->min_orders > 0 ? min(100, (int) floor($ordersCount * 100 / $next->min_orders)) : 100,
            'daysProgress' => $next && $next->min_customer_days > 0 ? min(100, (int) floor($customerDays * 100 / $next->min_customer_days)) : 100,
            'pendingSpend' => $pendingSpend,
            'tiers' => MembershipTier::active()->ordered()->get(),
            'histories' => $user->tierHistories()->with(['fromTier', 'toTier'])->get(),
            'returnDays' => (int) config('shop.return_window_days'),
        ]);
    }
}
