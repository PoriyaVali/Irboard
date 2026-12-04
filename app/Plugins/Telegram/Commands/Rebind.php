<?php

namespace App\Plugins\Telegram\Commands;

class Rebind extends Bind
{
    public $command = '/rebind';
    public $description = 'اتصال مجدد اکانت تلگرام به وب‌سایت';
    protected bool $acceptPermanentToken = true;
}
