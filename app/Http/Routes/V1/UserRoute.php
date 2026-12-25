<?php
namespace App\Http\Routes\V1;

use Illuminate\Contracts\Routing\Registrar;

class UserRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user'
        ], function ($router) {
            // User
            $router->get ('/reserved', 'V1\User\UserController@getReservedPlans');
            $router->get ('/unbindTelegram', 'V1\\User\\UserController@unbindTelegram');
            $router->get ('/resetSecurity', 'V1\\User\\UserController@resetSecurity');
            $router->get ('/info', 'V1\\User\\UserController@info');
            $router->post('/newPeriod', 'V1\\User\\UserController@newPeriod');
            $router->post('/redeemgiftcard', 'V1\\User\\UserController@redeemgiftcard');
            $router->post('/changePassword', 'V1\\User\\UserController@changePassword');
            $router->post('/update', 'V1\\User\\UserController@update');
            $router->get ('/getSubscribe', 'V1\\User\\UserController@getSubscribe');
            $router->get ('/getStat', 'V1\\User\\UserController@getStat');
            $router->get ('/checkLogin', 'V1\\User\\UserController@checkLogin');
            $router->post('/transfer', 'V1\\User\\UserController@transfer');
            $router->post('/getQuickLoginUrl', 'V1\\User\\UserController@getQuickLoginUrl');
            $router->get ('/getActiveSession', 'V1\\User\\UserController@getActiveSession');
            $router->post('/removeActiveSession', 'V1\\User\\UserController@removeActiveSession');
            // Order
            $router->post('/order/save', 'V1\\User\\OrderController@save');
            $router->post('/order/saveGift', 'V1\\User\\OrderController@saveGift');
            $router->post('/order/saveCustom', 'V1\\User\\CustomPlanController@save');
            $router->post('/order/saveCustomGift', 'V1\\User\\CustomPlanController@saveGift');
            $router->post('/order/checkout', 'V1\\User\\OrderController@checkout');
            $router->get ('/order/check', 'V1\\User\\OrderController@check');
            $router->get ('/order/detail', 'V1\\User\\OrderController@detail');
            $router->get ('/order/fetch', 'V1\\User\\OrderController@fetch');
            $router->get ('/order/getPaymentMethod', 'V1\\User\\OrderController@getPaymentMethod');
            $router->post('/order/cancel', 'V1\\User\\OrderController@cancel');
            // Digital goods (ProductOrderService)
            $router->get ('/product/fetch', 'V1\\User\\ProductController@fetch');
            $router->post('/product/order', 'V1\\User\\ProductController@order');
            $router->get ('/product/purchases', 'V1\\User\\ProductController@purchases');
            $router->get ('/product/delivery', 'V1\\User\\ProductController@delivery');
            // Music (MusicLibrary, MusicUsage)
            $router->get ('/music/fetch', 'V1\\User\\MusicController@fetch');
            $router->get ('/music/lyrics', 'V1\\User\\MusicController@lyrics');
            $router->post('/music/download', 'V1\\User\\MusicController@download');
            $router->post('/music/played', 'V1\\User\\MusicController@played');
            $router->post('/music/like', 'V1\\User\\MusicController@like');
            // Plan
            $router->get ('/plan/fetch', 'V1\\User\\PlanController@fetch');
            $router->get ('/plan/custom', 'V1\\User\\CustomPlanController@catalogue');
            $router->post('/plan/custom/quote', 'V1\\User\\CustomPlanController@quote');
            // Metered add-on tiers the customer switches on for themselves.
            // The user is always taken from the session, never from the request.
            $router->get ('/addon/list', 'V1\\User\\AddonController@list');
            $router->post('/addon/enable', 'V1\\User\\AddonController@enable');
            $router->post('/addon/disable', 'V1\\User\\AddonController@disable');
            $router->get ('/addon/usage', 'V1\\User\\AddonController@usage');
            // Loyalty points (LoyaltyService): the account is the session's.
            $router->get ('/loyalty/info', 'V1\\User\\LoyaltyController@info');
            $router->get ('/loyalty/history', 'V1\\User\\LoyaltyController@history');
            $router->post('/loyalty/redeem', 'V1\\User\\LoyaltyController@redeem');
            $router->post('/loyalty/pay', 'V1\\User\\LoyaltyController@pay');
            $router->post('/loyalty/unpay', 'V1\\User\\LoyaltyController@unpay');
            // Invite
            $router->get ('/invite/save', 'V1\\User\\InviteController@save');
            $router->get ('/invite/fetch', 'V1\\User\\InviteController@fetch');
            $router->get ('/invite/details', 'V1\\User\\InviteController@details');
            // Notice
            $router->get ('/notice/fetch', 'V1\\User\\NoticeController@fetch');
            // Ticket
            $router->post('/ticket/reply', 'V1\\User\\TicketController@reply');
            $router->post('/ticket/close', 'V1\\User\\TicketController@close');
            $router->post('/ticket/save', 'V1\\User\\TicketController@save');
            $router->get ('/ticket/fetch', 'V1\\User\\TicketController@fetch');
            $router->post('/ticket/withdraw', 'V1\\User\\TicketController@withdraw');
            // Server
            $router->get ('/server/fetch', 'V1\\User\\ServerController@fetch');
            // Coupon
            $router->post('/coupon/check', 'V1\\User\\CouponController@check');
            // Telegram
            $router->get ('/telegram/getBotInfo', 'V1\\User\\TelegramController@getBotInfo');
            // Comm
            $router->get ('/comm/config', 'V1\\User\\CommController@config');
            $router->Post('/comm/getStripePublicKey', 'V1\\User\\CommController@getStripePublicKey');
            // Knowledge
            $router->get ('/knowledge/fetch', 'V1\\User\\KnowledgeController@fetch');
            $router->get ('/knowledge/getCategory', 'V1\\User\\KnowledgeController@getCategory');
            // Stat
            $router->get ('/stat/getTrafficLog', 'V1\\User\\StatController@getTrafficLog');
            $router->get ('/stat/getDeviceLog', 'V1\\User\\StatController@getDeviceLog');
        });
    }
}
