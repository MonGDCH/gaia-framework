# Gaia

基于 [workerman](https://github.com/walkor/workerman) 的多进程服务管理框架核心库。

Gaia 负责进程的定义、注册、启动与生命周期管理，并提供控制台指令、配置加载、钩子事件、插件体系，以及 phar / 二进制 / StaticPHP 单文件三种打包能力，适合构建常驻内存的多进程服务（API 服务、队列消费、定时任务、WebSocket 服务等）。

## 特性

- **进程管理**：基于 `gaia\Process` 声明式定义进程，支持进程数、用户/用户组、协议、端口复用、事件循环等配置，也可通过 `handler` 指定业务回调类
- **控制台指令**：内置代码生成（`make:*`）、打包（`build:*`）、配置查看、版本查看等指令，支持自定义指令自动加载
- **钩子事件**：覆盖应用初始化、启动、进程创建/启动/异常全生命周期
- **插件体系**：兼容 webman 风格插件，自动发现 `support/*/Bootstrap.php` 并启动
- **开发热重载**：内置 Monitor 进程监听文件变更自动 reload，并支持进程内存超限自动重启
- **打包分发**：支持 phar、workerman 微型 PHP 二进制、StaticPHP 单文件（可交叉构建多平台产物），并支持本地 craft 自定义扩展编译

## 环境要求

- PHP >= 8.4
- [workerman/workerman](https://github.com/walkor/workerman) `^4.1 || ^5.1`
- 依赖组件：`mongdch/mon-env`、`mongdch/mon-log`、`mongdch/mon-console`、`mongdch/mon-util`

> Linux/macOS 下运行多进程需要 `posix`、`pcntl`，建议安装 `event`（或 `libevent`/`swow`）提升性能；Windows 下无需这些扩展，框架会以多入口文件方式运行进程。

## 安装

```bash
composer require mongdch/gaia-framework
```

安装/升级时框架通过 `gaia\Install` 自动发布以下文件：

| 源文件 | 目标路径 | 说明 |
| --- | --- | --- |
| `gaia` | `gaia` | 控制台入口脚本 |
| `support/app.php` | `config/app.php` | 应用默认配置 |
| `support/bootstrap.php` | `support/bootstrap.php` | 路径常量与错误级别定义 |
| `support/Plugin.php` | `support/Plugin.php` | 插件安装驱动 |

> 发布时会覆盖目标文件，`config/app.php` 如有自定义内容，升级前请注意备份或手动合并。

## 目录结构（应用项目）

```
project/
├── app/                # 业务代码
│   ├── command/        # 自定义指令
│   ├── controller/     # 控制器（make:controller 生成，依赖 HTTP 支持）
│   ├── dao/            # Dao（make:dao 生成，依赖 think-orm）
│   └── process/        # 进程类
├── bin/                # 进程启动入口
├── build/              # 打包产物
├── config/             # 配置目录
├── runtime/            # 运行时文件（pid、日志、缓存、Windows 进程文件等）
├── support/            # 扩展支持库与插件目录
├── gaia                # 控制台入口
└── composer.json
```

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
        // 监听地址，纯后台任务可留空
        'listen'     => 'websocket://0.0.0.0:2346',
        // 进程数（仅 Linux/macOS 有效）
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

也可以通过 `php gaia make:process demo` 生成模板。

### 2. 创建启动入口

```bash
php gaia make:bin demo
```

生成的 `bin/demo.php` 中声明要启动的进程：

```php
protected $name = 'demo';

protected $process = [
    'demo' => \app\process\Demo::class,
];

protected $supportPlugin = true;
```

入口脚本会依次执行 `App::init($name)`、`Plugin::register()`、`Gaia::instance()->runProcess($process)`。

### 3. 启动 / 停止 / 重载

```bash
php bin/demo.php start      # 前台启动（开发调试）
php bin/demo.php start -d   # 守护进程启动（Linux/macOS）
php bin/demo.php status     # 查看进程状态
php bin/demo.php reload     # 平滑重载
php bin/demo.php stop       # 停止
```

Linux/macOS 下未打包 phar 时会自动启动内置 Monitor 进程（`gaia\process\Monitor`），监听 `app.monitor.paths` 中的文件变更并自动 reload；文件扫描默认每秒一次，仅在非守护模式生效，内存检查在 Linux 下常驻。

## 进程配置与回调

`$processConfig` 支持的配置项：

| 配置 | 说明 |
| --- | --- |
| `listen` | 监听地址，如 `http://0.0.0.0:8080`、`websocket://0.0.0.0:2346`、`tcp://0.0.0.0:9000`，纯后台任务留空 |
| `context` | 传递给 `Worker` 构造函数的 socket 上下文参数 |
| `count` | 进程数，仅 Linux/macOS 有效，Windows 不支持 |
| `transport` | 传输协议，默认 `tcp` |
| `protocol` | 自定义协议类，如 `\Workerman\Protocols\Http::class` |
| `eventLoop` | 事件循环类，留空使用 workerman 默认 |
| `user` / `group` | 运行进程的用户 / 用户组，仅 Linux/macOS |
| `reusePort` | 是否开启端口复用 |
| `reloadable` | 是否允许 reload |
| `handler` | 业务回调类，覆盖进程类本身的方法绑定 |
| `constructor` | 创建 `handler` 时的构造参数数组 |

进程类（或 `handler` 类）可实现以下回调，框架会自动绑定：

`onWorkerStart`、`onConnect`、`onMessage`、`onClose`、`onError`、`onBufferFull`、`onBufferDrain`、`onWebSocketConnect`、`onWorkerStop`。

`gaia\Process` 还提供了监听地址解析方法：`getListen()`、`getListenScheme()`、`getListenHost()`、`getListenPort()`。

## 控制台指令

| 指令 | 说明 |
| --- | --- |
| `version`（别名 `v`） | 查看框架版本号 |
| `config:get [node]` | 查看配置，无参数输出全部配置 |
| `make:process <name>...` | 生成进程类到 `app/process/<Name>.php` |
| `make:cmd <name>...` | 生成自定义指令到 `app/command/<Name>Command.php` |
| `make:controller <name>...` | 生成控制器到 `app/controller/<Name>Controller.php`（需 HTTP 支持） |
| `make:dao <name>...` | 生成 Dao 到 `app/dao/<Name>Dao.php`（需 think-orm） |
| `make:bin <name>...` | 生成进程启动入口到 `bin/<name>.php` |
| `build:phar` | 将项目打包为 phar（需 `phar.readonly=0`） |
| `build:bin [php版本]` | 基于 workerman 微型 PHP 生成独立二进制 |
| `build:sfx` | 基于 StaticPHP 构建零依赖单文件 SFX 二进制 |
| `build:doctor` | 构建环境体检 |
| `vendor:publish <namespace>` | 执行扩展包的 `Install::publish()` 发布操作 |

`make:*` 指令支持一次传入多个名称，已存在的文件会跳过。自定义指令放置于 `app/command/`（由 `COMMAND_PATH` 定义），框架会自动加载。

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
        'lock'  => RUNTIME_PATH . '/monitor.lock',        // 暂停扫描锁文件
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
        'max_package_size'  => 10 * 1024 * 1024, // 最大数据包
        'pid_file'          => 'gaia.pid',       // 主进程 PID 文件
        'stdout_file'       => 'stdout.log',     // 守护模式标准输出文件
        'log_file'          => 'workerman.log',  // workerman 日志文件
        'status_file'       => 'gaia.status',    // status 指令结果文件
        'event_loop_class'  => '',               // 事件循环类，默认 Select
        'stop_timeout'      => 2,                // 停止超时秒数
    ],
    // phar / 二进制 / SFX 打包配置
    'phar'     => [ /* 见下文 */ ],
];
```

workerman 运行文件统一存放于 `runtime/gaia/workerman/<应用名>/`。

### 打包配置 `phar`

```php
'phar' => [
    // 打包输出目录
    'build_path'        => ROOT_PATH . DIRECTORY_SEPARATOR . 'build',
    // phar 文件名
    'phar_name'         => 'gaia.phar',
    // phar 入口文件，可指定 bin/http.php 等入口，使产物直接启动服务
    'entry'             => 'gaia',
    // build:bin 产物文件名
    'bin_name'          => 'gaia.bin',
    // phar 签名算法
    'algorithm'         => Phar::SHA256,

    // 排除目录：相对项目根目录，命中后整棵子树不打包（如 bin 只排除根目录的 bin）
    'exclude_dirs'      => ['bin', 'build', 'resource', 'public', 'runtime'],
    // 排除路径：按相对路径通配，任意层级生效，* 可跨目录
    'exclude_paths'     => ['*/test/*', '*/tests/*', '*/example/*', '*/examples/*', '*/demo/*', '*/phpunit/*'],
    // 排除文件：按文件名通配，任意层级生效
    'exclude_files'     => ['composer.json', 'composer.lock', 'composer.dev.json', 'LICENSE', '*.md', '*.example'],
    // 自动排除所有 . 开头的私有文件和目录（任意层级），如 .git、.env、.idea
    'exclude_dot'       => true,
    // 白名单：即使以 . 开头也允许打包的名称，需带开头的点（如 ['.well-known']）
    'allow_dot'         => [],

    // 需要混淆的目录（相对项目根目录）
    'obfuscate_dirs'    => ['app', 'support', 'config'],
    // 二进制运行时追加的自定义 ini
    'custom_ini'        => ['memory_limit=256M'],

    // build:bin 下载 workerman 微型 PHP 的域名与选项
    'download_host'     => 'download.workerman.net',
    'download_ssl'      => true,
    'download_hash'     => '',

    // build:sfx 预构建配置（见下文）
    'sfx'               => [ /* ... */ ],
    // build:sfx craft 模式配置（见下文）
    'spc'               => [ /* ... */ ],
],
```

排除规则说明：

| 配置 | 匹配方式 | 作用范围 |
| --- | --- | --- |
| `exclude_dirs` | 相对项目根目录的完整目录路径，精确或前缀匹配 | 目录及其全部子内容，如 `bin` 只影响根目录 `bin` |
| `exclude_paths` | `fnmatch` 匹配 `/` 分隔的相对路径 | 任意层级，`*` 可跨 `/`，如 `*/test/*` 匹配所有 `test` 目录内容 |
| `exclude_files` | `fnmatch` 匹配文件名（不含路径） | 任意层级，目录名同样参与匹配 |
| `exclude_dot` | 文件名/目录名是否以 `.` 开头 | 任意层级，点目录连同子内容一起剪枝 |
| `allow_dot` | 精确名称白名单 | 配合 `exclude_dot`，按名称放行 |

入口文件即使位于被排除的目录（如 `bin`），也会单独写入 phar。构建指令自身的文件会被框架固定排除，不会打进产物。

### SFX 预构建配置 `phar.sfx`

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `target` | `auto` | 目标平台，见 `build:sfx --target` |
| `preset` | `auto` | 预置组合，见 `build:sfx --preset` |
| `php_version` | 空 | 目标 PHP 主次版本，空则取当前 PHP 版本 |
| `mirror` | `https://dl.static-php.dev/v3/php-bin` | 预构建产物下载源 |
| `cache_path` | 空 | 缓存目录，空则 `runtime/staticphp` |
| `proxy` | 空 | 下载代理，空则读取 `SPC_PROXY` / `HTTPS_PROXY` / `HTTP_PROXY` |
| `verify` | `true` | 是否校验下载产物的 sha256 |
| `output_name` | `gaia` | 产物名称，自动追加平台后缀 |

预构建产物按「预置/平台/php 主次版本」缓存，命中后不再请求网络；需要刷新时加 `--force`。

### craft 配置 `phar.spc`

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `version` | `latest` | spc 版本 |
| `binary` | 空 | 自定义 spc 二进制路径，空则自动下载 |
| `base_url` | `https://dl.static-php.dev/v3/spc-bin` | spc 下载源 |
| `extensions` | 空 | 编译扩展列表，空则使用内置默认列表 |
| `packages` | 空 | 额外编译的依赖库，如 `freetype`、`libjpeg` |
| `sapi` | `['micro']` | 编译的 SAPI 列表 |
| `parallel` | `3` | 源码下载并发数 |

## 钩子事件

钩子在 `config/app.php` 的 `hooks` 节点注册，值为回调列表。回调可以是类名（默认调用其 `handler` 方法）或闭包：

```php
'hooks' => [
    'process_error' => [\app\hooks\ProcessHook::class],
    'process_start' => [
        function ($event, $worker) {
            // ...
        },
    ],
],
```

类回调需实现 `handler(string $event, ...$args)`，建议实现 `gaia\interfaces\HookInterface`；返回 `false` 会中断后续同事件回调。

| 钩子 | 触发时机 | 回调参数 |
| --- | --- | --- |
| `app_init` | 配置、worker 初始化后 | `($event)` |
| `app_start` | 指令加载完成后 | `($event)` |
| `app_run` | 加载进程前 | `($event)` |
| `process_init` | 创建 Worker 前 | `($event, string $name, array $config)` |
| `process_start` | 子进程 `onWorkerStart` 内、绑定业务回调前 | `($event, Worker $worker)` |
| `process_error` | `onWorkerStart` 初始化抛异常时 | `($event, array $context)`，`context` 含 `worker`、`error` |

运行期也可通过 `mon\util\Event` 注册：

```php
use mon\util\Event;

Event::instance()->listen('process_start', function ($event, $worker) {
    // ...
});
```

## 插件机制

兼容 webman 风格插件。框架启动时（`support\Plugin::register()`）扫描 `support/*/Bootstrap.php`，若类 `support\<目录名>\Bootstrap` 存在且实现 `gaia\interfaces\PluginInterface`，则调用其 `start()`。

插件扩展包需满足：

1. 提供命名空间下的 `Install` 类并定义 `const GAIA_PLUGIN = true`
2. 如需发布文件，提供 `Install::publish()`

通过 Composer 安装/升级/卸载时，扩展包需在 `composer.json` 的 scripts 中注册 `support\Plugin::install` / `update` / `uninstall`，对应事件才会自动调用其 `Install` 的 `install()` / `update()` / `uninstall()`；也可手动执行：

```bash
php gaia vendor:publish vendor/package
```

`support\Plugin` 同时提供 `copydir()`、`copyFile()`、`getRootPath()` 等发布辅助方法。

## 运行模式与平台差异

### Linux / macOS

- 框架在同一进程内创建所有 `Worker`，再调用 `Worker::runAll()`，交由 workerman 原生多进程管理
- 支持 `count`、`user`/`group`、信号控制的 `reload` / `stop`、`-d` 守护模式
- 非 phar 环境默认启用 Monitor 进程：文件变更自动 reload；Linux 下每 60 秒检查子进程内存，超过 `memory_limit` 的 80%（`memory_limit` 低于 30MB 时按 30MB 计算）时重启子进程
- 可通过 `app.monitor.lock` 锁文件暂停扫描（默认 `runtime/monitor.lock`）

### Windows（源码运行）

workerman 在 Windows 下不支持 fork/signal，框架采用多入口文件方式：

- 为每个进程在 `runtime/gaia/windows/<应用名>/` 下生成 `start_<进程名>.php`（进程名中的 `.` 会转为 `_`）
- 由主进程统一启动并托管，文件变更后自动重启全部子进程
- 不支持 `count` 多进程、`-d` 守护模式和信号式 `stop`/`status`

### Windows（phar / SFX 单文件）

workerman 单个进程只能运行一个 worker。框架会为每个进程启动一个自身实例，通过环境变量 `GAIA_PROCESS_NAME` 区分，并由主进程统一托管，因此单文件形态注册多个进程也能全部启动。

仍受以下限制：同一 worker 的 `count` 多进程、`-d` 守护模式不支持；多个进程监听同一端口时，Windows 没有类似 Linux 的内核负载均衡，建议使用不同端口或自行验证端口复用。

## 打包分发

### phar

```bash
php -d phar.readonly=0 ./gaia build:phar

# 指定入口，产物启动后直接执行该入口
php -d phar.readonly=0 ./gaia build:phar --entry=bin/http.php
```

打包逻辑、排除规则、混淆目录、签名算法、自定义 ini 等均由 `config/app.php` 的 `phar` 节点控制。phar 会定义 `IN_PHAR` 常量，`BASE_PATH` 指向 phar 文件，`ROOT_PATH` 指向 phar 所在目录；运行时请确保 `RUNTIME_PATH` 指向可写目录。

### workerman 微型 PHP 二进制（build:bin）

```bash
php -d phar.readonly=0 ./gaia build:bin 8.3
```

- 先执行 `build:phar`，再下载 `php{版本}.micro.sfx.zip` 并合并为 `build/gaia.bin`
- 版本参数省略时使用当前 PHP 版本，最低按 8.1 处理
- 下载域名、SSL、sha256 校验分别由 `phar.download_host`、`phar.download_ssl`、`phar.download_hash` 控制
- `download_ssl` 为 `true` 时需要 `openssl` 扩展；设为 `false` 时走明文 HTTP。构建期 HTTPS 下载默认不校验 TLS 证书
- 支持 `--entry`，会透传给 `build:phar` 指定入口
- 产物同样支持 Windows 单文件多进程拆分启动

### StaticPHP 单文件（build:sfx）

```bash
# 构建前体检
php -d phar.readonly=0 ./gaia build:doctor

# 当前平台 + 当前 PHP 版本
php -d phar.readonly=0 ./gaia build:sfx

# 交叉构建 Linux 生产包
php -d phar.readonly=0 ./gaia build:sfx --target=linux-x86_64 --php=8.4

# 使用 bulk 预置（扩展更全）
php -d phar.readonly=0 ./gaia build:sfx --target=linux-aarch64 --preset=bulk
```

构建流程：打包 phar → 准备目标平台 micro.sfx（预构建下载或本地 craft）→ 合并为单文件产物。

| 参数 | 说明 |
| --- | --- |
| `--target` | `auto`、`linux-x86_64`、`linux-aarch64`、`macos-x86_64`、`macos-aarch64`、`windows-x64`，支持 `linux`、`macos`、`win` 等别名 |
| `--preset` | `auto`、`common`、`bulk`、`minimal`、`spc-max`、`spc-min`、`craft`；`auto` 在 Windows 下取 `spc-max`，其余取 `common` |
| `--php` | 目标 PHP 主次版本，实际产物为该版本线的最新补丁版本 |
| `--extensions` | 仅 `craft` 生效，追加扩展列表（英文逗号分隔） |
| `--packages` | 仅 `craft` 生效，追加依赖库（英文逗号分隔） |
| `--entry` | phar 入口文件，默认 `gaia`；可指定 `bin/http.php` 等入口 |
| `--output` | 产物路径，默认 `build/{output_name}-{target}` |
| `--proxy` | 下载代理，空则读取 `SPC_PROXY` / `HTTPS_PROXY` / `HTTP_PROXY` |
| `--force` | 强制重新下载 micro.sfx；craft 下同时强制重新生成 `craft.yml` |
| `--skip-phar` | 复用已存在的 phar，跳过打包步骤 |
| `--spc-bin` | 指定已有 spc 二进制路径 |
| `--no-download-spc` | 禁止自动下载 spc，缺失时直接报错 |

预构建产物缓存在 `runtime/staticphp/<preset>/<target>/php-<minor>/`，包含 `micro.sfx` 与 `meta.json`；首次下载后再次构建不会联网。

#### craft 模式（本地编译）

预构建未覆盖的扩展或 PHP 版本，可用 `craft` 预设本地编译（仅支持当前平台，首次编译会下载 PHP 源码与依赖，耗时较长）：

```bash
php -d phar.readonly=0 ./gaia build:sfx --preset=craft --extensions=curl,openssl,event,opcache
```

需要 GD 的 FreeType 能力（`imagettftext`，如验证码、文字水印）时，预构建的 `spc-max` 只启用了 GD、未包含 FreeType，需在 craft 中加入 `gd` 扩展和 `freetype` 依赖库：

```bash
php -d phar.readonly=0 ./gaia build:sfx --preset=craft --extensions=gd --packages=freetype
```

也可以固定写入 `config/app.php` 的 `phar.spc.extensions` / `phar.spc.packages`。

编译产物位于 `runtime/staticphp/craft/buildroot/bin/micro.sfx`，`craft.yml` 缓存在 `runtime/staticphp/craft`，spc 二进制缓存在 `runtime/staticphp/spc`。`craft.yml` 已存在时不会被覆盖，只有缺失或显式 `--force` 时才重新生成。craft 需要本机具备编译工具链（Linux/macOS 下为 `make`、`gcc`、`autoconf`、`automake`、`re2c`、`pkg-config` 等，Windows 下为 Visual Studio Build Tools / MSVC），可先用 `build:doctor --preset=craft` 检查，加 `--fix` 会调用 `spc doctor --auto-fix`，加 `--download` 会先下载缺失的 spc。

编译完成后，再次执行 `build:sfx`（`--preset=auto`、未指定 `--php`、目标为当前平台、未加 `--force`）会直接复用本地 craft 产物。

#### 产物与清单

构建完成后会输出 `build/manifest-{target}.json`，包含产物大小、sha256、PHP 版本、来源压缩包、入口、自定义 ini 等信息。产物启动方式与 phar 一致：

```bash
./build/gaia-linux-x86_64 app start -d
```

指定 `--entry=bin/http.php` 后，产物启动时直接执行该入口，Windows 下双击 exe 即可前台启动服务：

```bash
php -d phar.readonly=0 ./gaia build:sfx --target=windows-x64 --entry=bin/http.php
```

### 构建体检（build:doctor）

`build:doctor` 会检查 PHP/平台、phar/zlib/openssl/curl 扩展、`phar.readonly`、构建与缓存目录权限、workerman 运行扩展，以及 SFX 目标产物、缓存和 craft 工具链：

```bash
php -d phar.readonly=0 ./gaia build:doctor
php -d phar.readonly=0 ./gaia build:doctor --preset=craft --fix
```

支持 `--target`、`--preset`、`--php`、`--proxy`、`--download`、`--fix`、`--extensions`、`--spc-bin`、`--no-download-spc`；存在 `FAIL` 项时返回非 0 退出码。

## 注意事项

- `build:phar`、`build:bin`、`build:sfx` 需要 `phar.readonly=0`，可通过 `php -d phar.readonly=0 ./gaia ...` 执行
- phar / 单文件运行时，`runtime` 目录需可写，且建议使用固定的绝对路径
- `make:controller`、`make:dao` 生成的模板分别依赖 HTTP 支持（`support\http\Controller`）与 `mon\thinkORM`，未安装对应扩展包时需自行调整
- 构建指令文件在打包时会被自动排除，因此运行态产物中不包含 `build:*` 指令
- 构建期 HTTPS 下载（`build:bin` / `build:sfx` / `build:doctor`）默认不校验 TLS 证书

## LICENSE

MIT
