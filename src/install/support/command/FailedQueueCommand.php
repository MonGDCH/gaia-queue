<?php

declare(strict_types=1);

namespace support\queue\command;

use app\service\RedisService;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;
use support\queue\QueueService;
use gaia\queue\QueueClient;

/**
 * 消费失败队列管理指令
 *
 * @author Mon <985558837@qq.com>
 * @version 1.1.0
 */
class FailedQueueCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'queue:failed';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Manage consume failed queue messages.';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'mon-queue';

    /**
     * 执行指令
     *
     * @param  Input  $in  输入实例
     * @param  Output $out 输出实例
     * @return integer  exit状态码
     */
    public function execute(Input $in, Output $out)
    {
        $args = $in->getArgs();
        // 首个非选项参数为动作名
        $action = 'list';
        $others = [];
        foreach ($args as $arg) {
            if (strpos($arg, '--') === 0) {
                continue;
            }
            $others[] = $arg;
        }
        if (!empty($others)) {
            $action = array_shift($others);
        }
        $options = $this->getOptions($args);

        switch ($action) {
            case 'list':
                return $this->listFailed($options, $out);
            case 'count':
                return $this->countFailed($options, $out);
            case 'retry':
                return $this->retryFailed($options, $out);
            case 'flush':
                return $this->flushFailed($options, $out);
            default:
                $out->write('Unsupported action: ' . $action);
                $this->usage($out);
                return 1;
        }
    }

    /**
     * 查看失败消息列表
     *
     * @param array   $options 选项
     * @param Output  $out     输出实例
     * @return integer
     */
    protected function listFailed(array $options, Output $out)
    {
        $config = QueueService::getQueueConfig($options['connection'] ?? '');
        $redis = RedisService::instance();
        $key = $this->getFailedKey($config);
        $total = intval($redis->tryExecCommand($config, 'lLen', $key));
        $out->write('Failed messages total: ' . $total);
        if ($total <= 0) {
            return 0;
        }

        $limit = min(max(intval($options['limit'] ?? 20), 1), 1000);
        $items = $redis->tryExecCommand($config, 'lRange', $key, 0, $limit - 1);
        foreach ($items as $index => $str) {
            $package = json_decode($str, true);
            if (!$package) {
                $out->error(sprintf('[%d] bad package: %s', $index, substr($str, 0, 100)));
                continue;
            }
            $out->write(sprintf(
                '[%d] [%s] queue: %s  attempts: %s  send_time: %s  error: %s',
                $index,
                $package['connect'] ?: 'default',
                $package['queue'] ?? '',
                $package['attempts'] ?? 0,
                isset($package['time']) ? date('Y-m-d H:i:s', intval($package['time'])) : '',
                isset($package['error']) ? mb_substr($package['error'], 0, 120) : ''
            ));
        }
        if ($total > $limit) {
            $out->write('... and ' . ($total - $limit) . ' more, use --limit=N to show more');
        }

        return 0;
    }

    /**
     * 查看失败消息数量
     *
     * @param array   $options 选项
     * @param Output  $out     输出实例
     * @return integer
     */
    protected function countFailed(array $options, Output $out)
    {
        $config = QueueService::getQueueConfig($options['connection'] ?? '');
        $total = intval(RedisService::instance()->tryExecCommand($config, 'lLen', $this->getFailedKey($config)));
        $out->write((string)$total);

        return 0;
    }

    /**
     * 重试失败消息，重新投递回对应等待队列
     *
     * @param array   $options 选项
     * @param Output  $out     输出实例
     * @return integer
     */
    protected function retryFailed(array $options, Output $out)
    {
        $config = QueueService::getQueueConfig($options['connection'] ?? '');
        $redis = RedisService::instance();
        $key = $this->getFailedKey($config);
        $total = intval($redis->tryExecCommand($config, 'lLen', $key));
        if ($total <= 0) {
            $out->write('Failed queue is empty.');
            return 0;
        }

        // 指定下标则只重试对应消息，否则需显式指定--all
        if (isset($options['index'])) {
            $index = intval($options['index']);
            $items = $redis->tryExecCommand($config, 'lRange', $key, $index, $index);
            if (empty($items)) {
                $out->write('Index ' . $index . ' not found.');
                return 1;
            }
            return $this->retryItems($items, $out);
        }
        if (empty($options['all'])) {
            $out->write('Please specify --index=N or --all');
            return 1;
        }

        $items = $redis->tryExecCommand($config, 'lRange', $key, 0, -1);
        return $this->retryItems($items, $out);
    }

    /**
     * 重试指定消息
     *
     * @param array   $items   消息原始字符串列表
     * @param Output  $out     输出实例
     * @return integer
     */
    protected function retryItems(array $items, Output $out)
    {
        $redis = RedisService::instance();
        $success = 0;
        $skip = 0;
        foreach ($items as $str) {
            $package = json_decode($str, true);
            if (!$package || empty($package['queue'])) {
                $skip++;
                continue;
            }
            // 使用消息自身记录的连接配置，重置重试次数
            $config = QueueService::getQueueConfig($package['connect'] ?? '');
            $package['attempts'] = 0;
            unset($package['error'], $package['max_attempts'], $package['consume_time'], $package['consume_msec']);
            $packageStr = json_encode($package, JSON_UNESCAPED_UNICODE);
            // 先投递再移除，避免丢失
            RedisService::instance()->tryExecCommand($config, 'lPush', $this->getWaitingKey($config, $package['queue']), $packageStr);
            $redis->tryExecCommand($config, 'lRem', $this->getFailedKey($config), 1, $str);
            $success++;
            $out->write('Retried: [' . ($package['connect'] ?: 'default') . '] ' . $package['queue']);
        }
        $out->block('Retry finished, success: ' . $success . ', skip: ' . $skip, 'SUCCESS');

        return 0;
    }

    /**
     * 清空失败队列
     *
     * @param array   $options 选项
     * @param Output  $out     输出实例
     * @return integer
     */
    protected function flushFailed(array $options, Output $out)
    {
        $config = QueueService::getQueueConfig($options['connection'] ?? '');
        $redis = RedisService::instance();
        $key = $this->getFailedKey($config);
        $total = intval($redis->tryExecCommand($config, 'lLen', $key));
        if ($total <= 0) {
            $out->write('Failed queue is empty.');
            return 0;
        }

        if (empty($options['force'])) {
            $out->write('This will delete ' . $total . ' failed messages, confirm? (y/n) ');
            $answer = trim((string)fgets(STDIN));
            if (strtolower($answer) !== 'y') {
                $out->write('Canceled.');
                return 0;
            }
        }

        $redis->tryExecCommand($config, 'del', $key);
        $out->block('Flush finished, deleted: ' . $total, 'SUCCESS');

        return 0;
    }

    /**
     * 获取失败队列key
     *
     * @param array $config 队列连接配置
     * @return string
     */
    protected function getFailedKey(array $config): string
    {
        return ($config['prefix'] ?? '') . QueueClient::QUEUE_FAILED;
    }

    /**
     * 获取等待队列key
     *
     * @param array $config 队列连接配置
     * @param string $queue 队列名
     * @return string
     */
    protected function getWaitingKey(array $config, string $queue): string
    {
        return ($config['prefix'] ?? '') . QueueClient::QUEUE_WAITING . $queue;
    }

    /**
     * 解析选项参数
     *
     * @param array $args 参数列表
     * @return array
     */
    protected function getOptions(array $args): array
    {
        $options = [];
        foreach ($args as $arg) {
            if (strpos($arg, '--') !== 0) {
                continue;
            }
            $opt = substr($arg, 2);
            if (strpos($opt, '=') !== false) {
                [$name, $value] = explode('=', $opt, 2);
                $options[$name] = $value;
            } else {
                $options[$opt] = true;
            }
        }

        return $options;
    }

    /**
     * 输出指令用法
     *
     * @param Output $out 输出实例
     * @return void
     */
    protected function usage(Output $out)
    {
        $out->write('Usage:');
        $out->write('  queue:failed list [--connection=default] [--limit=20]   查看失败消息列表');
        $out->write('  queue:failed count [--connection=default]               查看失败消息数量');
        $out->write('  queue:failed retry --index=N [--connection=xxx]          重试指定下标的失败消息');
        $out->write('  queue:failed retry --all [--connection=xxx]              重试全部失败消息');
        $out->write('  queue:failed flush [--connection=xxx] [--force]          清空失败队列');
    }
}
