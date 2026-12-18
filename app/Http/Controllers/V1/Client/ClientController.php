<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\General;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\ClashMeta;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Morilog\Jalali\Jalalian;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function subscribe(Request $request)
    {
        $flag = $request->input('flag')
            ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $flag = strtolower($flag);
        $user = $request->user;

        $userService = new UserService();
        if (!$userService->isAvailable($user)) {
            return response('اشتراک شما منقضی شده یا غیرفعال است.', 403);
        }

        $serverService = new ServerService();
        $servers = $serverService->getAvailableServers($user);
        // Node IPs in place of host names when the panel says so: clients
        // then never look a node up in plain DNS before their tunnel is up.
        $servers = \App\Services\NodeAddressResolver::apply($servers);

        if (!$flag) {
            $class = new General($user, $servers);
            return $class->handle();
        }

        // Hiddify detection (sing-box core, separate template) - must precede 'sing'
        if (strpos($flag, 'hiddify') !== false) {
            $class = new \App\Protocols\Hiddify\Hiddify($user, $servers);
            return $class->handle();
        }

        // Singbox detection (check first to avoid unnecessary protocol loop)
        if (strpos($flag, 'sing') !== false) {
            $version = null;
            if (preg_match('/sing-box[\s\/]+([0-9.]+)/i', $flag, $matches)) {
                $version = $matches[1];
            }
            if (!is_null($version) && version_compare($version, '1.12.0', '>=')) {
                $class = new Singbox($user, $servers);
            } else {
                $class = new SingboxOld($user, $servers);
            }
            return $class->handle();
        }

        // Other protocols
        $this->setSubscribeInfoToServers($servers, $user);
        static $protocolMap = null;
        if ($protocolMap === null) {
            $protocolMap = [];
            foreach (array_reverse(glob(app_path('Protocols') . '/*.php') ?: []) as $file) {
                $className = 'App\\Protocols\\' . basename($file, '.php');
                if (class_exists($className)) {
                    $vars = get_class_vars($className);
                    if (isset($vars['flag']) && is_string($vars['flag']) && $vars['flag'] !== '') {
                        $protocolMap[] = [$vars['flag'], $className];
                    }
                }
            }
        }
        foreach ($protocolMap as [$protoFlag, $className]) {
            if (strpos($flag, $protoFlag) !== false) {
                $class = new $className($user, $servers);
                return $class->handle();
            }
        }

        // Fallback
        $class = new General($user, $servers);
        return $class->handle();
    }

    private function setSubscribeInfoToServers(&$servers, $user)
    {
        if (!isset($servers[0])) return;
        if (!(int)config('v2board.show_info_to_server_enable', 0)) return;

        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? Jalalian::forge($user['expired_at'])->format('Y-m-d') : 'نامعلوم';
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);

        array_unshift($servers, array_merge($servers[0], [
            'name' => "تاریخ：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "روزهای باقی‌مانده تا بازنشانی بعدی：{$resetDay}",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "ترافیک：{$remainingTraffic}",
        ]));
    }
}
