<?php
require_once __DIR__ . '/vendor/autoload.php';

use Adapterman\Adapterman;
use Workerman\Worker;
use Workerman\Timer;

putenv('APP_RUNNING_IN_CONSOLE=false');
define('MAX_REQUEST', 10000);
define('MAX_MEMORY_MB', 128);
define('isWEBMAN', true);

Adapterman::init();

class Logger {
    private static $c = ['INFO'=>"\033[32m",'WARN'=>"\033[33m",'ERROR'=>"\033[31m",'DEBUG'=>"\033[36m",'FATAL'=>"\033[35m"];
    public static function log($comp, $msg, $lvl = "INFO") {
        echo (self::$c[$lvl] ?? '') . "[" . date('Y-m-d H:i:s') . "] [{$comp}] [{$lvl}] {$msg}\033[0m\n";
    }
}

class CircuitBreaker {
    private $file, $state;
    
    public function __construct($dir) {
        $this->file = $dir . '/storage/.circuit-breaker';
        $this->load();
    }
    
    private function load() {
        $this->state = json_decode(@file_get_contents($this->file), true) ?: ['restarts'=>[],'open'=>false,'until'=>0];
        $this->state['restarts'] = array_filter($this->state['restarts'] ?? [], fn($t) => $t > time() - 300);
    }
    
    private function save() {
        @mkdir(dirname($this->file), 0755, true);
        file_put_contents($this->file, json_encode($this->state));
    }
    
    public function canRestart(): bool {
        $this->load();
        if ($this->state['open'] && time() < $this->state['until']) {
            Logger::log("CIRCUIT", "OPEN - cooldown " . ($this->state['until'] - time()) . "s", "FATAL");
            return false;
        }
        if ($this->state['open']) {
            $this->state = ['restarts'=>[],'open'=>false,'until'=>0];
            Logger::log("CIRCUIT", "CLOSED", "INFO");
        }
        if (count($this->state['restarts']) >= 5) {
            $this->state['open'] = true;
            $this->state['until'] = time() + 60;
            $this->save();
            Logger::log("CIRCUIT", "OPENED! Cooling 60s", "FATAL");
            return false;
        }
        return true;
    }
    
    public function record() {
        $this->state['restarts'][] = time();
        $this->save();
    }
}

class Manager {
    private $dir, $pid, $hash, $hashData, $workers, $hashes = [], $fails = 0, $cb, $cpu;
    private $watchDirs = ['app','config','routes','database'];

    public function __construct($dir, $workers) {
        $this->dir = $dir;
        $this->workers = $workers;
        $this->cpu = (int)shell_exec('nproc') ?: 4; // cached once; was re-shelled every 30s
        $this->pid = $dir . '/workerman.webman.php.pid';
        $this->hash = $dir . '/storage/.webman-hash';
        $this->hashData = $dir . '/storage/.webman-hash.data';
        $this->cb = new CircuitBreaker($dir);
        $this->hashes = @unserialize(@file_get_contents($this->hashData)) ?: [];
    }
    
    public function checkFiles() {
        $data = $this->scan();
        $h = md5(serialize($data));
        $lastH = @file_get_contents($this->hash);
        
        if (!$lastH) {
            $this->saveHash($h, $data);
            Logger::log("WATCHER", count($data) . " PHP files indexed", "INFO");
            return;
        }
        
        if ($h !== $lastH) {
            $changed = [];
            foreach ($data as $f => $m) {
                if (!isset($this->hashes[$f])) $changed[] = basename($f) . "(new)";
                elseif ($this->hashes[$f] !== $m) $changed[] = basename($f);
            }
            $this->saveHash($h, $data);
            $list = implode(', ', array_slice($changed, 0, 5));
            Logger::log("WATCHER", "Changed: {$list}" . (count($changed) > 5 ? " +" . (count($changed)-5) : ""), "INFO");
            $this->reload();
        }
    }
    
    private function scan(): array {
        $data = [];
        if (file_exists($this->dir . '/.env')) $data[$this->dir . '/.env'] = filemtime($this->dir . '/.env');
        foreach ($this->watchDirs as $d) {
            $p = $this->dir . '/' . $d;
            if (!is_dir($p)) continue;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $f) if ($f->isFile() && $f->getExtension() === 'php') $data[$f->getPathname()] = $f->getMTime();
        }
        return $data;
    }
    
    private function saveHash($h, $data) {
        @mkdir(dirname($this->hash), 0755, true);
        file_put_contents($this->hash, $h);
        file_put_contents($this->hashData, serialize($data));
        $this->hashes = $data;
    }
    
    // Whether the workers answer. Redis is only looked at to name the cause: this
    // used to try 127.0.0.1:6379 without a password whatever .env says, and with
    // a password or another port every worker was reloaded each 45 seconds, for
    // ever, while the panel was working.
    public function health() {
        $ch = curl_init('http://127.0.0.1:6600/api/v1/guest/comm/config');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>3, CURLOPT_CONNECTTIMEOUT=>2]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (in_array($code, [200,401,403,404], true)) {
            $this->fails = 0;
            Logger::log("HEALTH", "OK", "DEBUG");
        } else {
            $this->fails++;
            $redis = $this->redisProblem();
            Logger::log("HEALTH", "FAILED ({$this->fails}/3), HTTP {$code}" . ($redis ? ", Redis: {$redis}" : ''), "ERROR");
            if ($this->fails >= 3) { $this->restart(); $this->fails = 0; }
        }
    }

    // What is wrong with the Redis of .env, or null.
    private function redisProblem(): ?string {
        try {
            $env = Dotenv\Dotenv::parse((string)@file_get_contents($this->dir . '/.env'));
            $password = $env['REDIS_PASSWORD'] ?? '';
            $r = new Redis();
            $r->connect($env['REDIS_HOST'] ?? '127.0.0.1', (int)($env['REDIS_PORT'] ?? 6379), 2);
            if ($password !== '' && strtolower($password) !== 'null') $r->auth($password);
            $r->ping();
            $r->close();
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }
    
	public function killZombies() {
		$master = $this->getMasterPid();
		if ($master <= 0) return;
		
		// فقط orphan های واقعی (ppid=1) که به webman مربوطند
		$out = shell_exec("pgrep -P 1 2>/dev/null");
		$killed = 0;
		
		foreach (array_filter(explode("\n", trim($out ?: ''))) as $pid) {
			$pid = (int)$pid;
			if ($pid <= 0 || $pid === getmypid() || $pid === $master) continue;
			
			$cmd = trim((string)shell_exec("ps -o args= -p $pid 2>/dev/null"));
			if ($cmd && (stripos($cmd, 'webman') !== false || stripos($cmd, 'workerman') !== false)) {
				posix_kill($pid, SIGKILL);
				$killed++;
			}
		}
		
		if ($killed) Logger::log("CLEANUP", "Killed {$killed} orphan(s)", "WARN");
	}
    
    public function checkWorkers() {
        $master = $this->getMasterPid();
        $count = $master > 0 ? count(array_filter(explode("\n", trim((string)shell_exec("pgrep -P {$master} 2>/dev/null") ?: '')))) : 0;
        // Direct children of master include HTTP workers plus the Manager worker.
        $expected = $this->workers + 1;
        
        if ($count < $expected - 1) {
            Logger::log("MONITOR", "Workers low: {$count}/{$expected}", "WARN");
            $this->reload();
        } elseif ($count > $expected + 2) {
            Logger::log("MONITOR", "Workers high: {$count}/{$expected}", "WARN");
            $this->killZombies();
        }
    }
    
    public function checkResources() {
        $load = sys_getloadavg()[0];
        if ($load > $this->cpu * 2) Logger::log("RESOURCE", "HIGH CPU: {$load}", "FATAL");
        
        $mem = preg_split('/\s+/', trim((string)shell_exec("free -m | awk '/^Mem:/{print \$3, \$2}'")));
        if (count($mem) === 2 && (int)$mem[1] > 0) {
            $pct = round(((int)$mem[0] / (int)$mem[1]) * 100, 1);
            if ($pct > 90) Logger::log("RESOURCE", "CRITICAL RAM: {$pct}%", "FATAL");
        }
    }
    
    private function getMasterPid(): int {
        return file_exists($this->pid) ? (int)trim((string)file_get_contents($this->pid)) : 0;
    }
    
    private function reload() {
        if (!$this->cb->canRestart()) return;
        $pid = $this->getMasterPid();
        if ($pid > 0) { posix_kill($pid, SIGUSR1); Logger::log("MANAGER", "Reload (PID: {$pid})", "INFO"); }
    }
    
    private function restart() {
        if (!$this->cb->canRestart()) return;
        $this->cb->record();
        $pid = $this->getMasterPid();
        // SIGUSR1 = graceful reload: recycles every worker while keeping the listen socket
        // (zero-downtime) — the only meaningful in-process recovery. The old code sent
        // SIGUSR2, which in Workerman merely writes a status file, so the "restart after 3
        // health failures" self-healing was a silent no-op. A truly dead master is Supervisor's
        // job (autorestart=true); this path recovers stuck/bloated workers.
        if ($pid > 0) { posix_kill($pid, SIGUSR1); Logger::log("MANAGER", "Health-recovery reload (PID: {$pid})", "WARN"); }
    }
}

$workers = ((int)shell_exec('nproc') ?: 4) * 2;
$dir = __DIR__;

$http = new Worker('http://127.0.0.1:6600');
$http->count = $workers;
$http->name = 'AdapterMan';
$http->reloadable = true;

// HTTP workers now do ONLY request serving — no management logic runs in the request path.
$http->onWorkerStart = function($w) use ($dir) {
    require $dir . '/start.php';
};

// Dedicated management worker: runs the file-watcher / health / monitor loops in its own
// process, so their blocking calls (curl, Redis, shell_exec) never stall an HTTP worker's
// event loop — and they no longer die/re-init when HTTP worker 0 recycles on memory/request
// limits. reloadable=false keeps this loop stable across app SIGUSR1 reloads.
$manager = new Worker();
$manager->count = 1;
$manager->name = 'Manager';
$manager->reloadable = false;

$manager->onWorkerStart = function($w) use ($workers, $dir) {
    Logger::log("MANAGER", "════════════════════════════════════", "INFO");
    Logger::log("MANAGER", "WEBMAN STARTED | Workers: {$workers}", "INFO");
    Logger::log("MANAGER", "════════════════════════════════════", "INFO");

    $m = new Manager($dir, $workers);
    $m->killZombies();

    Timer::add(15, fn() => $m->checkFiles());   // was 5s: full recursive rescan every 5s was wasteful
    Timer::add(15, fn() => $m->health());
    Timer::add(30, function() use ($m) { $m->killZombies(); $m->checkWorkers(); $m->checkResources(); });
};

$http->onMessage = function($conn, $req) {
    static $c = 0;
    $conn->send(run());
    if (memory_get_usage(true) > MAX_MEMORY_MB * 1024 * 1024 || ++$c > MAX_REQUEST) {
        // In an HTTP child, stopAll() drains pending output and exits only this
        // process; the master replaces it. Workerman 5 has no stopSelf() API.
        Worker::stopAll();
    }
};

// Workerman's graceful shutdown waits for a destructor-based connection count.
// Adapterman can retain already-closed connection objects. The live connection
// registry removes closed sockets immediately, so finish only after it is empty.
$http->onWorkerStop = static function ($worker) {
    if (!Worker::getGracefulStop()) return;
    Timer::add(0.1, static function () {
        if (\Workerman\Connection\TcpConnection::$connections === []) {
            exit(0);
        }
    });
};

Worker::$pidFile = $dir . '/workerman.webman.php.pid';
Worker::$logFile = $dir . '/workerman.log';
Worker::runAll();
