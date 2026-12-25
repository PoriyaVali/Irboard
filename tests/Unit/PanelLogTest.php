<?php

namespace Tests\Unit;

use App\Logging\MysqlLoggerHandler;
use PHPUnit\Framework\TestCase;

/** What a request sent is noted in the panel's log, in a column of 64 KB. */
class PanelLogTest extends TestCase
{
    public function testWhatFitsIsNotedAsItIs()
    {
        $sent = ['name' => 'پاپ', 'text' => str_repeat('x', 40000), 'ids' => [1, 2]];
        $this->assertSame($sent, json_decode(MysqlLoggerHandler::fitting($sent), true));
        $this->assertSame('[]', MysqlLoggerHandler::fitting([]));
    }

    public function testOfAnOverlongTextTheBeginningIsNotedAndTheRestIsThere()
    {
        $long = str_repeat('سلام', 20000);
        $noted = json_decode(MysqlLoggerHandler::fitting(['id' => 7, 'about' => ['text' => $long, 'short' => 'yes']]), true);
        $this->assertSame([7, 'yes'], [$noted['id'], $noted['about']['short']]);
        $this->assertSame(str_repeat('سلام', 25) . '… (160000 bytes)', $noted['about']['text']);
    }

    public function testAnEndlessListIsOnlyCounted()
    {
        $noted = MysqlLoggerHandler::fitting(['ids' => range(1, 50000)]);
        $this->assertLessThan(100, strlen($noted));
        $this->assertStringContainsString('bytes', $noted);
    }
}
