<?php

declare(strict_types=1);

namespace support\queue\command;

use Throwable;
use mon\env\Config;
use mon\thinkORM\Db;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;

/**
 * 队列日志清理指令
 *
 * @author Mon <985558837@qq.com>
 * @version 1.1.0
 */
class LogClearCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'queue:log-clear';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Clear queue log records before the specified days.';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'mon-queue';

    /**
     * 单次删除批次大小
     *
     * @var integer
     */
    protected $batchSize = 1000;

    /**
     * 执行指令
     *
     * @param  Input  $in  输入实例
     * @param  Output $out 输出实例
     * @return integer  exit状态码
     */
    public function execute(Input $in, Output $out)
    {
        // 解析保留天数，默认30天
        $days = 30;
        foreach ($in->getArgs() as $arg) {
            if (strpos($arg, '--days=') === 0) {
                $days = max(1, intval(substr($arg, 7)));
            }
        }

        $table = Config::instance()->get('queue.app.log_table', 'queue_log');
        $format = Config::instance()->get('queue.app.log_time_format', '');
        $cutoffTime = time() - $days * 86400;
        // 与日志写入的时间格式保持一致
        $cutoff = $format ? date($format, $cutoffTime) : $cutoffTime;

        Db::setConfig(Config::instance()->get('database', []));
        $total = 0;
        try {
            // 分批删除，避免大事务长时间锁表
            while (true) {
                $count = Db::execute("DELETE FROM `{$table}` WHERE `create_time` < ? LIMIT {$this->batchSize}", [$cutoff]);
                $total += intval($count);
                if ($count < $this->batchSize) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $out->error('Clear queue log faild: ' . $e->getMessage());
            return 1;
        }

        return $out->block('Clear ' . $total . ' records before ' . (is_string($cutoff) ? $cutoff : date('Y-m-d H:i:s', $cutoff)), 'SUCCESS');
    }
}
