<?php

namespace App\Http\Middleware;

use App\Services\Bots;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * For an operator only (#1100): a Server-Timing header with the time a
 * request spent in the database, its number of queries, and its slowest
 * statements as SQL shapes, so a slow page on the live game can be traced
 * without a login to the server. A statement's values are never in it: the
 * SQL carries "?" for each, and the bindings aren't read. Anyone else's
 * request is untouched.
 */
class QueryTiming
{
    /** Slowest statements named */
    public const TOP = 6;

    /** Characters of each statement's shape */
    public const SHAPE = 160;

    public function handle(Request $request, Closure $next)
    {
        $key = $request->header(Bots::HEADER);
        if ($key === null || $key === '' || !Bots::operatorFor($key)) {
            return $next($request);
        }
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = [$q->sql, (float) $q->time];
        });
        $started = microtime(true);
        $response = $next($request);
        $response->headers->set('Server-Timing', self::header($queries, (microtime(true) - $started) * 1000));
        return $response;
    }

    /** The header's value: app;dur=…, db;dur=…;desc="N queries", then q1… slowest first */
    public static function header(array $queries, float $totalMs): string
    {
        $db = array_sum(array_column($queries, 1));
        $parts = [sprintf('app;dur=%.1f', $totalMs), sprintf('db;dur=%.1f;desc="%d queries"', $db, count($queries))];
        usort($queries, fn ($a, $b) => $b[1] <=> $a[1]);
        foreach (array_slice($queries, 0, self::TOP) as $i => [$sql, $ms]) {
            $parts[] = sprintf('q%d;dur=%.1f;desc="%s"', $i + 1, $ms, self::shape($sql));
        }
        return implode(', ', $parts);
    }

    /** A statement on one line, without quotes or backslashes (a header's desc can't hold them), cut short */
    public static function shape(string $sql): string
    {
        $one = trim(preg_replace('/\s+/', ' ', $sql));
        // Any literal written into the SQL itself (not a binding) is masked too
        $one = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '?', $one);
        $one = preg_replace('/\b\d+\b/', 'N', $one);
        $one = str_replace(['"', '\\', '`'], ["'", '/', ''], $one);
        return mb_substr($one, 0, self::SHAPE);
    }
}
