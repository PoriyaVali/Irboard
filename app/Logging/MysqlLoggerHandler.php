<?php
namespace App\Logging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use App\Models\Log as LogModel;

class MysqlLoggerHandler extends AbstractProcessingHandler
{
    /** What a column of v2_log holds, in bytes. */
    private const ROOM = 65535;

    /**
     * [value] as text that fits in its column. A picture an admin sends is far
     * larger: the row was refused then, and the whole of it went into the log
     * file as part of the error. Of long texts only the beginning is kept.
     */
    public static function fitting($value): string
    {
        $text = (string)json_encode($value);
        if (strlen($text) <= self::ROOM) return $text;
        $text = (string)json_encode(self::short($value));
        return strlen($text) <= self::ROOM ? $text : (string)json_encode(['…' => strlen($text) . ' bytes']);
    }

    private static function short($value)
    {
        if (is_array($value)) return array_map([self::class, 'short'], $value);
        return is_string($value) && strlen($value) > 500 ? mb_strcut($value, 0, 200) . '… (' . strlen($value) . ' bytes)' : $value;
    }

    public function __construct($level = Logger::DEBUG, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    protected function write(array $record): void
    {
        try{
            if(isset($record['context']['exception']) && is_object($record['context']['exception'])){
                $record['context']['exception'] = (array)$record['context']['exception'];
            }
            $record['request_data'] = request()->all() ??[];
            $log = [
                'title' => mb_strcut($record['message'], 0, self::ROOM),
                'level' => $record['level_name'],
                'host' => $record['request_host'] ?? request()->getSchemeAndHttpHost(),
                'uri' => $record['request_uri'] ?? request()->getRequestUri(),
                'method' => $record['request_method'] ?? request()->getMethod(),
                'ip' => request()->getClientIp(),
                'data' => self::fitting($record['request_data']),
                'context' => isset($record['context']) ? self::fitting($record['context']) : '',
                'created_at' => strtotime($record['datetime']),
                'updated_at' => strtotime($record['datetime']),
            ];

            LogModel::insert(
                $log
            );
        }catch (\Exception $e){
            Log::channel('daily')->error($e->getMessage().$e->getFile().$e->getTraceAsString());
        }
    }
}
