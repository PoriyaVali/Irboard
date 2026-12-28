<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

class AdminRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            // Config
            $router->get ('/config/fetch', 'V1\\Admin\\ConfigController@fetch');
            $router->post('/config/save', 'V1\\Admin\\ConfigController@save');
            $router->get ('/config/getEmailTemplate', 'V1\\Admin\\ConfigController@getEmailTemplate');
            $router->get ('/config/getThemeTemplate', 'V1\\Admin\\ConfigController@getThemeTemplate');
            $router->post('/config/setTelegramWebhook', 'V1\\Admin\\ConfigController@setTelegramWebhook');
            $router->post('/config/testSendMail', 'V1\\Admin\\ConfigController@testSendMail');
            // Staff list (admins & staff popup)
            $router->get ('/staff/list', 'V1\\Admin\\StaffController@list');
            $router->get ('/staff/tree', 'V1\\Admin\\StaffController@tree');
            $router->get ('/staff/users', 'V1\\Admin\\StaffController@users');
            // Bot Settings
            $router->get ('/botSetting/fetch', 'V1\\Admin\\BotSettingController@fetch');
            $router->post('/botSetting/save', 'V1\\Admin\\BotSettingController@save');
            $router->get ('/exchange-rate/current', 'V1\Admin\ExchangeRateAdminController@current');
            $router->post('/exchange-rate/refresh', 'V1\Admin\ExchangeRateAdminController@refresh');
            // Plan
            $router->get ('/plan/custom/fetch', 'V1\\Admin\\CustomPlanController@fetch');
            $router->post('/plan/custom/preview', 'V1\\Admin\\CustomPlanController@preview');
            $router->post('/plan/custom/save', 'V1\\Admin\\CustomPlanController@save');
            $router->get ('/plan/fetch', 'V1\\Admin\\PlanController@fetch');
            $router->post('/plan/save', 'V1\\Admin\\PlanController@save');
            $router->post('/plan/drop', 'V1\\Admin\\PlanController@drop');
            $router->post('/plan/update', 'V1\\Admin\\PlanController@update');
            $router->post('/plan/sort', 'V1\\Admin\\PlanController@sort');
            // Server
            $router->get('/server/protocols', 'V1\\Admin\\Server\\ProtocolCatalogController@fetch');
            $router->post('/server/ssr/save', 'V1\\Admin\\Server\\SsrController@save');
            $router->post('/server/ssr/update', 'V1\\Admin\\Server\\SsrController@update');
            $router->post('/server/ssr/copy', 'V1\\Admin\\Server\\SsrController@copy');
            $router->post('/server/ssr/drop', 'V1\\Admin\\Server\\SsrController@drop');
            $router->post('/server/socks5/save', 'V1\\Admin\\Server\\Socks5Controller@save');
            $router->post('/server/socks5/update', 'V1\\Admin\\Server\\Socks5Controller@update');
            $router->post('/server/socks5/copy', 'V1\\Admin\\Server\\Socks5Controller@copy');
            $router->post('/server/socks5/drop', 'V1\\Admin\\Server\\Socks5Controller@drop');
            $router->post('/server/http/save', 'V1\\Admin\\Server\\HttpController@save');
            $router->post('/server/http/update', 'V1\\Admin\\Server\\HttpController@update');
            $router->post('/server/http/copy', 'V1\\Admin\\Server\\HttpController@copy');
            $router->post('/server/http/drop', 'V1\\Admin\\Server\\HttpController@drop');
            $router->post('/server/snell/save', 'V1\\Admin\\Server\\SnellController@save');
            $router->post('/server/snell/update', 'V1\\Admin\\Server\\SnellController@update');
            $router->post('/server/snell/copy', 'V1\\Admin\\Server\\SnellController@copy');
            $router->post('/server/snell/drop', 'V1\\Admin\\Server\\SnellController@drop');
            $router->post('/server/wireguard/save', 'V1\\Admin\\Server\\WireguardController@save');
            $router->post('/server/wireguard/update', 'V1\\Admin\\Server\\WireguardController@update');
            $router->post('/server/wireguard/copy', 'V1\\Admin\\Server\\WireguardController@copy');
            $router->post('/server/wireguard/drop', 'V1\\Admin\\Server\\WireguardController@drop');
            $router->post('/server/shadowquic/save', 'V1\\Admin\\Server\\ShadowquicController@save');
            $router->post('/server/shadowquic/update', 'V1\\Admin\\Server\\ShadowquicController@update');
            $router->post('/server/shadowquic/copy', 'V1\\Admin\\Server\\ShadowquicController@copy');
            $router->post('/server/shadowquic/drop', 'V1\\Admin\\Server\\ShadowquicController@drop');
            $router->post('/server/gostrelay/save', 'V1\\Admin\\Server\\GostrelayController@save');
            $router->post('/server/gostrelay/update', 'V1\\Admin\\Server\\GostrelayController@update');
            $router->post('/server/gostrelay/copy', 'V1\\Admin\\Server\\GostrelayController@copy');
            $router->post('/server/gostrelay/drop', 'V1\\Admin\\Server\\GostrelayController@drop');
            $router->post('/server/ssh/save', 'V1\\Admin\\Server\\SshController@save');
            $router->post('/server/ssh/update', 'V1\\Admin\\Server\\SshController@update');
            $router->post('/server/ssh/copy', 'V1\\Admin\\Server\\SshController@copy');
            $router->post('/server/ssh/drop', 'V1\\Admin\\Server\\SshController@drop');
            $router->post('/server/mieru/save', 'V1\\Admin\\Server\\MieruController@save');
            $router->post('/server/mieru/update', 'V1\\Admin\\Server\\MieruController@update');
            $router->post('/server/mieru/copy', 'V1\\Admin\\Server\\MieruController@copy');
            $router->post('/server/mieru/drop', 'V1\\Admin\\Server\\MieruController@drop');
            $router->post('/server/sudoku/save', 'V1\\Admin\\Server\\SudokuController@save');
            $router->post('/server/sudoku/update', 'V1\\Admin\\Server\\SudokuController@update');
            $router->post('/server/sudoku/copy', 'V1\\Admin\\Server\\SudokuController@copy');
            $router->post('/server/sudoku/drop', 'V1\\Admin\\Server\\SudokuController@drop');
            $router->post('/server/masque/save', 'V1\\Admin\\Server\\MasqueController@save');
            $router->post('/server/masque/update', 'V1\\Admin\\Server\\MasqueController@update');
            $router->post('/server/masque/copy', 'V1\\Admin\\Server\\MasqueController@copy');
            $router->post('/server/masque/drop', 'V1\\Admin\\Server\\MasqueController@drop');
            $router->post('/server/openvpn/save', 'V1\\Admin\\Server\\OpenvpnController@save');
            $router->post('/server/openvpn/update', 'V1\\Admin\\Server\\OpenvpnController@update');
            $router->post('/server/openvpn/copy', 'V1\\Admin\\Server\\OpenvpnController@copy');
            $router->post('/server/openvpn/drop', 'V1\\Admin\\Server\\OpenvpnController@drop');
            $router->post('/server/tailscale/save', 'V1\\Admin\\Server\\TailscaleController@save');
            $router->post('/server/tailscale/update', 'V1\\Admin\\Server\\TailscaleController@update');
            $router->post('/server/tailscale/copy', 'V1\\Admin\\Server\\TailscaleController@copy');
            $router->post('/server/tailscale/drop', 'V1\\Admin\\Server\\TailscaleController@drop');
            $router->post('/server/zerotier/save', 'V1\\Admin\\Server\\ZerotierController@save');
            $router->post('/server/zerotier/update', 'V1\\Admin\\Server\\ZerotierController@update');
            $router->post('/server/zerotier/copy', 'V1\\Admin\\Server\\ZerotierController@copy');
            $router->post('/server/zerotier/drop', 'V1\\Admin\\Server\\ZerotierController@drop');
            $router->post('/server/easytier/save', 'V1\\Admin\\Server\\EasytierController@save');
            $router->post('/server/easytier/update', 'V1\\Admin\\Server\\EasytierController@update');
            $router->post('/server/easytier/copy', 'V1\\Admin\\Server\\EasytierController@copy');
            $router->post('/server/easytier/drop', 'V1\\Admin\\Server\\EasytierController@drop');
            $router->get ('/server/group/fetch', 'V1\\Admin\\Server\\GroupController@fetch');
            $router->post('/server/group/save', 'V1\\Admin\\Server\\GroupController@save');
            $router->post('/server/group/drop', 'V1\\Admin\\Server\\GroupController@drop');
            $router->get ('/server/route/fetch', 'V1\\Admin\\Server\\RouteController@fetch');
            $router->post('/server/route/save', 'V1\\Admin\\Server\\RouteController@save');
            $router->post('/server/route/drop', 'V1\\Admin\\Server\\RouteController@drop');
            $router->get ('/server/manage/getNodes', 'V1\\Admin\\Server\\ManageController@getNodes');
            $router->post('/server/manage/sort', 'V1\\Admin\\Server\\ManageController@sort');
            $router->group([
                'prefix' => 'server/trojan'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\TrojanController@save');
                $router->post('drop', 'V1\\Admin\\Server\\TrojanController@drop');
                $router->post('update', 'V1\\Admin\\Server\\TrojanController@update');
                $router->post('copy', 'V1\\Admin\\Server\\TrojanController@copy');
            });
            $router->group([
                'prefix' => 'server/vmess'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\VmessController@save');
                $router->post('drop', 'V1\\Admin\\Server\\VmessController@drop');
                $router->post('update', 'V1\\Admin\\Server\\VmessController@update');
                $router->post('copy', 'V1\\Admin\\Server\\VmessController@copy');
            });
            $router->group([
                'prefix' => 'server/shadowsocks'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\ShadowsocksController@save');
                $router->post('drop', 'V1\\Admin\\Server\\ShadowsocksController@drop');
                $router->post('update', 'V1\\Admin\\Server\\ShadowsocksController@update');
                $router->post('copy', 'V1\\Admin\\Server\\ShadowsocksController@copy');
            });
            $router->group([
                'prefix' => 'server/tuic'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\TuicController@save');
                $router->post('drop', 'V1\\Admin\\Server\\TuicController@drop');
                $router->post('update', 'V1\\Admin\\Server\\TuicController@update');
                $router->post('copy', 'V1\\Admin\\Server\\TuicController@copy');
            });
            $router->group([
                'prefix' => 'server/hysteria'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\HysteriaController@save');
                $router->post('drop', 'V1\\Admin\\Server\\HysteriaController@drop');
                $router->post('update', 'V1\\Admin\\Server\\HysteriaController@update');
                $router->post('copy', 'V1\\Admin\\Server\\HysteriaController@copy');
            });
            $router->group([
                'prefix' => 'server/vless'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\VlessController@save');
                $router->post('drop', 'V1\\Admin\\Server\\VlessController@drop');
                $router->post('update', 'V1\\Admin\\Server\\VlessController@update');
                $router->post('copy', 'V1\\Admin\\Server\\VlessController@copy');
            });
            $router->group([
                'prefix' => 'server/anytls'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\AnyTLSController@save');
                $router->post('drop', 'V1\\Admin\\Server\\AnyTLSController@drop');
                $router->post('update', 'V1\\Admin\\Server\\AnyTLSController@update');
                $router->post('copy', 'V1\\Admin\\Server\\AnyTLSController@copy');
            });
            $router->group([
                'prefix' => 'server/mdns'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\MdnsController@save');
                $router->post('drop', 'V1\\Admin\\Server\\MdnsController@drop');
                $router->post('update', 'V1\\Admin\\Server\\MdnsController@update');
                $router->post('copy', 'V1\\Admin\\Server\\MdnsController@copy');
            });
            $router->group([
                'prefix' => 'server/trusttunnel'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\TrusttunnelController@save');
                $router->post('drop', 'V1\\Admin\\Server\\TrusttunnelController@drop');
                $router->post('update', 'V1\\Admin\\Server\\TrusttunnelController@update');
                $router->post('copy', 'V1\\Admin\\Server\\TrusttunnelController@copy');
            });
            $router->group([
                'prefix' => 'server/v2node'
            ], function ($router) {
                $router->post('save', 'V1\\Admin\\Server\\V2nodeController@save');
                $router->post('drop', 'V1\\Admin\\Server\\V2nodeController@drop');
                $router->post('update', 'V1\\Admin\\Server\\V2nodeController@update');
                $router->post('copy', 'V1\\Admin\\Server\\V2nodeController@copy');
            });
            // Order
            $router->get ('/order/fetch', 'V1\\Admin\\OrderController@fetch');
            $router->post('/order/update', 'V1\\Admin\\OrderController@update');
            $router->post('/order/assign', 'V1\\Admin\\OrderController@assign');
            $router->post('/order/paid', 'V1\\Admin\\OrderController@paid');
            $router->post('/order/cancel', 'V1\\Admin\\OrderController@cancel');
            $router->post('/order/detail', 'V1\\Admin\\OrderController@detail');
            // Digital goods (ProductOrderService)
            $router->get ('/product/fetch', 'V1\\Admin\\ProductController@fetch');
            $router->post('/product/save', 'V1\\Admin\\ProductController@save');
            $router->post('/product/drop', 'V1\\Admin\\ProductController@drop');
            $router->get ('/product/items', 'V1\\Admin\\ProductController@items');
            $router->post('/product/import', 'V1\\Admin\\ProductController@import');
            $router->post('/product/item/update', 'V1\\Admin\\ProductController@itemUpdate');
            $router->post('/product/item/drop', 'V1\\Admin\\ProductController@itemDrop');
            $router->get ('/product/deliveries', 'V1\\Admin\\ProductController@deliveries');
            $router->post('/product/deliver', 'V1\\Admin\\ProductController@deliver');
            // Music (MusicLibrary, MusicUploads)
            $router->get ('/music/fetch', 'V1\\Admin\\MusicController@fetch');
            $router->get ('/music/stats', 'V1\\Admin\\MusicController@stats');
            $router->post('/music/settings', 'V1\\Admin\\MusicController@settings');
            $router->post('/music/section/save', 'V1\\Admin\\MusicController@sectionSave');
            $router->post('/music/section/drop', 'V1\\Admin\\MusicController@sectionDrop');
            $router->post('/music/section/sort', 'V1\\Admin\\MusicController@sectionSort');
            $router->post('/music/section/tracks', 'V1\\Admin\\MusicController@sectionTracks');
            $router->post('/music/track/save', 'V1\\Admin\\MusicController@trackSave');
            $router->post('/music/track/stream', 'V1\\Admin\\MusicController@trackStream');
            $router->post('/music/track/probe', 'V1\\Admin\\MusicController@trackProbe');
            $router->post('/music/track/change', 'V1\\Admin\\MusicController@trackChange');
            $router->post('/music/track/drop', 'V1\\Admin\\MusicController@trackDrop');
            $router->post('/music/upload/begin', 'V1\\Admin\\MusicController@uploadBegin');
            $router->post('/music/upload/piece', 'V1\\Admin\\MusicController@uploadPiece');
            $router->post('/music/upload/finish', 'V1\\Admin\\MusicController@uploadFinish');
            $router->post('/music/upload/cancel', 'V1\\Admin\\MusicController@uploadCancel');
            // The agents that fetch songs and apps (Services/Agent)
            $router->get ('/agent/fetch', 'V1\\Admin\\AgentController@fetch');
            $router->get ('/agent/items', 'V1\\Admin\\AgentController@items');
            $router->post('/agent/settings', 'V1\\Admin\\AgentController@settings');
            $router->get ('/agent/model', 'V1\\Admin\\AgentController@modelStatus');
            $router->post('/agent/model', 'V1\\Admin\\AgentController@modelUpdate');
            $router->post('/agent/source/save', 'V1\\Admin\\AgentController@sourceSave');
            $router->post('/agent/source/drop', 'V1\\Admin\\AgentController@sourceDrop');
            $router->post('/agent/source/run', 'V1\\Admin\\AgentController@sourceRun');
            $router->post('/agent/source/test', 'V1\\Admin\\AgentController@sourceTest');
            $router->post('/agent/item/accept', 'V1\\Admin\\AgentController@itemAccept');
            $router->post('/agent/item/refuse', 'V1\\Admin\\AgentController@itemRefuse');
            $router->post('/agent/item/again', 'V1\\Admin\\AgentController@itemAgain');
            // User
            $router->get ('/user/fetch', 'V1\\Admin\\UserController@fetch');
            $router->post('/user/update', 'V1\\Admin\\UserController@update');
            $router->get ('/user/getUserInfoById', 'V1\\Admin\\UserController@getUserInfoById');
            $router->post('/user/generate', 'V1\\Admin\\UserController@generate');
            $router->post('/user/dumpCSV', 'V1\\Admin\\UserController@dumpCSV');
            $router->post('/user/sendMail', 'V1\\Admin\\UserController@sendMail');
            $router->post('/user/ban', 'V1\\Admin\\UserController@ban');
            $router->post('/user/resetSecret', 'V1\\Admin\\UserController@resetSecret');
            $router->post('/user/delUser', 'V1\\Admin\\UserController@delUser');
            $router->post('/user/deleteReservedPlan', 'V1\\Admin\\UserController@deleteReservedPlan');
            // Loyalty points of one account: history and a recorded correction
            $router->get ('/user/loyalty/fetch', 'V1\\Admin\\LoyaltyController@fetch');
            $router->post('/user/loyalty/adjust', 'V1\\Admin\\LoyaltyController@adjust');
            // Extra access groups granted on top of the one the plan gives
            $router->get ('/user/group/fetch', 'V1\\Admin\\UserGroupController@fetch');
            $router->post('/user/group/save', 'V1\\Admin\\UserGroupController@save');
            // Which devices an account has been used from, and which devices
            // are behind more than one account.
            $router->get ('/device-identity/fetch', 'V1\\Admin\\DeviceIdentityAdminController@fetch');
            $router->get ('/device-identity/shared', 'V1\\Admin\\DeviceIdentityAdminController@shared');
            $router->get ('/device-identity/lookup', 'V1\\Admin\\DeviceIdentityAdminController@lookup');
            $router->get ('/device-identity/networks', 'V1\\Admin\\DeviceIdentityAdminController@networks');
            // Phase 2, and deliberately POST: these change accounts. `ban` takes
            // an explicit list of user ids rather than a hash, so one shared
            // hash can never ban people the admin did not look at.
            $router->post('/device-identity/ban', 'V1\\Admin\\DeviceIdentityAdminController@ban');
            $router->post('/device-identity/revert', 'V1\\Admin\\DeviceIdentityAdminController@revert');
            $router->post('/device-identity/forget', 'V1\\Admin\\DeviceIdentityAdminController@forget');
            $router->get ('/device-identity/bans', 'V1\\Admin\\DeviceIdentityAdminController@bans');
            // Pricing for groups sold as metered add-ons
            $router->get ('/group-pricing/fetch', 'V1\\Admin\\GroupPricingController@fetch');
            $router->post('/group-pricing/save', 'V1\\Admin\\GroupPricingController@save');
            $router->get ('/group-pricing/usage', 'V1\\Admin\\GroupPricingController@usage');
            // Card Payment Routes
            $router->get ('/card-payment/list', 'V1\\Admin\\CardPaymentController@list');
            $router->get ('/card-payment/detail', 'V1\\Admin\\CardPaymentController@detail');
            $router->get ('/card-payment/receipt', 'V1\\Admin\\CardPaymentController@receipt');
            $router->post('/card-payment/verify-full', 'V1\\Admin\\CardPaymentController@verifyFull');
            $router->post('/card-payment/verify-different', 'V1\\Admin\\CardPaymentController@verifyDifferent');
            $router->post('/card-payment/reject', 'V1\\Admin\\CardPaymentController@reject');
            $router->get ('/card-payment/stats', 'V1\\Admin\\CardPaymentController@stats');
            // Server Traffic
            $router->get ('/server-traffic/top15', 'V1\\Admin\\ServerTrafficController@top15');
            $router->get ('/server-traffic/top-users', 'V1\\Admin\\ServerTrafficController@topUsers');
            $router->post('/user/allDel', 'V1\\Admin\\UserController@allDel');
            $router->post('/user/setInviteUser', 'V1\\Admin\\UserController@setInviteUser');
            // Stat
            $router->get ('/stat/getStat', 'V1\\Admin\\StatController@getStat');
            $router->get ('/stat/getOverride', 'V1\\Admin\\StatController@getOverride');
            $router->get ('/stat/getServerLastRank', 'V1\\Admin\\StatController@getServerLastRank');
            $router->get ('/stat/getServerTodayRank', 'V1\\Admin\\StatController@getServerTodayRank');
            $router->get ('/stat/getUserLastRank', 'V1\\Admin\\StatController@getUserLastRank');
            $router->get ('/stat/getUserTodayRank', 'V1\\Admin\\StatController@getUserTodayRank');
            $router->get ('/stat/getOrder', 'V1\\Admin\\StatController@getOrder');
            $router->get ('/stat/getStatUser', 'V1\\Admin\\StatController@getStatUser');
            $router->get ('/stat/getRanking', 'V1\\Admin\\StatController@getRanking');
            $router->get ('/stat/getStatRecord', 'V1\\Admin\\StatController@getStatRecord');
            // Notice
            $router->get ('/notice/fetch', 'V1\\Admin\\NoticeController@fetch');
            $router->post('/notice/save', 'V1\\Admin\\NoticeController@save');
            $router->post('/notice/update', 'V1\\Admin\\NoticeController@update');
            $router->post('/notice/drop', 'V1\\Admin\\NoticeController@drop');
            $router->post('/notice/show', 'V1\\Admin\\NoticeController@show');
            // Ticket
            $router->get ('/ticket/fetch', 'V1\\Admin\\TicketController@fetch');
            $router->post('/ticket/reply', 'V1\\Admin\\TicketController@reply');
            $router->post('/ticket/close', 'V1\\Admin\\TicketController@close');
            // Coupon
            $router->get ('/coupon/fetch', 'V1\\Admin\\CouponController@fetch');
            $router->post('/coupon/generate', 'V1\\Admin\\CouponController@generate');
            $router->post('/coupon/drop', 'V1\\Admin\\CouponController@drop');
            $router->post('/coupon/show', 'V1\\Admin\\CouponController@show');
            // Giftcard
            $router->get ('/giftcard/fetch', 'V1\\Admin\\GiftcardController@fetch');
            $router->post('/giftcard/generate', 'V1\\Admin\\GiftcardController@generate');
            $router->post('/giftcard/drop', 'V1\\Admin\\GiftcardController@drop');
            // Knowledge
            $router->get ('/knowledge/fetch', 'V1\\Admin\\KnowledgeController@fetch');
            $router->get ('/knowledge/getCategory', 'V1\\Admin\\KnowledgeController@getCategory');
            $router->post('/knowledge/save', 'V1\\Admin\\KnowledgeController@save');
            $router->post('/knowledge/show', 'V1\\Admin\\KnowledgeController@show');
            $router->post('/knowledge/drop', 'V1\\Admin\\KnowledgeController@drop');
            $router->post('/knowledge/sort', 'V1\\Admin\\KnowledgeController@sort');
            // Payment
            $router->get ('/payment/fetch', 'V1\\Admin\\PaymentController@fetch');
            $router->get ('/payment/getPaymentMethods', 'V1\\Admin\\PaymentController@getPaymentMethods');
            $router->post('/payment/getPaymentForm', 'V1\\Admin\\PaymentController@getPaymentForm');
            $router->post('/payment/save', 'V1\\Admin\\PaymentController@save');
            $router->post('/payment/drop', 'V1\\Admin\\PaymentController@drop');
            $router->post('/payment/show', 'V1\\Admin\\PaymentController@show');
            $router->post('/payment/sort', 'V1\\Admin\\PaymentController@sort');
            // System
            $router->get ('/system/getSystemStatus', 'V1\\Admin\\SystemController@getSystemStatus');
            $router->get ('/system/getQueueStats', 'V1\\Admin\\SystemController@getQueueStats');
            $router->get ('/system/getQueueWorkload', 'V1\\Admin\\SystemController@getQueueWorkload');
            $router->get ('/system/getQueueMasters', '\\Laravel\\Horizon\\Http\\Controllers\\MasterSupervisorController@index');
            $router->get ('/system/getSystemLog', 'V1\\Admin\\SystemController@getSystemLog');
            $router->get ('/system/getNodePorts', 'V1\\Admin\\SystemController@getNodePorts');
            // Theme
            $router->get ('/theme/getThemes', 'V1\\Admin\\ThemeController@getThemes');
            $router->post('/theme/saveThemeConfig', 'V1\\Admin\\ThemeController@saveThemeConfig');
            $router->post('/theme/getThemeConfig', 'V1\\Admin\\ThemeController@getThemeConfig');
        });
    }
}
