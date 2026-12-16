<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ConfigSave extends FormRequest
{
    const RULES = [
        // deposit
        'deposit_bounus' => [
            'nullable',
            'array',
        ],
        // invite & commission
        'ticket_status' => 'in:0,1,2',
        'invite_force' => 'in:0,1',
        'invite_commission' => 'integer',
        'invite_gen_limit' => 'integer',
        'invite_never_expire' => 'in:0,1',
        'commission_first_time_enable' => 'in:0,1',
        'commission_auto_check_enable' => 'in:0,1',
        'commission_withdraw_limit' => 'nullable|numeric',
        'commission_withdraw_method' => 'nullable|array',
        'withdraw_close_enable' => 'in:0,1',
        'commission_distribution_enable' => 'in:0,1',
        'commission_distribution_l1' => 'nullable|numeric',
        'commission_distribution_l2' => 'nullable|numeric',
        'commission_distribution_l3' => 'nullable|numeric',
        // loyalty points (LoyaltyService)
        'loyalty_enable' => 'in:0,1',
        'loyalty_toman_per_point' => 'integer|min:1|max:100000000',
        'loyalty_gb_points' => 'integer|min:0|max:100000000',
        'loyalty_day_points' => 'integer|min:0|max:100000000',
        'loyalty_point_toman' => 'integer|min:0|max:1000000',
        'loyalty_daily_limit' => 'integer|min:0|max:100',
        'loyalty_streak3_points' => 'integer|min:0|max:100000000',
        'loyalty_streak6_points' => 'integer|min:0|max:100000000',
        // site
        'logo' => 'nullable|url',
        'force_https' => 'in:0,1',
        'stop_register' => 'in:0,1',
        'app_name' => '',
        'app_description' => '',
        'app_url' => 'nullable|url',
        'frontend_url' => 'nullable|url',
        'frontend_login_path' => 'nullable|string',
        'subscribe_url' => 'nullable',
        'subscribe_path' => 'nullable|regex:/^\\//',
        'try_out_enable' => 'in:0,1',
        'try_out_plan_id' => 'integer',
        'try_out_hour' => 'numeric',
        'tos_url' => 'nullable|url',
        'currency' => '',
        'currency_symbol' => '',
        // subscribe
        'plan_change_enable' => 'in:0,1',
        'reset_traffic_method' => 'in:0,1,2,3,4',
        'surplus_enable' => 'in:0,1',
        'allow_new_period' => 'in:0,1',
        'new_order_event_id' => 'in:0,1',
        'renew_order_event_id' => 'in:0,1',
        'change_order_event_id' => 'in:0,1',
        'show_info_to_server_enable' => 'in:0,1',
        'show_subscribe_method' => 'in:0,1,2',
        'show_subscribe_expire' => 'nullable|integer',
        'subscribe_serve_ips' => 'in:0,1',
        // server
        'server_api_url' => 'nullable|string',
        'server_token' => 'nullable|min:16',
        'server_pull_interval' => 'integer|min:' . \App\Services\NodeIntervals::PULL_MIN,
        'server_push_interval' => 'integer|min:' . \App\Services\NodeIntervals::PUSH_MIN,
        'device_limit_mode' => 'in:0,1',
        'server_node_report_min_traffic' => 'integer', 
        'server_device_online_min_traffic' => 'integer', 
        // frontend
        'frontend_theme' => '',
        'frontend_theme_sidebar' => 'nullable|in:dark,light',
        'frontend_theme_header' => 'nullable|in:dark,light',
        'frontend_theme_color' => 'nullable|in:default,darkblue,black,green',
        'frontend_background_url' => 'nullable|url',
        // email
        'email_template' => '',
        'email_host' => '',
        'email_port' => '',
        'email_username' => '',
        'email_password' => '',
        'email_encryption' => '',
        'email_from_address' => '',
        // telegram
        'telegram_bot_enable' => 'in:0,1',
        'telegram_bot_token' => '',
        'telegram_discuss_id' => '',
        'telegram_channel_id' => '',
        'telegram_discuss_link' => 'nullable|url',
        // Bot Settings
        'bot_enabled' => 'in:0,1',
        'payment_transit_enable' => 'in:0,1',
        'payment_transit_url' => 'nullable|url',
        'payment_proxy_enable' => 'in:0,1',
        'payment_proxy_url' => 'nullable|url',
        'payment_proxy_secret' => 'nullable|string',
        'test_duration' => 'nullable|integer',
        'test_limit' => 'nullable|integer',
        'test_volume' => 'nullable|integer',
        'usd_pricing_enabled' => 'in:0,1',
        // app
        'windows_version' => '',
        'windows_download_url' => '',
        'macos_version' => '',
        'macos_download_url' => '',
        'android_version' => '',
        'android_download_url' => '',
        // safe
        'email_whitelist_enable' => 'in:0,1',
        'email_whitelist_suffix' => 'nullable|array',
        'email_gmail_limit_enable' => 'in:0,1',
        'recaptcha_enable' => 'in:0,1',
        'recaptcha_key' => '',
        'recaptcha_site_key' => '',
        'email_verify' => 'in:0,1',
        'safe_mode_enable' => 'in:0,1',
        'register_limit_by_ip_enable' => 'in:0,1',
        'register_limit_count' => 'integer',
        'register_limit_expire' => 'integer',
        'secure_path' => 'min:8|regex:/^[\w-]*$/',
        'password_limit_enable' => 'in:0,1',
        'password_limit_count' => 'integer',
        'password_limit_expire' => 'integer',
    ];
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = self::RULES;

        $rules['deposit_bounus'][] = function ($attribute, $value, $fail) {
            foreach ($value as $tier) {
                if (!preg_match('/^\d+(\.\d+)?:\d+(\.\d+)?$/', $tier)) {
                    if($tier == '') {
                        continue;
                    }
                    $fail('فرمت پاداش شارژ نادرست است؛ باید به‌صورت «مبلغ شارژ:مبلغ پاداش» باشد');
                }
            }
        };
        return $rules;
    }

    public function messages()
    {
        // illiteracy prompt
        return [
            'app_url.url' => 'فرمت آدرس سایت نادرست است؛ باید شامل http(s):// باشد',
            'subscribe_url.url' => 'فرمت آدرس اشتراک نادرست است؛ باید شامل http(s):// باشد',
            'subscribe_path.regex' => 'مسیر اشتراک باید با / شروع شود',
            'server_token.min' => 'طول کلید ارتباطی باید بیش از ۱۶ کاراکتر باشد',
            'tos_url.url' => 'فرمت آدرس قوانین خدمات نادرست است؛ باید شامل http(s):// باشد',
            'loyalty_toman_per_point.min' => 'مبلغ خرید برای هر امتیاز دست‌کم ۱ تومان است',
            'loyalty_toman_per_point.*' => 'مبلغ خرید برای هر امتیاز باید عدد صحیح مثبت باشد',
            'loyalty_gb_points.*' => 'امتیاز هر گیگابایت باید عدد صحیح صفر یا بیشتر باشد (صفر یعنی خاموش)',
            'loyalty_day_points.*' => 'امتیاز هر روز باید عدد صحیح صفر یا بیشتر باشد (صفر یعنی خاموش)',
            'loyalty_point_toman.*' => 'ارزش هر امتیاز باید عدد صحیح صفر یا بیشتر باشد (صفر یعنی کد تخفیف و پرداخت با امتیاز خاموش)',
            'loyalty_daily_limit.*' => 'سقف خرج روزانه باید عددی بین ۰ تا ۱۰۰ باشد (صفر یعنی بدون سقف)',
            'loyalty_streak3_points.*' => 'جایزهٔ سومین خرید پشت‌سرهم باید عدد صحیح صفر یا بیشتر باشد (صفر یعنی خاموش)',
            'loyalty_streak6_points.*' => 'جایزهٔ ششمین خرید پشت‌سرهم باید عدد صحیح صفر یا بیشتر باشد (صفر یعنی خاموش)',
            'telegram_discuss_link.url' => 'آدرس گروه تلگرام باید URL معتبر و شامل http(s):// باشد',
            'logo.url' => 'فرمت آدرس لوگو نادرست است؛ باید شامل https:// باشد',
            'secure_path.min' => 'حداقل طول مسیر پنل مدیریت ۸ کاراکتر است',
            'secure_path.regex' => 'مسیر پنل مدیریت فقط می‌تواند حروف یا اعداد باشد',
            'server_pull_interval.min' => 'فاصله زمانی بررسی دریافت نود دست‌کم ' . \App\Services\NodeIntervals::PULL_MIN . ' ثانیه است (پیشنهاد: ۱۰ تا ۱۵)',
            'server_push_interval.min' => 'فاصله زمانی بررسی ارسال نود دست‌کم ' . \App\Services\NodeIntervals::PUSH_MIN . ' ثانیه است (پیشنهاد: ۲۰ تا ۳۰)',
        ];
    }
}
