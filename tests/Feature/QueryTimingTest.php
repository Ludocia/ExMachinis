<?php

namespace Tests\Feature;

use App\Http\Middleware\QueryTiming;
use App\Services\Bots;
use App\Services\Players;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** An operator's request says which queries took its time; nobody else's does (#1100) */
class QueryTimingTest extends TestCase
{
    use DatabaseTransactions;

    public function testOnlyAnOperatorGetsTheTimingAndNoValuesInIt()
    {
        Mail::fake();
        $email = 'timing@example.com';
        $made = Players::create('Timing Lead', 'long-enough', $email);
        Players::verify($made->user_id, sha1($email));
        config(['forge.operators' => ['Timing Lead']]);
        $key = Bots::makeKey(User::where('user_id', $made->user_id)->first());
        $drone = (int) DB::table('agents')->value('agent_id');

        $this->get("/spacecraft/$drone")->assertOk()->assertHeaderMissing('Server-Timing');
        $this->withHeader('X-Bot-Key', 'exm_not-a-key')->get("/spacecraft/$drone")->assertOk()->assertHeaderMissing('Server-Timing');
        $this->flushHeaders();

        $timing = $this->withHeader('X-Bot-Key', $key)->get("/spacecraft/$drone")->assertOk()->headers->get('Server-Timing');
        $this->assertMatchesRegularExpression('/^app;dur=[\d.]+, db;dur=[\d.]+;desc="\d+ queries", q1;dur=[\d.]+;desc="[^"]+"/', $timing);
        // No drone id, quote or backslash in a statement's shape
        $this->assertDoesNotMatchRegularExpression('/\b' . $drone . '\b/', preg_replace('/dur=[\d.]+/', '', $timing));
    }

    public function testAShapeHidesLiteralsAndFitsAHeader()
    {
        $shape = QueryTiming::shape("select *\n  from `events` where drone = 1234 and name = 'Mira \"x\"' and id > ?");
        $this->assertSame('select * from events where drone = N and name = ? and id > ?', $shape);
        $this->assertLessThanOrEqual(QueryTiming::SHAPE, mb_strlen(QueryTiming::shape(str_repeat('select a ', 100))));
        $h = QueryTiming::header([['select 1', 2.0], ['select b from t where c = ?', 30.5]], 40.0);
        $this->assertSame('app;dur=40.0, db;dur=32.5;desc="2 queries", q1;dur=30.5;desc="select b from t where c = ?", q2;dur=2.0;desc="select N"', $h);
    }
}
