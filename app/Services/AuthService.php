<?php
namespace App\Services;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Redis;
use Illuminate\Http\Request;

class AuthService
{
    private $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(Request $request)
    {
        $guid = Helper::guid();
        $authData = JWT::encode([
            'id' => $this->user->id,
            'session' => $guid,
        ], config('app.key'), 'HS256');
        // Every request the app sends carries the same browser-shaped
        // User-Agent, so 'ua' cannot tell one phone from another and the
        // sessions list showed identical rows. The client sends what it is
        // beside it. Trimmed rather than trusted: this blob is unserialized on
        // every authenticated request, and it is client-supplied.
        $device = substr(trim((string)$request->header('x-device')), 0, 64);
        self::addSession($this->user->id, $guid, [
            'ip' => $request->ip(),
            'login_at' => time(),
            'ua' => $request->userAgent(),
            'device' => $device,
            'auth_data' => $authData
        ]);
        // Recorded here as well as in the User middleware so a registration has
        // its device from the very first request - the middleware only sees the
        // requests that come after this one.
        DeviceIdentityService::recordFromHeader((int)$this->user->id, $request->header('x-device-ids'));
        return [
            'token' => $this->user->token,
            'is_admin' => $this->user->is_admin,
            'auth_data' => $authData
        ];
    }

    /**
     * The wrong-password counter key for an email. Lower-cased and trimmed:
     * the account lookup ignores case, so a counter that did not let
     * "Admin@x.com" and "admin@x.com" count as separate addresses, each with
     * its own fresh set of guesses.
     */
    public static function passwordLimitKey($email): string
    {
        return CacheKey::get('PASSWORD_ERROR_LIMIT', strtolower(trim((string)$email)));
    }

    /**
     * Check an account's password against the login page's wrong-password
     * limit, and count a wrong one against it.
     *
     * @return string|null null when the password is right, 'locked' when the
     *                     account has had too many wrong tries, 'wrong' else
     */
    public static function checkPasswordWithLimit(User $user, string $password): ?string
    {
        $limitEnabled = (int)config('v2board.password_limit_enable', 1);
        $key = self::passwordLimitKey($user->email);
        $errors = (int)Cache::get($key, 0);
        if ($limitEnabled && $errors >= (int)config('v2board.password_limit_count', 5)) {
            return 'locked';
        }
        if ($password === '' || !Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $password, $user->password)) {
            if ($limitEnabled) {
                Cache::put($key, $errors + 1, 60 * (int)config('v2board.password_limit_expire', 60));
            }
            return 'wrong';
        }
        return null;
    }

    public static function invalidateUserAuthCache($userId)
    {
        Cache::put("auth_invalid_{$userId}", true, 3600);
    }

    public static function decryptAuthData($jwt)
    {
        try {
            if (!Cache::has($jwt) || (($__u = Cache::get($jwt)) && Cache::has("auth_invalid_{$__u['id']}"))) {
                $data = (array)JWT::decode($jwt, new Key(config('app.key'), 'HS256'));
                if (!self::checkSession($data['id'], $data['session'])) return false;
                $user = User::select([
                    'id',
                    'email',
                    'is_admin',
                    'is_staff'
                ])
                    ->find($data['id']);
                if (!$user) return false;
                Cache::put($jwt, $user->toArray(), 3600);
                Cache::forget("auth_invalid_{$user->id}");
            }
            return Cache::get($jwt);
        } catch (\Exception $e) {
            return false;
        }
    }

    private static function checkSession($userId, $session)
    {
        $sessions = self::getSessionsFromRedis($userId);
        if (!in_array($session, array_keys($sessions))) return false;
        return true;
    }

    private static function addSession($userId, $guid, $meta)
    {
        return self::sessionLock($userId)->block(5, function () use ($userId, $guid, $meta) {
            $sessions = self::getSessionsFromRedis($userId);
            $sessions[$guid] = $meta;
            return self::saveSessionsToRedis($userId, $sessions);
        });
    }

    private static function sessionLock($userId)
    {
        // Every writer shares the lock on the same Redis connection as the session list.
        $store = new RedisStore(Redis::getFacadeRoot(), '', 'session');
        return $store->lock(CacheKey::get('USER_SESSIONS', $userId) . ':lock', 30);
    }

    // مستقیم از Redis DB 2 بخون (بدون Cache facade)
    private static function getSessionsFromRedis($userId)
    {
        $key = CacheKey::get("USER_SESSIONS", $userId);
        $data = Redis::connection('session')->get($key);
        return $data ? unserialize($data) : [];
    }

    // مستقیم در Redis DB 2 ذخیره کن (بدون Cache facade)
    private static function saveSessionsToRedis($userId, $sessions)
    {
        $key = CacheKey::get("USER_SESSIONS", $userId);
        return Redis::connection('session')->set($key, serialize($sessions));
    }

    // حذف از Redis DB 2
    private static function deleteSessionsFromRedis($userId)
    {
        $key = CacheKey::get("USER_SESSIONS", $userId);
        return Redis::connection('session')->del($key);
    }

    public function getSessions()
    {
        return self::getSessionsFromRedis($this->user->id);
    }

    public function removeSession($sessionId)
    {
        return self::sessionLock($this->user->id)->block(5, function () use ($sessionId) {
            $sessions = self::getSessionsFromRedis($this->user->id);
            if (isset($sessions[$sessionId]['auth_data'])) {
                Cache::forget($sessions[$sessionId]['auth_data']);
            }
            unset($sessions[$sessionId]);
            return self::saveSessionsToRedis($this->user->id, $sessions);
        });
    }

    public function removeAllSession()
    {
        return self::sessionLock($this->user->id)->block(5, function () {
            $sessions = self::getSessionsFromRedis($this->user->id);
            foreach ($sessions as $meta) {
                if (isset($meta['auth_data'])) {
                    Cache::forget($meta['auth_data']);
                }
            }
            return self::deleteSessionsFromRedis($this->user->id);
        });
    }
}
