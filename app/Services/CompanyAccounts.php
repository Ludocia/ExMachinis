<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two readings of a company's accounts that players asked for (#1125):
 *
 * - growth per drone a game day: how its net wealth (credits plus the goods
 *   and equipment aboard at their market price) moved over the last few game
 *   days, with the dividends it paid added back, over the drones it worked.
 *   Metals bought to make things with stay in its net wealth as goods aboard,
 *   so buying them isn't a loss here, as it is in sales less purchases.
 * - its sales to its owner's other companies: what share of its sales, over
 *   the same days, went to companies with the same owner. Those sales count
 *   toward its profit at the price they were made at, so its profit isn't all
 *   earned from other players or the market.
 */
class CompanyAccounts
{
    /** The span both readings cover, in game days */
    public const DAYS = 10;

    public static function of(int $company): array
    {
        return ['days' => self::DAYS, 'growth_per_drone_day' => self::growth($company), 'own_sales' => self::ownSales($company)];
    }

    /**
     * Net wealth's change over the last DAYS recorded game days, plus the
     * dividends paid in them, over the drone-days worked; null until it has
     * two days recorded and a drone working
     */
    public static function growth(int $company): ?int
    {
        $days = DB::table('company_days')->where('company_id', $company)->orderByDesc('day')
            ->limit(self::DAYS + 1)->get(['day', 'net_wealth', 'drones'])->reverse()->values();
        if ($days->count() < 2) {
            return null;
        }
        $first = $days->first();
        $last = $days->last();
        $span = (int) $last->day - (int) $first->day;
        // The drones it worked on the days the change came over (not the first, which is its start)
        $droneDays = (int) $days->slice(1)->sum('drones');
        if ($span <= 0 || $droneDays <= 0) {
            return null;
        }
        // Spread over the days between: a gap in the record still counts its days
        $droneDays = (int) round($droneDays * $span / max(1, $days->count() - 1));
        $paid = (int) DB::table('player_dividends')->where('company_id', $company)
            ->where('day', '>', (int) $first->day)->where('day', '<=', (int) $last->day)->sum('amount');
        if (Schema::hasTable('company_profits')) {
            $paid += (int) DB::table('company_profits')->where('company', $company)
                ->where('day', '>', (int) $first->day)->where('day', '<=', (int) $last->day)->sum('paid');
        }
        return intdiv((int) $last->net_wealth - (int) $first->net_wealth + $paid, max(1, $droneDays));
    }

    /**
     * Its sales over the last DAYS game days and the part of them made to its
     * owner's other companies; null for a company with no player owner (the
     * bank's and the House's)
     */
    public static function ownSales(int $company): ?array
    {
        $self = DB::table('companies')->where('company_id', $company)->first(['owner_id', 'house']);
        if (!$self || $self->house || $self->owner_id === null
            || !DB::table('users')->where('user_id', $self->owner_id)->whereNotNull('login')->exists()) {
            return null;
        }
        $epoch = (int) (DB::table('game_clock')->where('id', 1)->value('epoch') ?? 0);
        $since = World::gameNow() - self::DAYS * 86400;
        $since = max($since, $epoch);
        $r = DB::table('trades as t')->join('agents as m', 'm.agent_id', '=', 't.seller')
            ->leftJoin('agents as o', 'o.agent_id', '=', 't.buyer')->leftJoin('companies as c', 'c.company_id', '=', 'o.company_id')
            ->where('m.company_id', $company)->where('t.game_t', '>=', $since)
            ->first([DB::raw('COALESCE(SUM(t.credits), 0) AS total'),
                DB::raw('COALESCE(SUM(IF(c.company_id <> ' . $company . ' AND c.owner_id = ' . (int) $self->owner_id . ', t.credits, 0)), 0) AS own')]);
        $total = (int) ($r->total ?? 0);
        $own = (int) ($r->own ?? 0);
        return ['sales' => $total, 'own' => $own, 'percent' => $total > 0 ? round(100 * $own / $total, 1) : 0.0];
    }
}
