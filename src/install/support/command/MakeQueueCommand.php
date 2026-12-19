<?php

declare(strict_types=1);

namespace support\queue\command;

use mon\util\File;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;

/**
 * 生成队列处理器文件指令
 * 
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class MakeQueueCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'queue:make-queue';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Make queue app queue file util.';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'mon-queue';

    /**
     * 指令模板
     *
     * @var string
     */
    protected $cmd_tpl = <<<TPL
<?php

declare(strict_types=1);

namespace app\queue;

use Throwable;
use mon\util\Instance;
use support\queue\QueueService;
use gaia\queue\ConsumerInterface;

/**
 * %s 消息队列
 * 
 * Class %s
 * @author Mon <985558837@qq.com>
 * @copyright Gaia
 * @version 1.0.0 %s
 */
class %s implements ConsumerInterface
{
    use Instance;

    /**
     * 链接的队列配置名，空则使用默认队列配置
     *
     * @return string
     */
    public function connection(): string
    {
        return 'default';
    }

    /**
     * 监听的队列名
     *
     * @return string
     */
    public function queue(): string
    {
        return '%s';
    }

    /**
     * 队列描述信息
     *
     * @return string
     */
    public function describe(): string
    {
        return '%s 消息队列';
    }

    /**
     * 处理函数
     *
     * @param mixed \$data   队列参数
     * @return mixed
     */
    public function consume(\$data)
    {
        echo "投递消息 " . json_encode(\$data, JSON_UNESCAPED_UNICODE) . "\\n";
        return \$this->queue() . ' 消息处理成功!';
    }

    /**
     * 发送队列消息
     *
     * @param array \$data       队列参数
     * @param integer \$delay    队列延迟执行事件
     * @return bool 是否发送成功
     */
    public function sendQuery(array \$data = [], int \$delay = 0): bool
    {
        return QueueService::syncSend(\$this->queue(), \$data, \$delay, \$this->connection());
    }

    /**
     * 消费失败触发的回调(可选)，支持更改内部数据结构\$package的值，只需要将更改后的\$package return 即可。
     *
     * @param Throwable \$e      错误实例
     * @param array \$package    消息参数
     * @return mixed
     */
    public function onConsumeFailure(Throwable \$e, array \$package)
    {
        echo "队列 " . \$package['queue'] . " 消费失败\\n";
        echo \$e->getMessage(), "\\n";
    }

    /**
     * 消费成功触发的回调(可选)
     *
     * @param mixed \$result     响应结果
     * @param mixed \$package    消息参数
     * @return void
     */
    public function onConsumeSuccess(\$result, array \$package)
    {
        echo "队列：" . \$package['queue'] . " 消费成功\\n";
        echo "结果：" . \$result . "\\n";
    }
}
TPL;

    /**
     * 执行指令
     *
     * @param  Input  $input  输入实例
     * @param  Output $output 输出实例
     * @return mixed
     */
    public function execute(Input $input, Output $output)
    {
        $args = $input->getArgs();
        $now = date('Y-m-d');
        foreach ($args as $name) {
            $class = ucfirst($name);
            $className = $class . 'Queue';
            // 创建进程文件
            $path = APP_PATH . DIRECTORY_SEPARATOR . 'queue' . DIRECTORY_SEPARATOR . $className . '.php';
            if (file_exists($path)) {
                $output->write("Queue `{$name}` file exists!");
                return;
            }
            $content = sprintf($this->cmd_tpl, $name, $class, $now, $className, $name, $name);
            $save = File::createFile($content, $path, false);
            if (!$save) {
                $output->write("Make {$name} Queue file faild!");
                continue;
            }

            $output->write("Make {$name} Queue success!");
        }
    }
}
