<?php

declare(strict_types=1);

namespace gaia\command;

use Phar;
use mon\util\File;
use mon\env\Config;
use mon\util\Minifier;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;
use RecursiveCallbackFilterIterator;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

/**
 * 生成Phar包
 * 
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class BuildPharCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'build:phar';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Build packaged a project into phar';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'gaia';

    /**
     * 执行指令的接口方法
     *
     * @param Input $input		输入实例
     * @param Output $output	输出实例
     * @return mixed
     */
    public function execute(Input $input, Output $output)
    {
        // 是否启用phar扩展
        if (!class_exists(Phar::class, false)) {
            return $output->error("The 'phar' extension is required for build phar package");
        }
        // 是否支持phar生成
        if (ini_get('phar.readonly')) {
            return $output->error("The 'phar.readonly' is 'On', build phar must setting it 'Off' or exec with " . Output::WARING . " 'php -d phar.readonly=0 ./gaia build:phar'",);
        }

        // 保存路径
        $dir = Config::instance()->get('app.phar.build_path', ROOT_PATH . DIRECTORY_SEPARATOR . 'build');
        File::createDir($dir);
        // 移除原文件
        $phar_file = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . Config::instance()->get('app.phar.phar_name', 'gaia.phar');
        if (file_exists($phar_file)) {
            unlink($phar_file);
        }

        // 创建phar包
        $phar = new Phar($phar_file, Phar::KEY_AS_PATHNAME, 'gaia');
        // 开启缓冲区
        $phar->startBuffering();
        // 设置加密算法
        $phar->setSignatureAlgorithm(Config::instance()->get('app.phar.algorithm', Phar::SHA256));
        // 入口文件，指定 phar 加载的入口，如 bin/http.php，可用于单文件形态直接启动服务
        $entry = (string) ($input->getLopt('entry', '') ?: Config::instance()->get('app.phar.entry', 'gaia'));
        $entry = ltrim(str_replace('\\', '/', trim($entry)), '/');
        if ($entry === '') {
            return $output->error('The entry file can not be empty');
        }
        $entryFile = ROOT_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry);
        if (!is_file($entryFile)) {
            return $output->error('Entry file not found: ' . $entryFile);
        }
        // 压缩混淆处理
        $minifier = new Minifier();
        // 移除的目录
        $exclude_dirs = Config::instance()->get('app.phar.exclude_dirs', []);
        // 构建工具依赖不参与打包
        $exclude_dirs[] = 'vendor/mongdch/gaia-framework/src/build';
        // 排除的路径
        $exclude_paths = Config::instance()->get('app.phar.exclude_paths', []);
        // 排除文件名
        $exclude_files = Config::instance()->get('app.phar.exclude_files', []);
        // 自动排除以 . 开头的私有文件和目录（任意层级），避免逐个配置
        $exclude_dot = (bool) Config::instance()->get('app.phar.exclude_dot', true);
        // 以 . 开头但仍需打包的名称白名单
        $allow_dot = (array) Config::instance()->get('app.phar.allow_dot', []);
        // 构建指令等内部文件精确排除（用户侧可用 exclude_paths 写全等路径）
        $exclude_filePaths = array_merge(Config::instance()->get('app.phar.exclude_filePaths', []), [
            'vendor/mongdch/gaia-framework/src/command/BuildPharCommand.php',
            'vendor/mongdch/gaia-framework/src/command/BuildBinCommand.php',
            'vendor/mongdch/gaia-framework/src/command/BuildStaticPhpCommand.php',
            'vendor/mongdch/gaia-framework/src/command/BuildDoctorCommand.php',
            'vendor/mongdch/gaia-framework/src/command/MakeBinCommand.php',
            'vendor/mongdch/gaia-framework/src/command/MakeCmdCommand.php',
            'vendor/mongdch/gaia-framework/src/command/MakeProcessCommand.php',
            'vendor/mongdch/gaia-framework/src/command/MakeControllerCommand.php',
            'vendor/mongdch/gaia-framework/src/command/MakeDaoCommand.php',
            'vendor/mongdch/gaia-framework/src/command/VendorPublishCommand.php',
            'support/http/command/RouteCacheCommand.php',
            'support/http/command/RouteClearCommand.php',
        ]);
        $exclude_filePaths = array_map(function ($dir) {
            // 将目录分割符号\,/统一修改为 DIRECTORY_SEPARATOR
            return str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $dir);
        }, $exclude_filePaths);

        // 需要混淆的目录
        $obfuscate_dirs =  Config::instance()->get('app.phar.obfuscate_dirs', []);
        // 修正路径，统一分割符并去除尾部分割符
        $exclude_dirs = array_map(function ($dir) {
            return rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $dir), DIRECTORY_SEPARATOR);
        }, $exclude_dirs);
        $obfuscate_dirs = array_map(function ($dir) {
            return rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $dir), DIRECTORY_SEPARATOR);
        }, $obfuscate_dirs);

        // 遍历源码目录，处理并添加文件
        $output->spinBegin();
        $directory = new RecursiveDirectoryIterator(ROOT_PATH, RecursiveDirectoryIterator::SKIP_DOTS);
        if ($exclude_dot) {
            // 在遍历阶段直接剪枝：点目录连同子内容、点文件都不会进入 phar
            $directory = new RecursiveCallbackFilterIterator($directory, function ($current) use ($allow_dot) {
                $name = $current->getFilename();
                return !(str_starts_with($name, '.') && !in_array($name, $allow_dot, true));
            });
        }
        $iterator = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::SELF_FIRST);
        /** @var RecursiveDirectoryIterator $iterator */
        foreach ($iterator as $item) {
            $relativePath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $iterator->getSubPathname());
            $relativePath2 = str_replace(['\\', '/'], '/', $relativePath);
            $fileName = $item->getFilename();
            $pathName = $item->getPathname();
            if (in_array($relativePath, $exclude_filePaths)) {
                continue;
            }
            // 判断是否在排除文件或目录中，仅匹配目录完整层级，避免误伤同类前缀命名的目录
            foreach ($exclude_dirs as $pattern) {
                if ($relativePath === $pattern || strpos($relativePath, $pattern . DIRECTORY_SEPARATOR) === 0) {
                    continue 2;
                }
            }
            foreach ($exclude_paths as $pattern) {
                if (fnmatch($pattern, $relativePath2)) {
                    continue 2;
                }
            }
            foreach ($exclude_files as $pattern) {
                if (fnmatch($pattern, $fileName)) {
                    continue 2;
                }
            }

            // 写入空目录，避免空目录（如未定义指令的 app/command）打包后丢失，导致运行时读取目录失败
            if ($item->isDir()) {
                $phar->addEmptyDir($relativePath2);
                continue;
            }

            // 处理文件
            if ($item->getExtension() !== 'php') {
                // 非PHP文件，直接导入
                $phar->addFromString($relativePath, $minifier->file($pathName, true));
            } else {
                // 混淆文件目录，混淆处理
                $isObfuscate = false;
                foreach ($obfuscate_dirs as $pattern) {
                    if (strpos($relativePath, $pattern . DIRECTORY_SEPARATOR) === 0) {
                        // 混淆处理
                        $code = $minifier->file($pathName, true);
                        $phar->addFromString($relativePath, $code);
                        $isObfuscate = true;
                        $newPath = $dir . DIRECTORY_SEPARATOR . '/encode/' . $relativePath;
                        File::createFile($code, $newPath, false);
                        break;
                    }
                }
                // 直接导入
                if (!$isObfuscate) {
                    $phar->addFromString($relativePath, $minifier->file($pathName, false));
                }
            }

            $output->spin();
        }
        $output->spinEnd();

        $output->write('Files collect complete, begin add file to Phar.');

        // 入口文件可能位于被排除的目录（如 bin），需单独写入
        if (!$phar->offsetExists($entry)) {
            $phar->addFromString($entry, $minifier->file($entryFile, false));
        }

        // 设置加载器
        $phar->setStub("#!/usr/bin/env php
<?php
define('IN_PHAR', true);
Phar::mapPhar('gaia');
require 'phar://gaia/{$entry}';
__HALT_COMPILER();
");

        // 关闭缓存区
        $phar->stopBuffering();
        unset($phar);
        return $output->write("Save business code to the Phar archive, save to $phar_file");
    }
}
