<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\Knowledge;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\AuthService;
use App\Services\OrderService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class SupportAndReferralTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_knowledge']);
    }

    private function headersFor(User $user): array
    {
        return ['authorization' => (new AuthService($user))->generateAuthData(Request::create('/'))['auth_data']];
    }

    public function testZeroCommissionAndInheritedRateAgreeWithDashboard(): void
    {
        config(['v2board.invite_commission' => 12]);
        foreach ([[0, 0], [null, 12], [7, 7]] as [$rate, $expected]) {
            $inviter = $this->makeUser(['commission_type' => 1, 'commission_rate' => $rate]);
            $buyer = $this->makeUser(['invite_user_id' => $inviter->id]);
            $order = new Order(['total_amount' => 10000]);
            (new OrderService($order))->setInvite($buyer);
            $this->assertSame($expected * 100, (int)$order->commission_balance);
            $this->getJson('/api/v1/user/invite/fetch', $this->headersFor($inviter))
                ->assertOk()->assertJsonPath('data.stat.3', $expected);
        }
    }

    public function testCategoryListOmitsDraftsDuplicatesAndOtherLanguages(): void
    {
        foreach ([['fa','A',1], ['fa','A',1], ['fa','B',0], ['en','C',1]] as [$language,$category,$show]) {
            $article = Knowledge::create(compact('language', 'category', 'show') + ['title' => 'Help', 'body' => 'test']);
            if (!$show) $draft = $article->id;
        }
        $this->withHeaders($this->headersFor($this->makeUser()));
        $this->getJson('/api/v1/user/knowledge/getCategory?language=fa')->assertOk()->assertExactJson(['data' => ['A']]);
        $this->getJson('/api/v1/user/knowledge/fetch?id=' . $draft)->assertNotFound();
        $this->getJson('/api/v1/user/knowledge/fetch?id=999')->assertNotFound();
    }

    public function testIncompleteAndNestedArticleSections(): void
    {
        $body = 'before<!--access start-->private<!--access start-->nested<!--access end-->hidden<!--access end-->after<!--access start-->tail';
        $article = Knowledge::create(['language' => 'fa', 'category' => 'A', 'show' => 1, 'title' => 'Help', 'body' => $body]);
        $url = '/api/v1/user/knowledge/fetch?id=' . $article->id;
        $visible = $this->getJson($url, $this->headersFor($this->makeUser(['transfer_enable' => 0])))->assertOk()->json('data.body');
        foreach (['before', 'after'] as $word) $this->assertStringContainsString($word, $visible);
        foreach (['private', 'nested', 'hidden', 'tail'] as $word) $this->assertStringNotContainsString($word, $visible);
        $this->getJson($url, $this->headersFor($this->makeActiveUser($this->makePlan())))->assertOk()->assertJsonPath('data.body', $body);
    }

    public function testLocationTimeoutDoesNotFailTicketOrPreventAdminNotification(): void
    {
        config(['v2board.telegram_bot_enable' => 1, 'v2board.ticket_status' => 0]);
        Queue::fake();
        $this->makeUser(['is_admin' => 1, 'telegram_id' => 321]);
        Http::fake(function () {
            throw new ConnectionException('timeout');
        });
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->postJson('/api/v1/user/ticket/save', [
            'subject' => 'Help', 'message' => 'Details', 'level' => 1,
        ], $this->headersFor($this->makeUser()))->assertOk();
        $this->assertSame(1, Ticket::count());
        $this->assertSame(1, TicketMessage::count());
        Queue::assertPushed(SendTelegramJob::class, 1);
    }

    public function testReplyToEmptyThreadAcceptsZeroAndSkipsLocationWhenBotDisabled(): void
    {
        config(['v2board.telegram_bot_enable' => 0]);
        Http::fake();
        $user = $this->makeUser();
        $ticket = Ticket::create(['user_id' => $user->id, 'level' => 0, 'subject' => 'Help']);
        $this->withHeaders($this->headersFor($user));
        $this->postJson('/api/v1/user/ticket/reply', ['id' => $ticket->id, 'message' => '0'])->assertOk();
        $this->assertSame('0', TicketMessage::first()->message);
        $this->postJson('/api/v1/user/ticket/reply', ['id' => $ticket->id, 'message' => 'retry'])->assertStatus(500);
        $this->assertSame(1, TicketMessage::count());
        Http::assertNothingSent();
    }

    public function testReplyFailureRollsBackNewMessageAndAllowsRetry(): void
    {
        config(['v2board.telegram_bot_enable' => 0]);
        $user = $this->makeUser();
        $ticket = Ticket::create(['user_id' => $user->id, 'level' => 1, 'subject' => 'Help', 'reply_status' => 1]);
        $this->withHeaders($this->headersFor($user));
        $payload = ['id' => $ticket->id, 'message' => 'Details'];
        DB::statement("CREATE TRIGGER reject_reply BEFORE UPDATE OF reply_status ON v2_ticket
            BEGIN SELECT RAISE(ABORT, 'update failed'); END");
        $this->postJson('/api/v1/user/ticket/reply', $payload)->assertStatus(500);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, TicketMessage::count());
        DB::statement('DROP TRIGGER reject_reply');
        $this->postJson('/api/v1/user/ticket/reply', $payload)->assertOk();
        $this->assertSame(1, TicketMessage::count());
        $this->assertSame(0, (int)$ticket->fresh()->reply_status);
    }
}
