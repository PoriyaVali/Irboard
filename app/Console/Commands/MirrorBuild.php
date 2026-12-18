<?php

namespace App\Console\Commands;

use App\Http\Controllers\V1\Client\ClientController;
use App\Http\Controllers\V1\User\CommController;
use App\Http\Controllers\V1\User\KnowledgeController;
use App\Http\Controllers\V1\User\NoticeController;
use App\Http\Controllers\V1\User\PlanController;
use App\Http\Controllers\V1\User\ServerController;
use App\Http\Controllers\V1\User\TelegramController;
use App\Http\Controllers\V1\User\UserController;
use App\Models\User;
use App\Services\AuthService;
use App\Services\ServerService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Renders the snapshot the Iranian relay serves when it cannot reach us.
 *
 * ## Why this is a command and not the endpoint
 *
 * The export has to render each user's subscription, and the Clash family of
 * renderers calls the global `header()` rather than building a response. Doing
 * that inside an HTTP request would push `subscription-userinfo` and
 * `content-disposition` onto the export's own response - and under webman,
 * where a worker outlives the request, onto whatever request came next. In CLI
 * `header()` is inert, so rendering belongs here and the endpoint only reads
 * what this wrote.
 *
 * It is also where the time is. Measured on this panel, not estimated: a full
 * build is **70 seconds** for the 336 accounts that have a live plan, and 33
 * seconds when most of them turn out to be unchanged. (An earlier estimate of
 * 39s was wrong because it counted only `getAvailableServers` at 96ms per user
 * and forgot the three renders and the writes on top.) Fine hourly in the
 * background; not fine while an HTTP worker is held open.
 *
 * ⚠️ Rather less of that is skippable than it looks. `getSubscribe` embeds the
 * live device count and `info` the last login, so a payload changes for its own
 * reasons: a second run one minute later still rebuilt 89 of 336. The hash
 * check saves the write, never the render.
 *
 * ## 🔑 The bodies are produced by the real controllers
 *
 * Not rebuilt here from the same tables. The whole value of the mirror is that
 * it answers *what the panel would have answered*, and a second implementation
 * drifts - silently, and only visibly during an outage, which is the worst
 * moment to find out. Calling UserController and ClientController costs a
 * synthetic Request and removes the entire class of bug.
 *
 * ## 🔑 Digests, never credentials
 *
 * A user is found by the sha256 of whatever they present - the JWT for the API
 * calls, the subscription token for the configuration file. The relay only ever
 * compared those; it never needed the plaintext. So it is sent digests, and a
 * box in Iran that nobody logs into holds nothing it could replay.
 */
class MirrorBuild extends Command
{
    protected $signature = 'mirror:build
        {--user= : build one account by id, for checking a change}
        {--limit=0 : stop after this many accounts (0 = all)}';

    protected $description = 'Render the relay\'s offline snapshot into v2_mirror_export';

    /** What subscribeHeaders() carries; lower case, as the header bag keys them. */
    public const SUBSCRIBE_HEADERS = [
        'subscription-userinfo',
        'profile-update-interval',
        'profile-title',
        'content-disposition',
    ];

    /** Optional extras that are the same for every account: see sharedExtras(). */
    private const SHARED_EXTRAS = [
        'knowledge' => [KnowledgeController::class, 'fetch'],
        'plan' => [PlanController::class, 'fetch'],
        'telegramBot' => [TelegramController::class, 'getBotInfo'],
    ];

    public function handle()
    {
        $flags = (array) config('mirror.flags', []);
        if (empty($flags)) {
            $this->error('  mirror.flags is empty - nothing to render');
            return 1;
        }

        $now = time();
        $built = 0;
        $unchanged = 0;
        $failed = 0;
        $limit = (int) $this->option('limit');

        $t0 = microtime(true);

        /*
         * 🔑 One body, stored under every subject.
         *
         * CommController::config() takes no request at all - currency and
         * symbol, telegram links, the stripe public key - so it is the same
         * string for every account on the panel. It is carried because the
         * customer site does not render without it, and rendering nothing is
         * the failure the mirror exists to prevent.
         *
         * Copying it per user rather than inventing a "global entry" is
         * deliberate, and the codebase already argues for it: the lookup on the
         * relay stays a single indexed equality with no fallback logic, which
         * is what should happen on the one path that has to work when
         * everything else has failed. The redundancy is about 435 rows of 300
         * bytes, which is not worth a second code path to avoid.
         */
        $comm = $this->body((new CommController())->config());

        // The same reasoning for three of the optional extras: rendered once
        // here, stored for every account. See sharedExtras().
        $shared = $this->sharedExtras();

        // Node tables and heartbeats are read once a minute for the whole
        // build, not four times per account: see ServerService::$snapshot.
        ServerService::snapshot(function () use (
            $flags, $comm, $shared, $now, $limit, &$built, &$unchanged, &$failed
        ) {
            $this->eligible()->chunkById(100, function ($users) use (
                $flags, $comm, $shared, $now, $limit, &$built, &$unchanged, &$failed
            ) {
                foreach ($users as $user) {
                    if ($limit > 0 && ($built + $unchanged) >= $limit) {
                        return false;
                    }
                    try {
                        $payload = $this->payloadFor($user, $flags, $comm, $shared);
                    } catch (\Throwable $e) {
                        // One account that cannot be rendered must not cost the
                        // other 335 theirs. Its previous row stays exactly where it
                        // is - stale is worth more than absent to someone who is
                        // offline right now.
                        $failed++;
                        $this->warn("  user {$user->id}: " . substr($e->getMessage(), 0, 120));
                        continue;
                    }

                    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $hash = hash('sha256', $json);

                    $existing = DB::table('v2_mirror_export')
                        ->where('user_id', $user->id)
                        ->value('payload_hash');

                    if ($existing === $hash) {
                        // Nothing about this account moved. Skipping the write
                        // keeps built_at meaning "when this content was last
                        // confirmed correct" rather than "when the command last
                        // ran", and keeps a mostly idle table out of the binlog.
                        $unchanged++;
                        continue;
                    }

                    DB::table('v2_mirror_export')->updateOrInsert(
                        ['user_id' => $user->id],
                        ['payload' => $json, 'payload_hash' => $hash, 'built_at' => $now]
                    );
                    $built++;
                }
            });
        });

        // Accounts that expired or were banned since the last build. Their rows
        // would otherwise sit there forever, and the relay would keep serving a
        // subscription to someone who no longer has one. Never prune when building
        // a single account (--user) or partial subset (--limit).
        $dropped = 0;
        if (!$this->option('user') && $limit <= 0) {
            $dropped = DB::table('v2_mirror_export')
                ->whereNotIn('user_id', $this->eligible()->select('id'))
                ->delete();
        }

        $this->info(sprintf(
            '  %d built, %d unchanged, %d dropped, %d failed in %.1fs',
            $built, $unchanged, $dropped, $failed, microtime(true) - $t0
        ));

        return 0;
    }

    /**
     * Who is worth mirroring.
     *
     * Only an account with a live plan: the mirror exists so that someone who
     * has paid can still fetch what they paid for, and there is nothing to
     * serve an account without a subscription. On this panel that is 336 users
     * out of 3167, which is most of why a full build fits in well under a
     * minute.
     */
    private function eligible()
    {
        $now = time();

        if ($id = $this->option('user')) {
            return User::where('id', (int) $id);
        }

        return User::where('banned', 0)
            ->whereNotNull('plan_id')
            ->where(function ($q) use ($now) {
                $q->where('expired_at', '>', $now)->orWhereNull('expired_at');
            });
    }

    /**
     * The optional extras whose answer does not depend on the account.
     *
     * The knowledge list and the plan list read no user (the list path of
     * both controllers never touches the user on the request), and the bot's
     * username is whatever Telegram says for the panel's token. Rendered per
     * account, the bot info was one HTTPS call to Telegram for every account
     * every hour - most of the build's time - and the plan list a count over
     * the whole user table for every account. An extra that fails here is left
     * out for every account, as it was for each account it failed for.
     *
     * @return array<string, string|null> body by payload key, null when it failed
     */
    private function sharedExtras(): array
    {
        $anyone = ['id' => 0, 'email' => null, 'is_admin' => 0, 'is_staff' => 0];
        $shared = [];
        foreach (self::SHARED_EXTRAS as $key => [$class, $method]) {
            try {
                $shared[$key] = $this->body(
                    (new $class())->$method($this->request('/api/v1/user/' . $key, [], $anyone))
                );
            } catch (\Throwable $e) {
                $shared[$key] = null;
            }
        }
        return $shared;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFor(User $user, array $flags, string $comm, array $shared = []): array
    {
        $payload = [
            'user_id' => $user->id,
            'api_subjects' => $this->apiSubjects($user),
            'subscribes' => [],
        ];

        // The two authenticated reads. `user` on the request is the array the
        // User middleware puts there - AuthService::decryptAuthData returns
        // exactly these four columns - so the controllers see what they always
        // see.
        $auth = [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => $user->is_admin,
            'is_staff' => $user->is_staff,
        ];
        $controller = new UserController();

        $payload['getSubscribe'] = $this->body(
            $controller->getSubscribe($this->request('/api/v1/user/getSubscribe', [], $auth))
        );
        $payload['info'] = $this->body(
            $controller->info($this->request('/api/v1/user/info', [], $auth))
        );
        // 🔑 Tiny, and the customer site does not work without it.
        //
        // The relay's own Vue front-end calls checkLogin on every page load
        // to decide whether it has a session. Unanswered, it concludes the
        // person is signed out and shows a login form they cannot get past -
        // during an outage where their subscription was sitting right here,
        // ready to serve. A site that loads and then locks you out is worse
        // than one that does not load, because it looks like your account is
        // gone.
        //
        // It costs nothing to mirror: the response is three booleans read
        // straight off the auth data, with no query behind it.
        // The same for every account - see the note where it is computed.
        $payload['commConfig'] = $comm;

        /*
         * The rest of what a subscriber can still usefully see.
         *
         * 🔑 `notice` earns its place twice over. It is the only channel that
         * can tell people what is happening - a notice written before the
         * outage ("the national internet is down; the app works slowly") is the
         * difference between someone who waits and someone who concludes the
         * service is gone. Nothing else in this payload can say a word.
         *
         * All four are ordinary reads whose answers change slowly, so a stale
         * copy is a smaller answer rather than a wrong one. That is the test
         * everything here has to pass - and why order status and add-on state
         * are deliberately absent: "pending" about an order that completed is
         * not less information, it is false information.
         */
        foreach ([
            'notice' => [NoticeController::class, 'fetch'],
            'knowledge' => [KnowledgeController::class, 'fetch'],
            'plan' => [PlanController::class, 'fetch'],
            'telegramBot' => [TelegramController::class, 'getBotInfo'],
            // The website's server list. Costs the most of anything here - it
            // is another getAvailableServers, which is the 96ms part - but it
            // is the same slowly-changing node list the configuration file
            // already carries, so a stale copy is exactly as wrong as the
            // configuration itself, which is to say not very.
            'serverFetch' => [ServerController::class, 'fetch'],
            // Reserved plans, for the badge the app shows.
            'reserved' => [UserController::class, 'getReservedPlans'],
        ] as $key => [$class, $method]) {
            if (array_key_exists($key, $shared)) {
                if ($shared[$key] !== null) {
                    $payload[$key] = $shared[$key];
                }
                continue;
            }
            try {
                $payload[$key] = $this->body(
                    (new $class())->$method($this->request('/api/v1/user/' . $key, [], $auth))
                );
            } catch (\Throwable $e) {
                // One optional extra must not cost this account the things it
                // actually needs. Absent is already handled - the relay answers
                // its honest 503 for anything it does not hold.
                unset($payload[$key]);
            }
        }
        $payload['checkLogin'] = $this->body(
            $controller->checkLogin($this->request('/api/v1/user/checkLogin', [], $auth))
        );

        // The configuration file, once per client bucket. The Client middleware
        // puts the User *model* on the request here, not the array - the
        // renderers and ServerService both want the model - so this mirrors
        // that difference deliberately.
        $client = new ClientController();
        foreach ($flags as $bucket => $flag) {
            $request = $this->request(
                '/api/v1/client/subscribe',
                ['token' => $user->token, 'flag' => $flag],
                $user
            );
            $response = $client->subscribe($request);

            $payload['subscribes'][] = [
                'bucket' => $bucket,
                'subject' => hash('sha256', $user->token . '|' . $bucket),
                'body' => $this->body($response),
                'content_type' => self::contentType($response),
                'headers' => self::subscribeHeaders($response),
            ];
        }

        return $payload;
    }

    /**
     * The sha256 of every live session token this account has.
     *
     * One account can have several - a phone, a desktop, a browser - and the
     * same answer serves all of them. Sessions live in Redis and the JWT is the
     * key the app presents, so hashing each one is what lets the relay match a
     * caller without ever being told who they are.
     *
     * @return list<string>
     */
    private function apiSubjects(User $user): array
    {
        $subjects = [];
        foreach ((new AuthService($user))->getSessions() as $meta) {
            if (!empty($meta['auth_data'])) {
                $subjects[] = hash('sha256', $meta['auth_data']);
            }
        }
        return array_values(array_unique($subjects));
    }

    /**
     * A request shaped like the one the middleware would have handed on.
     *
     * @param  array<string, mixed>  $query
     * @param  mixed  $user  the array for user routes, the model for client ones
     */
    private function request(string $path, array $query, $user): Request
    {
        $request = Request::create($path, 'GET', $query);
        $request->merge(['user' => $user]);
        return $request;
    }

    private function body($response): string
    {
        if (is_object($response) && method_exists($response, 'getContent')) {
            return (string) $response->getContent();
        }
        return (string) $response;
    }

    /**
     * The response headers a client reads off the configuration file, which
     * the relay has to give back with the body.
     *
     * 🔑 Without them a configuration served from the mirror is a node list
     * with no account attached: sing-box clients - the Doctor Mobile app
     * among them - take the quota and expiry from `subscription-userinfo` and
     * the name from `profile-title`, and an update that arrives without them
     * is an update that says the account has none.
     *
     * Only these, never the whole set. `dm-config-url` is left out on
     * purpose: the renderer builds it from the host of the request, and in
     * this command that is localhost - an address no device can reach. A
     * client that gets no such header keeps the settings document it has.
     *
     * The Clash family sets its headers through the global header(), inert
     * in CLI, so its entries carry none - and the app's mihomo core reads only
     * the body.
     *
     * @return array<string, string>
     */
    public static function subscribeHeaders($response): array
    {
        if (!$response instanceof SymfonyResponse) {
            return [];
        }
        $out = [];
        foreach (self::SUBSCRIBE_HEADERS as $name) {
            $value = $response->headers->get($name);
            if (is_string($value) && $value !== '') {
                $out[$name] = $value;
            }
        }
        return $out;
    }

    public static function contentType($response): string
    {
        // `headers` is a property on a Symfony response, not a method: this
        // asked method_exists() and so answered text/plain for every body,
        // the sing-box JSON included.
        if ($response instanceof SymfonyResponse) {
            $type = $response->headers->get('Content-Type');
            if ($type) {
                return $type;
            }
        }
        // The Clash family sets its content type through the global header()
        // instead, which is inert in CLI - so those come back as the default
        // and the relay serves text/plain, which is what a Clash client is
        // reading anyway.
        return 'text/plain; charset=utf-8';
    }
}
