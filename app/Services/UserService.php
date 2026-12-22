<?php

namespace App\Services;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Node\TrafficLedger;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;

class UserService
{
    /** A null amount moves the entire available commission (Telegram). */
    public function transferCommission(int $userId, ?int $amount = null): array
    {
        return DB::transaction(function () use ($userId, $amount) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) abort(500, __('The user does not exist'));
            if ($user->banned) abort(403);
            $available = (int)$user->commission_balance;
            if ($amount === null && $available <= 0) return [0, $user];
            $amount = $amount ?? $available;
            if ($amount <= 0 || $amount > $available) abort(500, __('Insufficient commission balance'));

            // Internal transfers are recorded as deposits and never earn referral fees.
            $order = new Order();
            $order->user_id = $user->id;
            $order->plan_id = 0;
            $order->period = 'deposit';
            $order->trade_no = Helper::generateOrderNo();
            $order->status = 3;
            $order->total_amount = 0;
            $order->surplus_amount = $amount;
            $order->callback_no = 'انتقال پورسانت Commission transfer';
            (new OrderService($order))->setOrderType($user);

            $user->commission_balance -= $amount;
            $user->balance += $amount;
            if (!$order->save() || !$user->save()) abort(500, __('Transfer failed'));
            return [$amount, $user];
        });
    }

    private function calcResetDayByMonthFirstDay()
    {
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        return $lastDay - $today;
    }

    private function calcResetDayByExpireDay(int $expiredAt)
    {
        $day = date('d', $expiredAt);
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        if ((int)$day >= (int)$today && (int)$day >= (int)$lastDay) {
            return $lastDay - $today;
        }
        if ((int)$day >= (int)$today) {
            return $day - $today;
        }

        return $lastDay - $today + $day;
    }

    private function calcResetDayByYearFirstDay(): int
    {
        $nextYear = strtotime(date("Y-01-01", strtotime('+1 year')));
        return (int)(($nextYear - time()) / 86400);
    }

    private function calcResetDayByYearExpiredAt(int $expiredAt): int
    {
        $md = date('m-d', $expiredAt);
        $nowYear = strtotime(date("Y-{$md}"));
        $nextYear = strtotime('+1 year', $nowYear);
        if ($nowYear > time()) {
            return (int)(($nowYear - time()) / 86400);
        }
        return (int)(($nextYear - time()) / 86400);
    }

    public function getResetDay(User $user)
    {
        if (!isset($user->plan)) {
            if ($user->plan_id === NULL) return null;
            $user->plan = Plan::find($user->plan_id);
        }
        if (!$user->plan) return null;
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if ($user->plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($user->plan->reset_traffic_method === NULL): {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    // month first day
                    case 0:
                        return $this->calcResetDayByMonthFirstDay();
                    // expire day
                    case 1:
                        return $this->calcResetDayByExpireDay($user->expired_at);
                    // no action
                    case 2:
                        return null;
                    // year first day
                    case 3:
                        return $this->calcResetDayByYearFirstDay();
                    // year expire day
                    case 4:
                        return $this->calcResetDayByYearExpiredAt($user->expired_at);
                }
                break;
            }
            case ($user->plan->reset_traffic_method === 0): {
                return $this->calcResetDayByMonthFirstDay();
            }
            case ($user->plan->reset_traffic_method === 1): {
                return $this->calcResetDayByExpireDay($user->expired_at);
            }
            case ($user->plan->reset_traffic_method === 2): {
                return null;
            }
            case ($user->plan->reset_traffic_method === 3): {
                return $this->calcResetDayByYearFirstDay();
            }
            case ($user->plan->reset_traffic_method === 4): {
                return $this->calcResetDayByYearExpiredAt($user->expired_at);
            }
        }
        return null;
    }

    public function getResetPeriod(User $user)
    {
        if ($user->plan_id === NULL) return null;
        $plan = Plan::find($user->plan_id);
        if (!$plan) return null;
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if ($plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($plan->reset_traffic_method === NULL) : {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    case 0:
                        return 1;
                    case 1:
                        return 30;
                    case 2:
                        return null;
                    case 3:
                        return 12;
                    case 4:
                        return 365;
                }
                break;
            }
            case ($plan->reset_traffic_method === 0): {
                return 1;
            }
            case ($plan->reset_traffic_method === 1): {
                return 30;
            }
            case ($plan->reset_traffic_method === 2): {
                return null;
            }
            case ($plan->reset_traffic_method === 3): {
                return 12;
            }
            case ($plan->reset_traffic_method === 4): {
                return 365;
            }
        }    
        return null;
    }

    public function isAvailable(User $user)
    {
        if (!$user->banned && $user->transfer_enable && ($user->expired_at > time() || $user->expired_at === NULL)) {
            return true;
        }
        return false;
    }

    public function getAvailableUsers()
    {
        return User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->get();
    }

    public function getDeviceLimitedUsers(bool $idsOnly = false)
    {
        $query = User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->where('device_limit','>', 0);
        return $idsOnly ? $query->toBase()->pluck('id')->all() : $query->select('id')->get();
    }

    public function getUnAvailbaleUsers()
    {
        return User::where(function ($query) {
            $query->where('expired_at', '<', time())
                ->orWhere('expired_at', 0);
        })
            ->where(function ($query) {
            $query->where('plan_id', NULL)
                ->orWhere('transfer_enable', 0);
        })
            ->get();
    }

    public function getUsersByIds($ids)
    {
        return User::whereIn('id', $ids)->get();
    }

    public function getAllUsers()
    {
        return User::all();
    }

    public function addBalance(int $userId, int $balance):bool
    {
        $user = User::lockForUpdate()->find($userId);
        if (!$user) {
            return false;
        }
        $user->balance = $user->balance + $balance;
        if ($user->balance < 0) {
            return false;
        }
        if (!$user->save()) {
            return false;
        }
        return true;
    }

    public function isNotCompleteOrderByUserId(int $userId): bool
    {
        return Order::where('user_id', $userId)
            ->whereIn('status', [0, 1])
            ->exists();
    }

    /**
     * Counts a node's traffic report.
     *
     * @param string|null $reportKey where the receipt of the report is kept
     * @return bool whether the report is accounted for by a receipt of the
     *              ledger; otherwise the caller stores one under $reportKey
     */
    public function trafficFetch(array $server, string $protocol, array $data, ?string $reportKey = null): bool
    {
        $queued = $reportKey === null ? 0 : (Cache::get($reportKey)['queued'] ?? 0);
        if (!$queued && TrafficLedger::takes($server)) {
            TrafficLedger::add($server, $protocol, $data, $reportKey);
            return $reportKey !== null;
        }
        $jobs = [
            new TrafficFetchJob($data, $server, $protocol),
            new StatUserJob($data, $server, $protocol, 'd'),
            new StatServerJob($data, $server, $protocol, 'd'),
        ];
        $dispatcher = app(Dispatcher::class);
        foreach ($jobs as $index => $job) {
            if ($index < $queued) {
                continue;
            }
            $dispatcher->dispatch($job);
            if ($reportKey !== null && !Cache::put($reportKey, ['queued' => $index + 1], 86400)) {
                throw new \RuntimeException('Could not save traffic job receipt.');
            }
        }
        return false;
    }

    public static function getMaxId()
    {
        return User::max('id');
    }
}
