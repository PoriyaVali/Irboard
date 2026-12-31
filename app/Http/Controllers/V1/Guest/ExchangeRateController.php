<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\ExchangeService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function fetch(Request $request)
    {
        $reading = ExchangeService::lastReading();
        
        if (!$reading) {
            return response([
                'data' => null,
                'message' => 'خطا در دریافت نرخ دلار'
            ], 500);
        }
        
        // زمان آخرین بروزرسانی
        $updatedAt = Carbon::createFromTimestamp($reading['at']);
        $minutesAgo = now()->diffInMinutes($updatedAt);
        
        if ($minutesAgo < 1) {
            $minutesAgoText = 'همین الان';
        } elseif ($minutesAgo < 60) {
            $minutesAgoText = $minutesAgo . ' دقیقه پیش';
        } else {
            $hoursAgo = floor($minutesAgo / 60);
            $minutesAgoText = $hoursAgo . ' ساعت پیش';
        }
        
        return response([
            'data' => [
                'rate' => $reading['rate'],
                'formatted' => number_format($reading['rate']),
                'updated_at' => $updatedAt->toIso8601String(),
                'minutes_ago' => $minutesAgo,
                'minutes_ago_text' => $minutesAgoText
            ]
        ]);
    }
}
