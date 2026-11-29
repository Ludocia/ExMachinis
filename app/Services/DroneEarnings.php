<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * What each drone earned (#774): its sales after tax less its purchases,
 * over its life and a game day, with a running total for the drone page's
 * activity chart, and a company's drones ranked by it. Equipment it bought
 * (kits, modules and hulls) is invested, not spent, as on the company's
 * charts (#759, #778; #833: a new startup's drone read "-976 a game day"
 * for its 2,000 kit while its company's chart called that an investment). Players learn which
 * code path pays, and come back to fix the worst drone.
 */
class DroneEarnings
{
    /** Trades the running total is drawn from, newest first */
    public const SERIES_MAX = 400;

    /** A drone's earnings: {sales, bought, invested, net, days, per_day, series: [{game_t, net}], before}; bought and net leave equipment out */
    public static function of(int $drone, bool $series = false): array
    {
        $a = DB::table('agents as a')->leftJoin('companies as c', 'c.company_id', '=', 'a.company_id')
            ->where('a.agent_id', $drone)->first(['a.parent_id', 'a.wrecked_at', 'c.founded_t']);
        $t = self::totals($drone);
        $equipment = CompanyEarnings::EQUIPMENT_FROM;
        $sales = $t['sold'] - $t['tax'];
        $net = $sales - $t['bought'];
        $out = ['sales' => $sales, 'bought' => $t['bought'], 'invested' => $t['invested'], 'net' => $net]
            + self::span($drone, $a, $t['sold_first'], $t['bought_first'], $net);
        if ($series) {
            // Its latest trades, oldest first, each with the running total after it
            // (equipment it bought left out, as in net). Its sales and its
            // purchases are read apart, each newest first by its own index:
            // "seller = ? OR buyer = ?" sorted every trade of a station drone (#1091)
            $columns = ['id', 'game_t', 'seller', 'credits', 'tax'];
            $sold = DB::table('trades')->where('seller', $drone)->whereNotNull('game_t')
                ->orderByDesc('game_t')->orderByDesc('id')->limit(self::SERIES_MAX)->get($columns);
            $bought = DB::table('trades')->where('buyer', $drone)->where('seller', '<>', $drone)->where('resource', '<', $equipment)
                ->whereNotNull('game_t')->orderByDesc('game_t')->orderByDesc('id')->limit(self::SERIES_MAX)->get($columns);
            $rows = $sold->concat($bought)->sortByDesc(fn ($r) => [(int) $r->game_t, (int) $r->id])
                ->take(self::SERIES_MAX)->reverse()->values();
            $deltas = $rows->map(fn ($t) => (int) $t->seller === $drone ? (int) $t->credits - (int) $t->tax : -(int) $t->credits);
            $total = $net - $deltas->sum();
            $out['before'] = $total;
            $out['series'] = $rows->map(function ($t, $i) use (&$total, $deltas) {
                $total += $deltas[$i];
                return ['game_t' => (int) $t->game_t, 'net' => $total];
            })->all();
        }
        return $out;
    }

    /** Trades this close to the newest are added each time but not yet kept, so one written late (a transaction still open) isn't skipped: forge.drone_earnings_lag */
    public const KEEP_LAG = 1000;

    /**
     * A drone's sums over its trades (#1091): credits sold and the tax on
     * them, bought (goods) and invested (equipment), and its first sale and
     * purchase. drone_earnings keeps them up to a trade id; the trades
     * after it are added, read by the primary key, and the kept sums move up
     * to forge.drone_earnings_lag (1,000) trades short of the newest. A station drone's millions of
     * trades are summed once, not on every look.
     *
     * @return array{sold: int, tax: int, sold_first: ?int, bought: int, invested: int, bought_first: ?int}
     */
    public static function totals(int $drone): array
    {
        $kept = DB::table('drone_earnings')->where('drone', $drone)->first();
        $from = $kept ? (int) $kept->upto_id : 0;
        $keep = max($from, (int) (DB::table('trades')->max('id') ?? 0) - (int) config('forge.drone_earnings_lag', self::KEEP_LAG));
        $equipment = CompanyEarnings::EQUIPMENT_FROM;
        // Each sum twice: all of it, and the part up to $keep that is kept
        $s = DB::selectOne('SELECT COALESCE(SUM(credits), 0) AS c, COALESCE(SUM(tax), 0) AS tax, MIN(game_t) AS first,
                COALESCE(SUM(IF(id <= ?, credits, 0)), 0) AS kc, COALESCE(SUM(IF(id <= ?, tax, 0)), 0) AS ktax,
                MIN(IF(id <= ?, game_t, NULL)) AS kfirst
            FROM trades WHERE seller = ? AND id > ?', [$keep, $keep, $keep, $drone, $from]);
        $b = DB::selectOne('SELECT COALESCE(SUM(IF(resource < ?, credits, 0)), 0) AS c, COALESCE(SUM(IF(resource >= ?, credits, 0)), 0) AS inv,
                MIN(game_t) AS first, COALESCE(SUM(IF(id <= ? AND resource < ?, credits, 0)), 0) AS kc,
                COALESCE(SUM(IF(id <= ? AND resource >= ?, credits, 0)), 0) AS kinv, MIN(IF(id <= ?, game_t, NULL)) AS kfirst
            FROM trades WHERE buyer = ? AND id > ?', [$equipment, $equipment, $keep, $equipment, $keep, $equipment, $keep, $drone, $from]);
        $min = fn (...$v) => ($v = array_filter($v, fn ($x) => $x !== null)) ? (int) min($v) : null;
        $base = [
            'sold' => (int) ($kept->sold ?? 0), 'tax' => (int) ($kept->tax ?? 0), 'sold_first' => $kept->sold_first ?? null,
            'bought' => (int) ($kept->bought ?? 0), 'invested' => (int) ($kept->invested ?? 0), 'bought_first' => $kept->bought_first ?? null,
        ];
        if ($keep > $from || !$kept) {
            DB::table('drone_earnings')->upsert([[
                'drone' => $drone, 'upto_id' => $keep,
                'sold' => $base['sold'] + (int) $s->kc, 'tax' => $base['tax'] + (int) $s->ktax,
                'sold_first' => $min($base['sold_first'], $s->kfirst),
                'bought' => $base['bought'] + (int) $b->kc, 'invested' => $base['invested'] + (int) $b->kinv,
                'bought_first' => $min($base['bought_first'], $b->kfirst),
            ]], ['drone'], ['upto_id', 'sold', 'tax', 'sold_first', 'bought', 'invested', 'bought_first']);
        }
        return [
            'sold' => $base['sold'] + (int) $s->c, 'tax' => $base['tax'] + (int) $s->tax,
            'sold_first' => $min($base['sold_first'], $s->first),
            'bought' => $base['bought'] + (int) $b->c, 'invested' => $base['invested'] + (int) $b->inv,
            'bought_first' => $min($base['bought_first'], $b->first),
        ];
    }

    /** Its life in game days (from its company's founding for the released drone, else its first trade or event) */
    private static function span(int $drone, ?object $a, $firstSold, $firstBought, int $net): array
    {
        $now = World::gameNow();
        $end = $a && $a->wrecked_at !== null ? min($now, (int) $a->wrecked_at) : $now;
        $start = $a && $a->parent_id === null && $a->founded_t !== null ? (int) $a->founded_t : null;
        if ($start === null) {
            $firstEvent = DB::table('events')->where('drone', $drone)->min('game_t');
            $start = min(array_filter([$firstEvent, $firstSold, $firstBought], fn ($v) => $v !== null) ?: [$end]);
        }
        $days = max(0.0, ($end - (int) $start) / 86400);
        return ['days' => round($days, 1), 'per_day' => $days >= 0.25 ? (int) round($net / $days) : null];
    }

    /** A company's drones ranked by what they earned, best first: [{agent_id, name, wrecked, sales, bought, net, days, per_day}] */
    public static function ranked(int $company): array
    {
        $out = [];
        foreach (DB::table('agents')->where('company_id', $company)->orderBy('agent_id')->get(['agent_id', 'name', 'wrecked_at']) as $d) {
            $out[] = ['agent_id' => (int) $d->agent_id, 'name' => $d->name, 'wrecked' => $d->wrecked_at !== null]
                + self::of((int) $d->agent_id);
        }
        usort($out, fn ($x, $y) => [$y['per_day'] ?? PHP_INT_MIN, $y['net']] <=> [$x['per_day'] ?? PHP_INT_MIN, $x['net']]);
        return $out;
    }
}
