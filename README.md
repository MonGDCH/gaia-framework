# Gaia

基于 [workerman](https://github.com/walkor/workerman) 的多进程服务管理框架核心库。

Gaia 负责进程的定义、注册、启动与生命周期管理，并提供控制台指令、配置加载、钩子事件、插件体系和 phar/bin 打包能力，适合构建常驻内存的多进程服务（如 API 服务、队列消费、定时任务、WebSocket 服务等）。

## 特性

- 多进程管理：基于 `gaia\Process` 抽象类声明式定义进程，支持进程数、用户、协议、端口复用等配置
- 控制台指令：内置代码生成（make:*）、打包（build:*）、配置查看等指令，支持自定义指令加载
- 钩子事件：应用与进程全生命周期钩子（`app_init` / `app_start` / `process_start` / `process_error` 等）
- 插件体系：兼容 webman 风格插件的自动发现与安装（`support/**/Bootstrap.php`）
- 开发热重载：内置 Monitor 进程监听文件变更自动 reload，并支持进程内存超限自动重启
- 打包分发：一键打包 phar，或结合 [workerman 微型 PHP](https://www.workerman.net/download) 生成独立二进制文件

## 环境要求

- PHP >= 7.4
- [workerman/workerman](https://github.com/walkor/workerman) ^4.1 || ^5.1
- 依赖组件：`mongdch/mon-env`、`mongdch/mon-log`、`mongdch/mon-console`、`mongdch/mon-util`

> Linux/macOS 下建议安装 `posix`、`pcntl`、`event`（或 `libevent`/`swow` 等事件扩展）；Windows 下无需额外扩展，框架会以多入口文件方式运行进程。

## 安装

```bash
composer require mongdch/gaia-framework
```

安装/升级时框架会通过 `gaia\Install` 自动发布以下文件到项目根目录：

| 源文件 | 目标路径 | 说明 |
|--------|----------|------|
| `gaia` | `gaia` | 控制台入口脚本 |
| `support/app.php` | `config/app.php` | 应用默认配置 |
| `support/bootstrap.php` | `support/bootstrap.php` | 路径常量与错误级别定义 |
| `support/Plugin.php` | `support/Plugin.php` | 插件安装驱动 |

## 快速开始

### 1. 定义一个进程

在 `app/process/` 下创建进程类，继承 `gaia\Process`：

```php
<?php

namespace app\process;

use gaia\Process;
use Workerman\Worker;

class Demo extends Process
{
    protected static $processConfig = [
        // 监听协议端口，纯后台任务可留空
        'listen'     => 'websocket://0.0.0.0:2346',
        // 进程数
        'count'      => 4,
        // 是否允许进程重载
        'reloadable' => true,
    ];

    public function onWorkerStart(Worker $worker): void
    {
        // 进程启动后的业务初始化
    }

    public function onMessage($connection, $data)
    {
        $connection->send('hello gaia');
    }
}
```

进程配置支持的完整属性见 `gaia\Gaia::$property_map`（`count` / `user` / `group` / `reloadable` / `reusePort` / `transport` / `protocol` / `eventLoop`），事件回调支持 `onConnect` / `onMessage` / `onClose` / `onError` / `onBufferFull` / `onBufferDrain` / `onWebSocketConnect` / `onWorkerStart` / `onWorkerStop`。

### 2. 创建启动入口

```bash
php gaia make:bin demo
```

生成的 `bin/demo.php` 中声明要启动的进程：

```php
protected $process = [
    'demo' => \app\process\Demo::class,
];
```

### 3. 启动 / 停止 / 重载

```bash
php bin/demo.php start    # 前台启动（开发调试）
php bin/demo.php start -d # 守护进程启动
php bin/demo.php status   # 查看进程状态
php bin/demo.php reload   # 平滑重载
php bin/demo.php stop     # 停止
```

Linux 环境下未打包 phar 时会自动启动内置 Monitor 进程，监听 `app.monitor.paths` 中的文件变更并自动 reload；开发中可通过 `runtime/gaia/<app>_monitor.lock` 锁文件暂停扫描。

> **Windows 注意**：Windows 下不支持多进程计数与信号控制，框架会在 `runtime/gaia/windows/` 下为每个进程生成独立启动文件并统一托管，文件变更后自动重启全部子进程。

## 内置指令

| 指令 | 说明 |
|------|------|
| `version` (`v`) | 查看框架版本号 |
| `config:get [node]` | 查看配置，无参数输出全部配置 |
| `make:process <name>...` | 生成进程类文件到 `app/process/` |
| `make:cmd <name>...` | 生成自定义指令类到 `app/command/` |
| `make:controller <name>...` | 生成控制器类到 `app/controller/` |
| `make:dao <name>...` | 生成 Dao 类到 `app/dao/` |
| `make:bin <name>...` | 生成进程启动入口到 `bin/` |
| `build:phar` | 将项目打包为 phar（需 `phar.readonly=0`） |
| `build:bin [php版本]` | 基于 phar 生成独立二进制可执行文件 |
| `build:staticphp` | 基于 StaticPHP 构建零依赖单文件二进制，支持多平台交叉构建 |
| `build:doctor` | 构建环境体检（扩展、目录权限、下载源连通性与目标产物可用性）；`--download` 下载缺失的 spc，`--fix` 调用 `spc doctor --auto-fix` |
| `vendor:publish <namespace>` | 执行支持 Gaia 的扩展包 publish 操作 |

自定义指令放置于 `app/command/`（由 `COMMAND_PATH` 定义），框架会自动加载。

## 配置说明

配置文件位于 `config/`（由 `CONFIG_PATH` 定义），核心文件为 `config/app.php`：

```php
return [
    // 调试模式
    'debug'    => env('APP_DEBUG', true),
    // 时区
    'timezone' => 'PRC',
    // 热重载监控（Monitor 进程）
    'monitor'  => [
        'paths' => [APP_PATH, CONFIG_PATH, SUPPORT_PATH], // 监听目录
        'exts'  => ['php', 'html'],                       // 监听后缀
    ],
    // 框架钩子
    'hooks'    => [
        'app_init'      => [], // 应用初始化
        'app_start'     => [], // 应用启动
        'app_run'       => [], // 进程加载前
        'process_init'  => [], // 进程创建（参数：进程名，进程配置）
        'process_start' => [], // 子进程启动（参数：Worker 实例）
        'process_error' => [], // 进程异常（参数：['worker' => Worker, 'error' => Throwable]）
    ],
    // workerman 全局配置
    'worker'   => [
        'max_package_size' => 10 * 1024 * 1024, // 最大数据包
        'pid_file'         => 'gaia.pid',       // 主进程 PID 文件
        'stdout_file'      => 'stdout.log',     // 守护模式标准输出文件
        'log_file'         => 'workerman.log',  // workerman 日志文件
        'status_file'      => 'gaia.status',    // status 指令结果文件
        'event_loop_class' => '',               // 事件循环类，默认 Select
        'stop_timeout'     => 2,                // 停止超时秒数
    ],
    // phar / bin 打包配置
    'phar'     => [ /* 见 config/app.php 注释 */ ],
];
```

workerman 运行文件统一存放于 `runtime/gaia/workerman/<应用名>/`。

## 钩子事件

钩子在 `config/app.php` 的 `hooks` 节点注册，也可通过 `mon\util\Event` 运行时注册：

```php
Event::instance()->register([
    'process_error' => [MyHook::class, 'handle'],
]);
```

## 插件机制

兼容 webman 风格插件。扩展包需满足：

1. 提供命名空间下的 `Install` 类并定义 `GAIA_PLUGIN = true`
2. 提供 `support/<插件名>/Bootstrap.php` 且实现 `gaia\interfaces\PluginInterface`（`start()` 方法）

框架启动时（`support\Plugin::register()`）自动扫描 `support/` 下的一级插件目录并依次启动。

## 打包分发

```bash
# 打包 phar
php -d phar.readonly=0 ./gaia build:phar

# 打包独立二进制（自动下载对应版本微型 PHP，默认当前 PHP 版本，最低 8.1）
php -d phar.readonly=0 ./gaia build:bin 8.3
```

打包细节（排除目录/文件、混淆目录、签名算法、自定义 ini 等）在 `config/app.php` 的 `phar` 节点配置。phar 环境下运行时请将 `RUNTIME_PATH` 指向固定的可写绝对路径。

### StaticPHP 单文件构建

`build:staticphp` 会自动打包 phar、下载目标平台的预构建 `micro.sfx`（StaticPHP 3.0）并合并为单个可执行文件，可在 macOS / Linux / Windows 上交叉构建：

```bash
# 构建前体检：扩展、目录权限、下载源与目标产物是否可用
php -d phar.readonly=0 ./gaia build:doctor

# 当前平台 + 当前 PHP 版本
php -d phar.readonly=0 ./gaia build:staticphp

# 交叉构建 Linux 生产包
php -d phar.readonly=0 ./gaia build:staticphp --target=linux-x86_64 --php=8.4

# 需要 event/opcache 等扩展时使用 bulk 预置
php -d phar.readonly=0 ./gaia build:staticphp --target=linux-aarch64 --preset=bulk
```

| 参数 | 说明 |
| --- | --- |
| `--target` | `auto`、`linux-x86_64`、`linux-aarch64`、`macos-aarch64`、`macos-x86_64`、`windows-x64` |
| `--preset` | `auto`、`common`、`bulk`、`minimal`、`spc-max`、`spc-min`、`craft`，`auto` 在 Windows 下取 `spc-max`，其余取 `common` |
| `--php` | 目标 PHP 主次版本（`common` 提供 8.2–8.5），实际产物为该版本线的最新补丁版本 |
| `--extensions` | 仅 `craft` 模式生效，英文逗号分隔的扩展列表，覆盖 `spc.extensions` 配置 |
| `--entry` | phar 入口文件，默认 `gaia`（控制台）；指定为 `bin/http.php` 等应用入口时，产物直接执行该入口 |
| `--output` | 产物路径，默认 `build/{output_name}-{target}` |
| `--proxy` | 下载代理，留空时回退到 `SPC_PROXY` / `HTTPS_PROXY` / `HTTP_PROXY` 环境变量 |
| `--force` | 强制重新下载 `micro.sfx`；craft 模式下同时强制重新生成 `craft.yml` |
| `--skip-phar` | 复用已存在的 phar，跳过打包步骤 |
| `--spc-bin` | 指定已有的 spc 二进制路径，覆盖 `spc.binary` 配置 |
| `--no-download-spc` | 禁止自动下载 spc（内网/离线构建），缺失时直接报错 |

`common` 预置提供 `linux-x86_64`、`linux-aarch64`、`macos-aarch64`，不含 `event` / `opcache`；`bulk` 扩展更全但部分版本/平台不提供。构建完成后会输出 `build/manifest-{target}.json`（产物大小、sha256、PHP 版本、来源压缩包等），产物启动方式与 phar 一致：

```bash
./build/gaia-linux-x86_64 app start -d
```

### craft 模式（本地编译）

预构建未覆盖的扩展或 PHP 版本，可用 `craft` 预设调用 spc 在本地编译（**仅支持当前平台**，首次编译会下载 PHP 源码与依赖，耗时较长）：

```bash
php -d phar.readonly=0 ./gaia build:staticphp --preset=craft --extensions=curl,openssl,event,opcache
```

编译产物位于 `runtime/staticphp/craft/buildroot/bin/micro.sfx`，`craft.yml` 与 spc 二进制同样缓存在 `runtime/staticphp/craft`，可在 `config/app.php` 的 `phar.spc` 节点调整版本、扩展、`sapi` 与源码下载并发数。craft 需要本机具备编译工具链（`make`、`gcc`、`autoconf`、`automake`、`re2c`、`pkg-config`），可先用 `build:doctor --preset=craft` 检查缺失项，加 `--fix` 会调用 `spc doctor --auto-fix` 尝试自动修复，加 `--download` 会在缺失 spc 时先下载。

`craft.yml` 允许自行维护：已存在时不会被覆盖，只有在缺失或显式传 `--force` 时才重新生成。编译完成后再次执行 `build:staticphp`（`--preset` 为 `auto`、未指定 `--php`、目标为当前平台）会直接复用这份本地 craft 产物，不再下载预构建 `micro.sfx`。

### 指定入口与 Windows 双击启动

默认入口 `gaia` 是控制台，需要携带指令运行（`./gaia-linux-x86_64 app start -d`）。通过 `--entry` 指定应用入口后，产物启动时直接执行该入口，Windows 下双击 exe 即可在前台启动服务：

```bash
php -d phar.readonly=0 ./gaia build:staticphp --target=windows-x64 --entry=bin/http.php
```

`bin/` 默认不参与打包，指定入口时会把该入口文件单独写入 phar，无需调整 `exclude_dirs`。workerman 在 Windows 下无法在单个进程内运行多个 worker，框架会为每个进程启动一个自身实例并由主进程统一托管，因此单文件形态注册多个进程也能全部启动；但同一 worker 的 `count` 多进程与 `-d` 守护模式仍不支持。

### Windows 目标

`--target=windows-x64` 会自动映射到官方元数据中的 `win` 目标（压缩包为 `-micro-win.zip`），`--preset=auto` 在 Windows 目标下取 `spc-max`。craft 模式在 Windows 上会自动剔除 Unix 专属扩展（`pcntl`、`posix`、`event`、`uv`、`swow`、`swoole`、`readline`）并打印被剔除项。Windows 产物为前台运行，不支持 `-d` 守护模式与同一 worker 的 `count` 多进程；多个进程定义会由框架拆分为多个自身实例启动。

## 目录结构（应用项目）

```
project/
├── app/                # 业务代码
│   ├── command/        # 自定义指令
│   ├── controller/     # 控制器
│   ├── dao/            # Dao
│   └── process/        # 进程类
├── bin/                # 进程启动入口
├── build/              # 打包产物
├── config/             # 配置目录
├── runtime/            # 运行时文件（pid、日志、windows 进程文件等）
├── support/            # 扩展支持库与插件目录
├── gaia                # 控制台入口
└── composer.json
```

## LICENSE

MIT
