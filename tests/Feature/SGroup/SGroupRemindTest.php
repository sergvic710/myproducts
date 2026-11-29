<?php

declare(strict_types=1);

namespace Tests\Feature\SGroup;

use App\Models\SGroupSession;
use DefStudio\Telegraph\Facades\Telegraph;
use DefStudio\Telegraph\Models\TelegraphBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SGroupRemindTest extends TestCase
{
    use RefreshDatabase;

    private int $chatId;

    protected function setUp(): void
    {
        parent::setUp();

        Telegraph::fake();

        $bot = TelegraphBot::create(['token' => 't', 'name' => 'test']);
        $this->chatId = $bot->chats()->create(['chat_id' => '1', 'name' => 'owner'])->id;
    }

    public function test_it_reminds_when_nothing_was_fetched_for_a_week(): void
    {
        $this->makeSession(lastOk: now()->subDays(8));

        $this->artisan('sgroup:remind')->assertSuccessful();

        Telegraph::assertSent('Time to fetch S-ryhmä receipts.', exact: false);
        Telegraph::assertSent('/sgroup &lt;sessionId&gt; &lt;xsrf-token&gt;', exact: false);
    }

    public function test_it_stays_quiet_after_a_recent_fetch(): void
    {
        $this->makeSession(lastOk: now()->subDays(2));

        $this->artisan('sgroup:remind')->assertSuccessful();

        Telegraph::assertNothingSent();
    }

    public function test_it_reminds_when_the_last_login_never_worked(): void
    {
        $this->makeSession(lastOk: null);

        $this->artisan('sgroup:remind')->assertSuccessful();

        Telegraph::assertSent('Time to fetch S-ryhmä receipts.', exact: false);
    }

    public function test_it_says_nothing_when_the_sync_was_never_set_up_or_is_off(): void
    {
        $this->artisan('sgroup:remind')->assertSuccessful();
        Telegraph::assertNothingSent();

        $this->makeSession(lastOk: now()->subDays(30));
        config(['sgroup.remind_after_days' => 0]);

        $this->artisan('sgroup:remind')->assertSuccessful();
        Telegraph::assertNothingSent();
    }

    private function makeSession(?\DateTimeInterface $lastOk): void
    {
        SGroupSession::create([
            'session_id' => 's', 'xsrf_token' => 'x',
            'telegraph_chat_id' => $this->chatId,
            'last_ok_at' => $lastOk, 'expired_at' => now(),
        ]);
    }
}
