<?php

declare(strict_types=1);

namespace gaia;

use Phar;
use Throwable;
use mon\env\Env;
use mon\util\OS;
use mon\util\File;
use mon\util\Event;
use mon\env\Config;
use mon\log\Logger;
use Workerman\Worker;
use mon\util\Instance;
use mon\util\Container;
use gaia\process\Monitor;
use InvalidArgumentException;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use gaia\interfaces\ProcessInterface;

/**
 * 进程管理
 * 
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class Gaia
{
    use Instance;

    /**
     * 进程参数
     *
     * @var array
     */
    protected $property_map = [
        // 进程数
        'count',
        // 进程用户
        'user',
        // 进程用户组
        'group',
        // 是否允许进程重载
        'reloadable',
        // 是否允许端口复用
        'reusePort',
        // 通信协议
        'transport',
        // 连接的协议类
        'protocol',
        // 事件循环类
        'eventLoop'
    ];

    /**
     * 回调处理参数
     *
     * @var array
     */
    protected $callback_map = [
        // 建立连接时
        'onConnect',
        // 接收消息时
        'onMessage',
        // 断开连接时
        'onClose',
        // 连接发生错误时
        'onError',
        // 数据缓冲区满载时
        'onBufferFull',
        // 应用层发送缓冲区数据全部发送完成时
        'onBufferDrain',
        // websocket链接时
        'onWebSocketConnect'
    ];

    /**
     * 加载进程，运行程序
     *
     * @param string $path  进程加载文件路径
     * @param string $namespace 命名空间
     * @param boolean $monitor  是否启动监听进程
     * @return void
     */
    public function run(string $path = '', string $namespace = 'app\\process', bool $monitor = true)
    {
        // 加载进程
        $path = empty($path) ? (defined('PROCESS_PATH') ? PROCESS_PATH : './process') : $path;
        $path = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $process = [];
        if (!is_dir($path)) {
            throw new InvalidArgumentException('Process path not found: ' . $path);
        }

        $dir_iterator = new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS);
        $iterator = new RecursiveIteratorIterator($dir_iterator);
        /** @var RecursiveDirectoryIterator $iterator */
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            // 获取相对目录与命名空间
            $pathname = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file->getPathname());
            $relative = ltrim(str_replace($path, '', $pathname), DIRECTORY_SEPARATOR);
            $dirname = dirname($relative);
            $beforNamespace = ($dirname === '.' || $dirname === '') ? '' : '\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $dirname);
            $className = $namespace . $beforNamespace . '\\' . $file->getBasename('.php');
            if (!is_subclass_of($className, ProcessInterface::class)) {
                continue;
            }

            // 获取进程名
            $name = ($dirname === '.' || $dirname === '') ? '' : str_replace(DIRECTORY_SEPARATOR, '.', $dirname) . '.';
            $name = strtolower($name . $file->getBasename('.php'));
            $process[$name] = $className;
        }

        $this->runProcess($process, $monitor, App::name() ?: 'gaia');
    }

    /**
     * 启动进程
     *
     * @param array $process    启动进程列表 [['name' => 'process'], ...]
     * @param boolean $monitor  是否启动监听进程
     * @param string $dirName   win环境下生成进程文件保存二级目录
     * @return void
     */
    public function runProcess(array $process, bool $monitor = true, string $dirName = '')
    {
        $dirName = $dirName ?: App::name();
        // phar / 单文件环境下代码已打包，无需文件监听进程
        $monitor = $monitor && !defined('IN_PHAR');
        // Windows 单文件环境：workerman 单个进程只能运行一个 worker
        $singleFileWindows = OS::isWindows() && defined('IN_PHAR');
        // 子进程通过环境变量标记，只启动指定的单个进程
        $selected = $singleFileWindows ? getenv('GAIA_PROCESS_NAME') : false;

        if ($singleFileWindows && is_string($selected) && $selected !== '') {
            if (!isset($process[$selected])) {
                throw new InvalidArgumentException('Process: ' . $selected . ' not found');
            }
            $className = $process[$selected];
            if (!is_subclass_of($className, ProcessInterface::class)) {
                throw new InvalidArgumentException('Process: ' . $className . ' must be subclass of ' . ProcessInterface::class);
            }
            $this->bootstrap($selected, $className::getProcessConfig(), $className);
            Worker::runAll();
            return;
        }

        // 应用运行钩子
        Event::instance()->trigger('app_run');

        // Windows 单文件环境：多进程改为启动多个自身实例，单进程直接原生运行
        if ($singleFileWindows) {
            if (count($process) > 1) {
                $this->runSingleFileForWindows($process);
                return;
            }
            foreach ($process as $name => $className) {
                /** @var string $className */
                if (!is_subclass_of($className, ProcessInterface::class)) {
                    throw new InvalidArgumentException('Process: ' . $className . ' must be subclass of ' . ProcessInterface::class);
                }
                $this->bootstrap(strval($name), $className::getProcessConfig(), $className);
            }
            Worker::runAll();
            return;
        }

        // 加载进程
        $process_files = [];
        foreach ($process as $name => $className) {
            /** @var string $className */
            if (!is_subclass_of($className, ProcessInterface::class)) {
                throw new InvalidArgumentException('Process: ' . $className . ' must be subclass of ' . ProcessInterface::class);
            }

            // 转换进程名
            $name = strval($name);
            // 获取进程配置
            $config = $className::getProcessConfig();
            // 运行
            if (!OS::isWindows()) {
                // linux环境，交由 workerman 原生方式运行
                $this->bootstrap($name, $config, $className);
            } else {
                // windows环境
                $saveName = str_replace('.', '_', $name);
                $process_files[] = $this->createProcessFile($name, $className, $saveName, $dirName);
            }
        }

        // 非phar环境，运行内置monitor进程，启动进程
        $name = 'monitor';
        if (!OS::isWindows()) {
            // linux环境
            if ($monitor) {
                $this->bootstrap($name, Monitor::getProcessConfig(), Monitor::class);
            }
            Worker::runAll();
        } else {
            // windows环境
            if ($monitor) {
                $process_files[] = $this->createProcessFile($name, Monitor::class, $name, $dirName);
            }
            $this->runWin($process_files);
        }
    }

    /**
     * Windows 单文件环境启动多进程
     * workerman 在 Windows 下单个进程只能运行一个 worker，这里为每个进程启动一个自身实例，由主进程统一管理
     *
     * @param array $process
     * @return void
     */
    protected function runSingleFileForWindows(array $process)
    {
        $command = $this->buildSingleFileCommand();
        // 透传原始命令行参数，保持启动的指令一致
        $argv = $_SERVER['argv'] ?? ($GLOBALS['argv'] ?? []);
        array_shift($argv);

        $children = [];
        foreach ($process as $name => $className) {
            /** @var string $className */
            if (!is_subclass_of($className, ProcessInterface::class)) {
                throw new InvalidArgumentException('Process: ' . $className . ' must be subclass of ' . ProcessInterface::class);
            }

            $env = getenv();
            $env = is_array($env) ? $env : [];
            $env['GAIA_PROCESS_NAME'] = strval($name);

            $cmd = $command;
            foreach ($argv as $arg) {
                $cmd .= ' "' . str_replace('"', '\\"', strval($arg)) . '"';
            }

            $resource = proc_open($cmd, [STDIN, STDOUT, STDOUT], $pipes, null, $env, ['bypass_shell' => true]);
            if (!is_resource($resource)) {
                exit("Can not execute $cmd\r\n");
            }
            $children[strval($name)] = $resource;
        }

        // 主进程退出时一并结束子进程
        register_shutdown_function(function () use (&$children) {
            foreach ($children as $resource) {
                $status = proc_get_status($resource);
                if ($status['running']) {
                    @proc_terminate($resource, 9);
                }
            }
        });

        // 主进程保持运行，任一子进程退出则结束全部
        while (true) {
            sleep(1);
            foreach ($children as $resource) {
                $status = proc_get_status($resource);
                if (!$status['running']) {
                    $code = intval($status['exitcode']);
                    exit($code > 0 ? $code : 0);
                }
            }
        }
    }

    /**
     * 构建重新启动自身的命令
     * micro.sfx 单文件下 PHP_BINARY 为空，argv[0] 才是可执行文件；phar 则由 php 解释器执行
     *
     * @return string
     */
    protected function buildSingleFileCommand(): string
    {
        $argv = $_SERVER['argv'] ?? ($GLOBALS['argv'] ?? []);
        $self = isset($argv[0]) ? strval($argv[0]) : '';

        // micro.sfx 单文件，直接执行自身
        if (PHP_SAPI === 'micro' || PHP_BINARY === '') {
            return '"' . $self . '"';
        }

        // phar 由 php 解释器执行，需要带上 phar 文件路径
        $script = Phar::running(false) ?: $self;
        $command = '"' . PHP_BINARY . '"';
        if ($script !== '') {
            $command .= ' "' . $script . '"';
        }
        return $command;
    }

    /**
     * windows环境运行
     *
     * @param array $files
     * @return void
     */
    public function runWin(array $files)
    {
        $resource = $this->open_process($files);
        // windows环境需要重新创建监听服务
        $monitor = new Monitor();
        // 监听子进程状态与文件变更
        while (1) {
            sleep(1);
            $status = proc_get_status($resource);
            // 子进程退出，重新拉起
            if (!$status['running']) {
                proc_close($resource);
                $resource = $this->open_process($files);
                continue;
            }
            if ($monitor->checkAllFilesChange()) {
                $pid = $status['pid'];
                shell_exec("taskkill /F /T /PID $pid");
                proc_close($resource);
                $resource = $this->open_process($files);
            }
        }
    }

    /**
     * 运行一个进程
     *
     * @param string $name      进程名
     * @param array $config     配置信息
     * @param string $handler   业务回调对象名，优先使用config中的handler
     * @return void
     */
    public function bootstrap(string $name, array $config, string $handler = '')
    {
        // 进程启动钩子
        Event::instance()->trigger('process_init', $name, $config);
        // 创建worker
        $worker = new Worker($config['listen'] ?? null, $config['context'] ?? []);
        // 定义worker
        $worker->name = $name;
        foreach ($this->property_map as $property) {
            if (isset($config[$property])) {
                $worker->$property = $config[$property];
            }
        }
        // 进程启动
        $worker->onWorkerStart = function ($worker) use ($config, $handler) {
            try {
                // 执行自定义全局workerStart初始化业务
                $this->start($worker);
                // 绑定业务回调
                $handler = $config['handler'] ?? $handler;
                if ($handler) {
                    if (!class_exists($handler)) {
                        echo "process error: class {$handler} not exists\r\n";
                        return;
                    }
                    $instance = Container::instance()->make($handler, $config['constructor'] ?? []);
                    $this->bindWorker($worker, $instance);
                }
            } catch (Throwable $e) {
                Event::instance()->trigger('process_error', ['worker' => $worker, 'error' => $e]);
                throw $e;
            }
        };
    }

    /**
     * 执行全局初始化业务
     *
     * @param Worker $worker
     * @return void
     */
    protected function start(Worker $worker)
    {
        // 加载配置文件
        defined('ENV_PATH') && file_exists(ENV_PATH) && Env::load(ENV_PATH);
        defined('CONFIG_PATH') && Config::instance()->loadDir(CONFIG_PATH);
        // 定义时区
        date_default_timezone_set(Config::instance()->get('app.timezone', 'PRC'));
        // 初始化日志服务
        Logger::instance()->registerChannel(Config::instance()->get('log', []));
        // 执行初始化钩子
        Event::instance()->trigger('process_start', $worker);
    }

    /**
     * 绑定worker回调
     *
     * @param Worker $worker    worker实例
     * @param mixed $handler    回调实例
     * @return void
     */
    protected function bindWorker(Worker $worker, object $handler)
    {
        // 绑定事件回调
        foreach ($this->callback_map as $name) {
            if (method_exists($handler, $name) && is_callable([$handler, $name])) {
                $worker->$name = [$handler, $name];
            }
        }
        // 执行workerStart回调
        if (method_exists($handler, 'onWorkerStart') && is_callable([$handler, 'onWorkerStart'])) {
            $handler->onWorkerStart($worker);
        }
        // 绑定进程关闭回调
        if (method_exists($handler, 'onWorkerStop') && is_callable([$handler, 'onWorkerStop'])) {
            $worker->onWorkerStop = [$handler, 'onWorkerStop'];
        }
    }

    /**
     * 打开进程
     *
     * @param array $files  文件列表
     * @return resource
     */
    public function open_process(array $files)
    {
        $cmd = '"' . PHP_BINARY . '" ' . implode(' ', $files);
        $descriptorspec = [STDIN, STDOUT, STDOUT];
        $resource = proc_open($cmd, $descriptorspec, $pipes, null, null, ['bypass_shell' => true]);
        if (!$resource) {
            exit("Can not execute $cmd\r\n");
        }
        return $resource;
    }

    /**
     * 创建进程启动文件
     *
     * @param string $name  进程名
     * @param string $handlerName  回调名
     * @param string $saveName  保存文件名，默认为进程名
     * @param string $dirName   保存文件二级目录名
     * @return string
     */
    public function createProcessFile(string $name, string $handlerName, string $saveName = '', string $dirName = ''): string
    {
        $app = App::name();
        $config = "$handlerName::getProcessConfig()";
        $handler = "$handlerName::class";
        $autoloadFile = $dirName ? '/../../../../vendor/autoload.php' : '/../../../vendor/autoload.php';
        $tmp = <<<EOF
<?php

require_once __DIR__ . '$autoloadFile';

// 打开错误提示
ini_set('display_errors', 'on');
error_reporting(E_ALL);

// 重置opcache
if (is_callable('opcache_reset')) {
    opcache_reset();
}

// Gaia初始化
\gaia\App::initialize('$app');

// 初始化 workerman 全局配置
\gaia\App::initWorker(\mon\\env\Config::instance()->get('app.worker', []), '$app');

// Gaia插件注册
\support\Plugin::register();

// 创建启动进程
\gaia\Gaia::instance()->bootstrap('$name', $config, $handler);

// 启动程序
\Workerman\Worker::runAll();

EOF;

        $saveName = $saveName ?: $name;
        $savePath = '/gaia/windows' . ($dirName ? "/{$dirName}/" : '/') . 'start_' . $saveName . '.php';
        $fileName = (defined('RUNTIME_PATH') ? RUNTIME_PATH : './runtime') . $savePath;
        File::createFile($tmp, $fileName, false);
        return $fileName;
    }
}
