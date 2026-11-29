<?php

namespace Tests\Feature;

use App\Services\DroneEarnings;
use App\Services\Players;
use App\Services\Startups;
use App\Services\World;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** What each drone earned, and a company's drones ranked by it (#774) */
class DroneEarningsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['forge.new_rules' => true, 'forge.startup_max' => 5]);
        Mail::fake();
        Cache::flush();
    }

    public function testEarningsRunningTotalAndRanking()
    {
        $email = 'earner@example.com';
        $made = Players::create('Earner', 'long-enough', $email);
        Players::verify($made->user_id, sha1($email));
        $p = User::where('user_id', $made->user_id)->first();
        $id = Startups::start($p, 'Earner Co', 'function launched() wait(60) end')['company'];
        $first = (int) DB::table('agents')->where('company_id', $id)->value('agent_id');
        $user = (int) DB::table('agents')->where('agent_id', $first)->value('user_id');
        $copy = DB::table('agents')->insertGetId(['user_id' => $user, 'company_id' => $id, 'name' => 'Earner Copy',
            'object_id' => 3, 'hull_type' => 1, 'language' => 'lua', 'parent_id' => $first]);
        $other = (int) DB::table('agents')->whereNotIn('agent_id', [$first, $copy])->value('agent_id');
        $now = World::gameNow();
        DB::table('companies')->where('company_id', $id)->update(['founded_t' => $now - 4 * 86400]);
        $trade = fn ($s, $b, $c, $tax, $t) => DB::table('trades')->insert(['resource' => 2011, 'units' => 1, 'credits' => $c, 'tax' => $tax,
            'seller' => $s, 'buyer' => $b, 'location' => 3, 'game_t' => $t]);
        // The first drone: bought 100, sold 500 (tax 20): 380 over 4 game days
        $trade($other, $first, 100, 0, $now - 3 * 86400);
        $trade($first, $other, 500, 20, $now - 2 * 86400);
        // The copy: sold 1,000 over its 1 game day
        $trade($copy, $other, 1000, 0, $now - 86400);

        // Its kit is invested, not spent (#833): it doesn't count against it, in net or in the running total
        DB::table('trades')->insert(['resource' => 5901, 'units' => 1, 'credits' => 2000, 'tax' => 0, 'seller' => $other, 'buyer' => $first,
            'location' => 3, 'game_t' => $now - 4 * 86400 + 600]);

        $e = DroneEarnings::of($first, true);
        $this->assertSame([480, 100, 380, 95], [$e['sales'], $e['bought'], $e['net'], $e['per_day']]);
        $this->assertSame(2000, $e['invested']);
        $this->assertSame(0, $e['before']);
        $this->assertSame([-100, 380], array_column($e['series'], 'net'));

        $ranked = DroneEarnings::ranked($id);
        $this->assertSame([$copy, $first], array_column($ranked, 'agent_id'));
        $this->assertSame(1000, $ranked[0]['per_day']);

        $this->get("/companies/$id")->assertOk()->assertSee('id="drone-earnings"', false)->assertSee('Earner Copy');
        $this->get("/spacecraft/$first")->assertOk()->assertSee('id="drone-earned"', false)
            ->assertSee('380 over its life, 95 a game day')->assertSee('id="da-earned"', false);
        $this->getJson("/api/v1/drones/$first")->assertJsonPath('earnings.net', 380);
    }

    /**
     * Its sums are kept up to a trade id and only the trades after it are
     * added (#1091): a station drone's millions of trades took 15 seconds a look
     */
    public function testKeptSumsMatchAFullCountAsTradesArrive()
    {
        config(['forge.drone_earnings_lag' => 2]);
        [$a, $b] = $this->twoDrones();
        $now = World::gameNow();
        $trade = fn ($s, $buyer, $c, $tax, $resource = 2011) => DB::table('trades')->insertGetId(['resource' => $resource, 'units' => 1,
            'credits' => $c, 'tax' => $tax, 'seller' => $s, 'buyer' => $buyer, 'location' => 3, 'game_t' => $now - 86400]);
        $full = function (int $d) {
            $equipment = \App\Services\CompanyEarnings::EQUIPMENT_FROM;
            $s = DB::table('trades')->where('seller', $d)->selectRaw('COALESCE(SUM(credits), 0) c, COALESCE(SUM(tax), 0) t, MIN(game_t) f')->first();
            $b = DB::table('trades')->where('buyer', $d)->selectRaw('COALESCE(SUM(IF(resource < ?, credits, 0)), 0) c,
                COALESCE(SUM(IF(resource >= ?, credits, 0)), 0) i, MIN(game_t) f', [$equipment, $equipment])->first();
            return ['sold' => (int) $s->c, 'tax' => (int) $s->t, 'sold_first' => $s->f === null ? null : (int) $s->f,
                'bought' => (int) $b->c, 'invested' => (int) $b->i, 'bought_first' => $b->f === null ? null : (int) $b->f];
        };

        foreach ([[$a, $b, 300, 15], [$b, $a, 120, 0], [$a, $b, 50, 3], [$b, $a, 2000, 0, 5901], [$a, $b, 75, 4]] as $t) {
            $trade(...$t);
        }
        $this->assertSame($full($a), DroneEarnings::totals($a));
        $kept = DB::table('drone_earnings')->where('drone', $a)->first();
        // The newest two trades aren't kept yet, but are counted
        $this->assertSame((int) DB::table('trades')->max('id') - 2, (int) $kept->upto_id);

        // More trades: only the new ones are read, and the sums still match
        foreach ([[$a, $b, 40, 2], [$b, $a, 60, 0], [$a, $b, 10, 0]] as $t) {
            $trade(...$t);
        }
        $this->assertSame($full($a), DroneEarnings::totals($a));
        $this->assertSame($full($b), DroneEarnings::totals($b));
        $this->assertGreaterThan((int) $kept->upto_id, (int) DB::table('drone_earnings')->where('drone', $a)->value('upto_id'));
        // A second look with nothing new changes nothing
        $this->assertSame($full($a), DroneEarnings::totals($a));
    }

    /** Its latest trades for the chart come from its sales and purchases read apart, newest first (#1091) */
    public function testTheSeriesMergesSalesAndPurchasesInOrder()
    {
        [$a, $b] = $this->twoDrones();
        $now = World::gameNow();
        foreach ([[$a, $b, 100, 3], [$b, $a, 30, 2], [$a, $b, 50, 1]] as [$s, $buyer, $c, $daysAgo]) {
            DB::table('trades')->insert(['resource' => 2011, 'units' => 1, 'credits' => $c, 'tax' => 0, 'seller' => $s, 'buyer' => $buyer,
                'location' => 3, 'game_t' => $now - $daysAgo * 86400]);
        }
        $e = DroneEarnings::of($a, true);
        $tail = array_slice($e['series'], -3);
        $this->assertSame([$now - 3 * 86400, $now - 2 * 86400, $now - 86400], array_column($tail, 'game_t'));
        $this->assertSame($e['net'], end($tail)['net']);
        $nets = array_column($tail, 'net');
        $this->assertSame([-30, 50], [$nets[1] - $nets[0], $nets[2] - $nets[1]]);
    }

    /** Two drones of a new startup */
    private function twoDrones(): array
    {
        $email = 'pair@example.com';
        $made = Players::create('Pair', 'long-enough', $email);
        Players::verify($made->user_id, sha1($email));
        $id = Startups::start(User::where('user_id', $made->user_id)->first(), 'Pair Co', 'function launched() wait(60) end')['company'];
        $a = (int) DB::table('agents')->where('company_id', $id)->value('agent_id');
        $b = DB::table('agents')->insertGetId(['user_id' => (int) DB::table('agents')->where('agent_id', $a)->value('user_id'),
            'company_id' => $id, 'name' => 'Pair Copy', 'object_id' => 3, 'hull_type' => 1, 'language' => 'lua', 'parent_id' => $a]);
        return [$a, (int) $b];
    }
}
