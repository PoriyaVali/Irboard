<?php

namespace Tests\Feature;

use App\Services\Telegram\TelegramOrderService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TelegramErrorTextTest extends TestCase
{
    private function reason(\Throwable $e): string
    {
        $method = new \ReflectionMethod(TelegramOrderService::class, 'reason');
        $method->setAccessible(true);
        return $method->invoke(null, $e, 'fallback');
    }

    public function testThePanelsOwnRefusalReachesTheCustomer(): void
    {
        $this->assertSame('این پلن فروخته نمی‌شود', $this->reason(new HttpException(500, 'این پلن فروخته نمی‌شود')));
    }

    public function testInternalErrorsStayOutOfTheCustomersChat(): void
    {
        $leak = 'SQLSTATE[HY000] [1045] Access denied for user irboard@10.0.0.5';
        $this->assertSame('fallback', $this->reason(new \RuntimeException($leak)));
        $this->assertSame('fallback', $this->reason(new HttpException(500, '')));
    }
}
