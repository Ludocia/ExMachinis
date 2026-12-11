<?php

namespace Tests\Feature;

use App\Services\CompanyAccounts;
use App\Services\Release;
use App\Services\World;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two readings of a company's accounts players asked for (#1125): its growth
 * per drone a day, which doesn't count inputs bought as losses, and the share
 * of its sales made to its owner's other companies.
 */
class CompanyAccountsTest extends TestCase
{
    use DatabaseTransactions;

    private function company(User $user, string $name): array
    {
        $agent = Release::release($user, $name, 'function launched() end');
        // Under the new rules a player owns the companies they found (#637)
        DB::table('companies')->where('company_id', $agent->company_id)->update(['owner_id' => $user->user_id]);
        return [(int) $agent->company_id, (int) $agent->agent_id];
    }

    public function testGrowthPerDroneADayAddsBackDividendsAndCountsTheDronesWorked()
    {
        $user = User::create(['name' => 'Accounts', 'email' => uniqid() . '@example.com', 'password' => bcrypt('secret-password')]);
        [$id] = $this->company($user, 'Steady Maker');
        $this->assertNull(CompanyAccounts::growth($id), 'no days recorded yet');
        // Net wealth 1,000 then 1,600 over 3 game days with 2 drones working,
        // and 300 paid in dividends on the way: (600 + 300) / 6 drone-days
        foreach ([[100, 1000], [101, 1200], [102, 1300], [103, 1600]] as [$day, $wealth]) {
            DB::table('company_days')->insert(['company_id' => $id, 'day' => $day, 'credits' => 0, 'net_wealth' => $wealth, 'drones' => 2]);
        }
        DB::table('player_dividends')->insert(['company_id' => $id, 'user_id' => $user->user_id, 'day' => 102, 'units' => 1, 'amount' => 300]);
        $this->assertSame(150, CompanyAccounts::growth($id));
        // A dividend on the first day, before the change it covers, isn't added
        DB::table('player_dividends')->insert(['company_id' => $id, 'user_id' => $user->user_id, 'day' => 100, 'units' => 1, 'amount' => 999]);
        $this->assertSame(150, CompanyAccounts::growth($id));

        $this->getJson('/api/v1/companies/' . $id)->assertOk()->assertJsonPath('accounts.growth_per_drone_day', 150)
            ->assertJsonPath('accounts.days', CompanyAccounts::DAYS);
        $this->get('/companies/' . $id)->assertOk()->assertSee('id="stat-growth"', false)->assertSee('Grew per drone a day');
    }

    public function testSalesToTheOwnersOtherCompaniesAreSaid()
    {
        $user = User::create(['name' => 'Two Firms', 'email' => uniqid() . '@example.com', 'password' => bcrypt('secret-password')]);
        DB::table('users')->where('user_id', $user->user_id)->update(['login' => 'twofirms' . substr(uniqid(), -5)]);
        [$miner, $minerDrone] = $this->company($user, 'Own Miner');
        [, $worksDrone] = $this->company($user, 'Own Works');
        $other = User::create(['name' => 'Someone', 'email' => uniqid() . '@example.com', 'password' => bcrypt('secret-password')]);
        DB::table('users')->where('user_id', $other->user_id)->update(['login' => 'someone' . substr(uniqid(), -5)]);
        [, $otherDrone] = $this->company($other, 'Their Works');
        $now = World::gameNow();
        $sell = fn ($buyer, $credits, $ago) => DB::table('trades')->insert(['resource' => 2011, 'units' => 1, 'credits' => $credits,
            'tax' => 0, 'seller' => $minerDrone, 'buyer' => $buyer, 'location' => 3, 'game_t' => $now - $ago]);
        $sell($worksDrone, 300, 86400);
        $sell($otherDrone, 100, 2 * 86400);
        // Older than the span: left out
        $sell($worksDrone, 5000, (CompanyAccounts::DAYS + 1) * 86400);

        $own = CompanyAccounts::ownSales($miner);
        $this->assertSame(['sales' => 400, 'own' => 300, 'percent' => 75.0], $own);
        $this->get('/companies/' . $miner)->assertOk()->assertSee('id="own-sales"', false)
            ->assertSee("75% of its sales over the last 10 game days", false);

        // A company that sold only to others shows no such line
        $this->assertSame(0, CompanyAccounts::ownSales((int) DB::table('agents')->where('agent_id', $otherDrone)->value('company_id'))['own']);
    }
}
