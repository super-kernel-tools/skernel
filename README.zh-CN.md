<p align="right">
  <a href="README.md">English</a> | <strong>中文文档</strong>
</p>

# SKERNEL

`super-kernel/skernel` 即 SKERNEL，是 SuperKernel 应用的命令行项目工具。它本身也是用 SuperKernel 构建的控制台应用，以独立的二进制文件发布。

> [!NOTE]
> SKERNEL 仍在积极开发中。目前提供 `new`、`composer`、`exec`、`php`、`run`、`start`、`test`、`build`、`package`、`clean` 和 `self-update` 命令，并运行项目自己声明的命令。控制台另有 `help`、`list` 和 `completion` 命令，以及 `--version` 选项。二进制文件通过本仓库的 [GitHub Releases](https://github.com/super-kernel-tools/skernel/releases) 发布。

## 安装

SKERNEL 是一个不需要 PHP 的独立二进制，分三步安装：

1. 从[最新发布](https://github.com/super-kernel-tools/skernel/releases/latest)下载适合你平台的二进制（平台有 `linux-x86_64`、`linux-aarch64`、`macos-aarch64` 和 `macos-x86_64`），并赋予执行权限：

   ```bash
   curl -fsSL -o skernel https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64
   chmod +x skernel
   ```

2. 把它移到 `PATH` 中的某个目录，例如 `~/.local/bin`，并确认 shell 能找到它：

   ```bash
   mkdir -p ~/.local/bin && mv skernel ~/.local/bin/
   skernel --version
   ```

3. 启用 shell 补全，这样按 Tab 就能补全 SKERNEL 的命令及其选项。bash 把这一行加入 `~/.bashrc`（只需一次），然后打开新的 shell；zsh 和 fish 的写法见 [Shell 补全](#shell-补全)。安装包和 Homebrew 会自行安装补全，所以这一步只适用于独立二进制：

   ```bash
   echo 'eval "$(skernel completion bash)"' >> ~/.bashrc
   ```

### apt 与 dnf 安装包

每个发布还为 `linux-x86_64` 和 `linux-aarch64` 提供 SKERNEL 的 `.deb` 和 `.rpm` 安装包，命名方式与二进制相同，例如 `skernel-linux-x86_64.deb`，由系统的包管理器负责安装、升级和卸载。二进制是静态链接的，所以安装包不依赖任何其他包，也不运行任何脚本。它把二进制安装为 `/usr/libexec/skernel/skernel`，让 `/usr/bin/skernel` 链接到它，并在旁边放一个名为 `INSTALLER` 的文件，告诉 [`self-update`](#self-update) 是哪个包管理器安装了 SKERNEL。它还把 bash、zsh 和 fish 的补全脚本安装到各个 shell 加载它们的位置，这样在新的 shell 中按 Tab 就能补全 SKERNEL，详见 [Shell 补全](#shell-补全)。SKERNEL 仍以你的用户身份运行，下载和构建的所有内容仍放在你的主目录下它自己的主目录 `~/.skernel` 中，详见[受管 PHP](#受管-php)。

在 Debian 或 Ubuntu 上：

```bash
curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.deb
sudo apt install ./skernel-linux-x86_64.deb
```

在 Fedora 上：

```bash
curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.rpm
sudo dnf install ./skernel-linux-x86_64.rpm
```

同样的命令可以把 SKERNEL 升级到更新的发布。安装包的版本就是发布的版本，预发布部分前用 `~`，例如 `1.0.0-rc.23` 对应 `1.0.0~rc.23`，这样 apt 和 dnf 会把它排在 `1.0.0` 之前。用 `sudo apt purge skernel` 或 `sudo dnf remove skernel` 卸载 SKERNEL。二者都不会动 `~/.skernel`，也不会动这台机器上其他位置的独立 SKERNEL，后者仍会自行更新。

### Homebrew

在 macOS 上，以及装有 Homebrew 的 Linux 上，从 SKERNEL 的 tap [super-kernel-tools/homebrew-tap](https://github.com/super-kernel-tools/homebrew-tap) 安装 SKERNEL，并用 Homebrew 升级：

```bash
brew install super-kernel-tools/tap/skernel
brew upgrade skernel
```

该 formula 安装发布为当前机器平台提供的二进制，并按其 SHA-256 摘要校验；二进制放在 keg 的 `libexec` 中，旁边是 `INSTALLER` 文件，并链接到 Homebrew 的 `bin`。它还把 bash、zsh 和 fish 的补全脚本安装到 Homebrew 的补全目录中，详见 [Shell 补全](#shell-补全)。每个发布在发布时更新该 formula。`brew uninstall skernel` 将其卸载；与安装包一样，`~/.skernel` 和其他位置的独立 SKERNEL 都会保留。

### 校验下载

每个发布中的每个二进制和安装包都带有 GitHub 构建证明（build attestation），记录它是由本仓库的发布工作流从该发布的标签构建出来的。使用 [GitHub CLI](https://cli.github.com) 在使用之前校验下载的文件：

```bash
gh attestation verify skernel-linux-x86_64.deb -R super-kernel-tools/skernel
```

如果文件不是由该工作流构建的，或者之后被改动过，校验会失败。apt 和 dnf 不检查构建证明，安装包也没有用密钥签名。

### Shell 补全

SKERNEL 可以在 bash、zsh 和 fish 中补全命令及其选项。

通过 `.deb` 或 `.rpm` 安装包安装时，无需添加任何内容，新的 shell 中补全即可使用。安装包把每个 shell 的脚本安装到该 shell 加载它的位置：`/usr/share/bash-completion/completions/skernel`；zsh 存放软件包补全的目录中的 `_skernel`，`.deb` 为 `/usr/share/zsh/vendor-completions`，`.rpm` 为 `/usr/share/zsh/site-functions`；以及 `/usr/share/fish/vendor_completions.d/skernel.fish`。bash 需要 `bash-completion` 软件包，zsh 需要运行 `compinit`，大多数 zsh 配置都会运行它。

通过 Homebrew 安装时，formula 把同样的脚本安装到 Homebrew 的补全目录中。用 Homebrew 安装的 fish 直接读取它们；bash、zsh 以及以其他方式安装的 fish，需要按 Homebrew 的 [Shell Completion](https://docs.brew.sh/Shell-Completion) 指南设置好 shell 后才会读取。

使用独立二进制时，把对应的一行加入所用 shell 的配置文件，然后打开新的 shell。

bash 加入 `~/.bashrc`，脚本需要 `bash-completion` 软件包：

```bash
eval "$(skernel completion bash)"
```

zsh 加入 `~/.zshrc`，放在 `compinit` 之后：

```zsh
eval "$(skernel completion zsh)"
```

fish 加入 `~/.config/fish/config.fish`：

```fish
eval "$(skernel completion fish)"
```

按 Tab 只补全 SKERNEL 自己知道的内容：它的命令、命令的选项，以及 SKERNEL 为某个选项或参数定义的取值，例如 `completion` 的 shell、`help` 的命令名和 `list --format` 的格式。命令转交给其他程序的参数不会得到任何补全，也就是 `composer`、`exec`、`php`、`run`、`start`、`test` 以及项目声明的命令的参数；`--` 之后的内容同样如此。项目声明的命令也不会出现在补全中，因为找到它们需要读取项目的配置文件：补全不读取文件、不启动程序，也不使用网络。

有了这些行，每个新的 shell 都会向 SKERNEL 获取脚本，因此 `self-update` 之后补全仍保持最新；安装包和 Homebrew 每次升级时都会安装新的脚本。`skernel completion --help` 还说明了如何把脚本安装成文件。

## 控制台

不带命令运行 SKERNEL 会打印总览：SKERNEL 标志、用法、选项和命令。`--help`、`help` 和 `list` 打印的内容相同。在声明了自有命令的项目中，总览会在 SKERNEL 的命令之后，以 `Project commands` 为标题列出这些命令。在命令之后加 `--help`，或在命令名之前加 `help`，会说明该命令并给出示例：

```bash
skernel --help
skernel composer --help
skernel help composer
```

raw、JSON、XML 和 Markdown 格式的列表、按命名空间列出的列表以及命令帮助都不打印标志。`--version` 输出 `SKERNEL`，包声明了版本时后面跟上版本号。

SKERNEL 把 WARNING 及以上级别的日志（包括框架的异常报告）写到 STDERR，STDOUT 只承载命令本身的输出；例如 `list --format=json` 在 STDOUT 上输出的就是纯 JSON。

在支持颜色的终端上，SKERNEL 会给输出着色：命令结果为绿色，回退、重启这类提示为黄色，错误显示在红底上，日志记录按级别着色。SKERNEL 显示的 Composer 和 static-php-cli 输出，与 SKERNEL 自己的输出同时着色。输出到管道或文件时保持纯文本。`--ansi` 强制着色，`--no-ansi` 关闭着色；也遵循 `NO_COLOR` 和 `FORCE_COLOR` 环境变量。

每次下载之前，SKERNEL 会在 STDERR 上说明下载什么、从哪个主机下载。输出着色时，随后用进度条显示已收到多少、速度多快，直到下载结束：

```text
Downloading SKERNEL 1.0.0 for linux-x86_64 from github.com.
  6.2 MB of 17.8 MB [=========>------------------]  34%  1.2 MB/s
```

连续三秒没有收到数据时，进度条不再显示速度，而是显示已有多久没有数据。纯文本输出则每十秒写一行同样的信息，因此很快完成的下载不会多出内容。按 Ctrl+C 会停止下载，不会留下未完成的文件。

选项不存在、找不到项目这类失败，会在 STDERR 上打印一条简短的提示，后面跟着正在运行的命令的用法，例如 `skernel new [--composer COMPOSER] [--] <directory>`，退出码为 1；命令不存在时只打印提示。加上 `-v` 时还会显示异常类名和堆栈。

SKERNEL 等待它运行的程序（例如 Composer、构建的各个进程或 `exec` 的程序）时，Ctrl+C 和 SIGTERM 会先停止该程序：先发送 SIGTERM，10 秒后发送 SIGKILL，因此 SKERNEL 启动的程序都不会继续运行。随后 SKERNEL 以 128 加信号编号的退出码退出（Ctrl+C 之后为 130），且不报告错误。`run`、`start`、`test` 以及项目声明的命令以同样的方式停止它们的应用或步骤，并以其退出码退出。

各命令处理的是当前目录中的 SuperKernel 应用，或全局选项 `-d`/`--working-dir` 指定的目录中的应用。

## 配置文件

项目供 SKERNEL 各命令使用的设置放在项目根目录的两个文件中：`skernel.json.dist` 保存项目共享的设置，随项目提交；`skernel.json` 保存本机自己的设置，被项目忽略。SKERNEL 读取叠加在 `skernel.json.dist` 之上的 `skernel.json`：对象逐键合并，列表或单个值则替换下层的值。因此，本地文件以对象形式声明的命令只改变它写出的设置，以单个步骤或步骤列表形式声明的命令则替换共享的命令。共享的 `start` 写成 `{"steps": "run swoole:start"}` 时，下面这样的本地 `skernel.json` 无需重复步骤，就能让它监视项目文件；如果共享的 `start` 写成 `"run swoole:start"`，这个对象就会替换那些步骤，SKERNEL 也会给出相应提示：

```json
{
    "commands": {
        "start": {"watch": true}
    }
}
```

这些设置没有命令行选项：命令行只用全局选项 `-d`/`--working-dir` 说明在哪里工作，并在 `--` 之后把参数转交给应用或其他程序。全部设置如下：

```json
{
    "$schema": "https://raw.githubusercontent.com/super-kernel-tools/skernel/main/skernel.schema.json",
    "php": "8.4",
    "prebuilt": true,
    "composer": "composer",
    "ini": {"memory_limit": "512M"},
    "commands": {
        "start": {
            "steps": "run swoole:start",
            "description": "Start the Swoole server",
            "watch": true,
            "watch-files": ["*.php", ".env", ".env.*", "composer.json", "composer.lock"]
        },
        "test": ["build", "exec phpunit"],
        "format:check": "exec php-cs-fixer -- check"
    },
    "build": {
        "after": "format:check"
    },
    "package": {
        "runtime": "build/micro.sfx",
        "output": "target/my-app",
        "dev": false,
        "phar": false,
        "before": "test"
    }
}
```

| 键 | 使用者 | 默认值 |
| --- | --- | --- |
| `php` | `build`、`run`、`package`、`exec`、`php` | 根包 `require.php` 允许的最新 PHP 版本，见[受管 PHP](#受管-php) |
| `prebuilt` | `build`、`run`、`package`、`exec`、`php`、`composer` | `true`：SKERNEL 主目录中还没有、也无法用其中的零件链接出的受管 PHP，在零件仓库提供零件时用预构建的零件链接出来，见[受管 PHP](#受管-php) |
| `composer` | `build`、`run`、`package`、`composer` | SKERNEL 找到的第一个可用的 Composer 2，否则是它自己的，与 [`new`](#new) 相同；[`composer`](#composer) 使用 SKERNEL 自己的 |
| `ini` | `build`、`run`、`package`、`exec`、`php` | 无：受管 PHP 以 PHP 的默认设置启动，见[受管 PHP](#受管-php) |
| `commands` | `start`、`test` 以及项目声明的命令 | 无，见[项目命令](#项目命令) |
| `build.before`、`build.after` | `build`、`run`、`package` 以及会构建的步骤 | 无 |
| `package.runtime` | `package` | 受管 micro 运行时 |
| `package.output` | `package` | `target/<name>`，PHAR 为 `target/<name>.phar` |
| `package.dev` | `package` | `false` |
| `package.phar` | `package` | `false` |
| `package.before`、`package.after` | `package` | 无 |

两个文件都没有写出的设置，以及没有这两个文件的项目的所有设置，都取默认值。相对路径相对于项目根目录解析；不含 `/` 的 `composer` 值是在 `PATH` 中查找的名称。每个文件本身都必须有效，合在一起时还必须为每个命令声明步骤。出现未知的键、类型不对的值（包括 `null`）或无法运行的步骤时，命令会停止，并给出包含文件名和键名的提示；原先的 `run` 设置会得到一条提示，说明监视功能移到了哪里。[`skernel.schema.json`](skernel.schema.json) 为支持 JSON Schema 的编辑器分别描述每个文件，所以它接受不含 `steps` 的命令对象，例如上面的本地文件；两个文件合在一起是否为每个命令声明了步骤，由 SKERNEL 检查。

## 项目命令

项目在配置文件的 `commands` 中声明自己的命令。每个命令以 `skernel <name>` 运行，作用于当前目录的项目或 `-d`/`--working-dir` 指定的项目，`skernel list` 会在 `Project commands` 下列出它。无法读取配置文件时，`list` 照常列出 SKERNEL 自己的命令，在 STDERR 上用一行说明原因，退出码为 0；运行项目命令时会打印原因。`start` 和 `test` 是 SKERNEL 自己的命令，项目以同样的方式声明它们的步骤，见 [start 和 test](#start-和-test)。

命令可以是一个步骤、一个步骤列表，或一个包含 `steps` 和以下设置的对象：`description` 是 `list` 和该命令的帮助按原样显示的说明，默认是一行列出其步骤的文字；`watch` 表示项目变化时是否从头再来，默认为 `false`；`watch-files` 是它监视的文件的模式。

```json
{
    "commands": {
        "test": ["build", "exec phpunit"],
        "lint": "exec php-cs-fixer -- check",
        "ci": ["lint", "test"],
        "greet": [["run", "app:greet", "Ada Lovelace"]]
    }
}
```

步骤是一条 SKERNEL 命令，写法与在命令行上跟在 `skernel` 之后的词相同，并以 SKERNEL 的身份在项目目录中运行：`build`、`clean`、`composer`、`exec`、`package`、`php`、`run`、`start`、`test`，或项目声明的命令。步骤是以空格分隔的一串词；某个词含有空格时，写成词的列表，在步骤列表中就是列表里的列表，如上面的 `greet`；步骤列表中不以命令名开头的字符串会得到一条说明这一点的提示。整个过程不经过 shell，所以步骤中没有管道、变量或引号，不过命令的帮助会按 shell 的读法显示每个步骤，含有空格或 shell 字符的词加上引号；它运行的每个程序都由 SKERNEL 管理：`run` 运行应用，`composer` 运行 Composer，`exec` 运行项目依赖中的 PHP 程序，`php` 运行受管 PHP 本身。项目自己的逻辑应当写成应用的控制台命令，由 `run` 步骤启动。步骤只作用于自己的项目，不能用 `-d` 或 `--working-dir` 指定其他目录；给应用或其他程序的选项放在 `--` 之后，与命令行上一样。

命令名由小写字母和数字组成，用 `-`、`_` 或 `:` 连接，例如 `format:check`。SKERNEL 其他命令的名称不能声明，SKERNEL 留作后用的 `deploy` 和 `install` 也不能声明。

命令按顺序运行它的步骤，有终端时使用终端。第一个失败的步骤会以它的退出码结束命令；否则命令以 0 退出。命令之后的参数交给它的最后一个步骤，步骤中没有 `--` 时 SKERNEL 会先加上一个，所以当 `test` 是 `["build", "exec phpunit"]` 时，`skernel test -- --filter=Route` 最后运行的是 `exec phpunit -- --filter=Route`。每个步骤都会得到 SKERNEL 的 `--ansi` 或 `--no-ansi`，从而与 SKERNEL 同时着色；SKERNEL 以非交互方式运行时，步骤还会得到 `--no-interaction`。Ctrl+C 和 SIGTERM 会停止正在运行的步骤，步骤在收到 SIGKILL 之前有 15 秒时间，以便先停止它自己运行的程序。

`watch` 为 `true` 的命令会在被监视的文件变化时从第一个步骤重新开始。它每秒检查一次名称匹配 `watch-files` 中某个模式（可用 `*`、`?` 和 `[...]`）的文件，默认是 PHP 文件、`.env` 和 `.env.*` 文件、`composer.json` 以及 `composer.lock`。它总是跳过 vendor 目录、`target/` 和名称以点开头的目录，所以运行中的应用写入日志和缓存不会触发重启。发生变化时，它停止正在运行的步骤，再从第一个步骤开始；某个步骤失败或最后一个步骤退出后，它等待下一次变化。Ctrl+C 和 SIGTERM 会结束它。

`build` 和 `package` 会在各自的工作前后运行步骤。`build.before` 在 Composer 重新生成 autoloader 之前运行，`build.after` 在写出构建产物之后运行，无论构建在哪里进行：`build`、`run` 以及会构建的步骤在项目中构建，`package` 则在它构建的副本中构建，SKERNEL 会把项目的设置放进副本供这些步骤使用。`package.before` 在复制项目之前于项目中运行，`package.after` 在写出包之后运行。这些步骤写到命令在 STDERR 上的输出中，不使用终端，也不提问；第一个失败的步骤会停止命令，并给出指明该步骤的提示。构建前后的步骤不能构建、打包或运行项目，打包前后的步骤不能打包项目。

加载配置时会检查步骤：不指向任何命令的步骤、通过步骤回到自身的命令、构建或打包前后触及不允许命令的步骤，以及运行项目未声明的 `start` 或 `test` 的步骤，都会让命令停止，并给出包含文件名和键名的提示。

## 受管 PHP

SKERNEL 用自己构建的静态 PHP 来构建、运行和打包项目，而不是系统上的 PHP。`php` 设置把版本写成 `major.minor`（例如 `8.4`）时，选用 php.net 上该分支的最新发布；写成 `major.minor.patch`（例如 `8.4.27`）时精确使用该版本。不指定版本时，SKERNEL 选用满足根包 `require.php` 的最新受支持 PHP 版本。

构建出的 PHP 包含项目安装所需的扩展，也就是根清单中、已安装时的开发依赖中，以及每个已安装包中的 `ext-*` 要求，另外再加上打包所需的 `phar` 和 `build` 所需的 `tokenizer`。SKERNEL 使用固定版本的 [static-php-cli](https://github.com/crazywhalecc/static-php-cli)，按平台、版本和扩展组合各构建一次，产出静态 PHP CLI 和用于独立二进制的 micro 运行时，之后重复使用。micro 运行时把 `PHP_SAPI` 报告为 `cli`，所以独立二进制可以启动要求 CLI 的功能，例如 Swoole 服务；SKERNEL 还给它打了补丁，使它在开启 Swoole 的文件钩子（`SWOOLE_HOOK_ALL` 包含它）时，仍能正确读取二进制内部的代码。在 Linux 上，两者都静态链接 musl，并按该架构的基线 CPU 编译，不依赖具体的 Linux 发行版；SKERNEL 用固定版本的 [Zig](https://ziglang.org) 构建它们；在每个平台上，Zig 还负责用零件链接 PHP，见下文。SKERNEL 首次使用 Zig 时自己把它安装到主目录中，Zig 的缓存也放在那里：它从零件仓库下载该版本的 `.tar.gz`（零件仓库把 Zig 的每个官方归档重新压缩后发布），不借助本机的任何程序就把它解开，并且只有内容与官方归档的固定摘要一致时才会安装。

在同一个 SKERNEL 主目录中把同一个运行时再构建一次，得到的文件完全相同。构建在以这个运行时命名的目录中进行，把 php.net 上这个 PHP 版本的发布日记作构建时间，并把操作系统和架构记作构建它的系统，而不是机器的名字：对 PHP 8.4.29，`php -v` 显示 `built: Dec 17 2026 00:00:00`，`phpinfo()` 显示 `Build System => Linux x86_64`。php.net 没有列出这个版本的发布日时，构建记录它实际运行的时间。

无论机器上装了什么 PHP，受管 PHP 都不读取任何 `php.ini` 文件，也不扫描任何配置目录；SKERNEL 启动它时还会加上 `-n`，所以 `PHPRC` 或 `PHP_INI_SCAN_DIR` 指定的 `php.ini` 也不会生效。它只使用 PHP 的默认设置和项目的 `ini` 设置：`build`、`run`、`exec` 和 `php` 以 `-d name=value` 的形式传入这些设置，`package` 把它们写进独立二进制文件，因此项目在每台机器上和打包之后的行为都相同：

```json
{
    "ini": {
        "memory_limit": "512M",
        "swoole.use_shortname": "Off"
    }
}
```

值可以是单行字符串、整数，或者 `true`、`false`，后两者分别变为 `1` 和 `0`。PHP 读取这些值的方式与读取 `-d name=value` 相同，所以 `"E_ALL & ~E_DEPRECATED"` 设置 `error_reporting` 的效果与在命令行中一样。扩展来自 `ext-*` 要求并已编译在内，所以 `extension` 和 `zend_extension` 会被拒绝。由 `package.phar` 写出的 PHAR 不带任何设置，使用启动它的 PHP 的设置运行。应用通过 `PHP_BINARY` 启动的 PHP 进程，与 `php -d` 一样只得到 PHP 的默认设置，除非应用自己把设置传下去。

当项目安装通过要求或冲突限制了 `ext-swoole` 或 `ext-redis` 的版本时，SKERNEL 会在零件仓库保存的版本中构建它接受的最新 PECL 稳定版；如果 PECL 已列出零件仓库尚未保存的更新的可接受版本，SKERNEL 会提示。其他扩展使用 SKERNEL 源码清单中的版本，例如 `zip` 1.22.8；清单没有固定其任何源码的扩展，则使用 static-php-cli 选择的版本。如果构建出的扩展版本不被项目安装接受，构建会失败，而不是继续使用。

static-php-cli 只用扩展必不可少的库来构建它，这让两个扩展少了开发者预期的功能，所以 SKERNEL 会要求把其余部分一并构建。`mbstring` 带有 `mb_ereg` 等正则表达式函数。`gd` 除 PNG、GIF 和 BMP 外，还能读写 JPEG 和 WebP，并能用 FreeType 绘制文字；不包含 AVIF。构建出的 `mbstring` 或 `gd` 缺少其中任何一项时，构建会失败，而不是继续使用。

在本机构建时，SKERNEL 会把这次构建的目标文件保留为一套零件：PHP 核心、每个扩展以及它们用到的库，均不含调试信息，一个 PHP 版本最多约 120 MB。之后某个运行时的扩展如果都在某套零件中，SKERNEL 就用 Zig 在几秒内从零件链接出它，而不必再构建：

```text
Linking PHP 8.4.29 for linux-x86_64 with the extensions phar, tokenizer, and with zlib, which they need, from the parts that a build on this machine kept.
```

一套零件可以用于同一平台、同一 PHP 版本，并且 SKERNEL 会用相同工具链、构建选项和补丁去构建的运行时，前提是它包含每个所需的扩展，且扩展版本与构建这个运行时时会用的版本相同：`ext-swoole` 和 `ext-redis` 是 SKERNEL 选定的 PECL 版本，其他扩展则是项目安装接受的版本。有多套零件可用时，选用扩展最少的那一套。链接出的 PHP 包含所需的扩展以及它们依赖的扩展，与构建它们时一样：例如 `swoole` 会带上 `curl`、`openssl` 和 `sockets`。使用之前，它要通过与构建结果相同的检查，每个零件也要与零件集记录的摘要一致。在 macOS 上，Zig 链接时使用零件中附带的系统库存根，所以链接既不需要 Xcode，也不需要它的命令行工具。Zig 在一台机器上第一次链接时会做一次准备：

```text
Zig prepares itself for this machine once, which takes up to a minute.
```

一套零件链接不出这个运行时，SKERNEL 会说明原因，然后当作没有零件继续：

```text
The parts of this machine could not link PHP 8.4.29: The part ext/swoole/0123-swoole.o in ~/.skernel/parts/linux-x86_64/php-8.4.29/f3947991010e8765/e294ed588299c85e does not match its digest.
```

保留零件需要 `nm` 和 `strip`，它们随构建所需的 C 编译器一起提供：Linux 上来自 binutils，Mac 上来自命令行工具。缺少它们，或者目标文件无法读取时，构建出的运行时照常使用，SKERNEL 会说明为什么没有保留零件：

```text
The objects of this build are not kept as parts: nm is not installed.
```

本机没有可用的零件时，SKERNEL 用预构建的零件链接出运行时。零件仓库 [super-kernel-tools/parts](https://github.com/super-kernel-tools/parts) 的 Releases 发布它所提供的每个扩展的零件，所以这些扩展的任意组合都无需构建即可链接。每当缺少某个运行时，SKERNEL 都会读取零件仓库中对应其 PHP 版本、配方和平台的索引，只把这次链接所需而本机缺少的零件（每次同时下载 8 个）下载到主目录中的一套零件里，因此之后扩展都在其中的运行时无需联网即可链接。对 `new` 创建的项目来说，大约是 13 MB，其中约 8 MB 在 `new` 需要 SKERNEL 自带 Composer 的 PHP 时就已先下载；再加上 `super-kernel/redis` 只需另外下载 0.3 MB：

```text
Downloading 33 prebuilt parts of PHP 8.4.29 for linux-x86_64 (13.1 MB) from github.com.
Linking PHP 8.4.29 for linux-x86_64 with the extensions dom, filter, iconv, libxml, mbstring, pcntl, phar, posix, sockets, swoole, tokenizer, xmlwriter, and with curl, openssl, xml, zlib, which they need, from prebuilt parts.
```

零件仓库的新版本（例如带有更新的 Swoole）会填充一套新的零件。如果本机的另一套零件已经持有某个零件的全部文件，这个零件就从那套零件取得而不经网络：文件系统允许时用硬链接，否则复制，并且每个文件都要与新索引中的摘要一致；只下载其余的零件，删除旧的那套零件后新的一套仍然完整：

```text
Taking 10 prebuilt parts of PHP 8.4.29 for linux-x86_64 (6.3 MB) from the other sets of parts on this machine.
Downloading 20 prebuilt parts of PHP 8.4.29 for linux-x86_64 (6.7 MB) from github.com.
```

在一台机器上第一次链接时，还会从零件仓库下载 86 到 93 MB 的 Zig，Zig 也会为这台机器做一次准备；之后的链接只需几秒。零件仓库按 SKERNEL 为 SuperKernel 项目选定的版本提供官方扩展、`swoole` 和 `redis`，它没有提供的扩展（例如 `snmp`）列在它自己的 README 中。它的零件能用于哪些运行时，与本机构建留下的一套零件相同；由于零件仓库把 `curl` 与 OpenLDAP 一起构建，用这些零件链接出的 `curl` 也支持 LDAP。每个归档的大小和 SHA-256 摘要都必须与索引一致，其中每个文件也必须与索引中的摘要一致，才会加入这套零件。这些摘要与零件发布在一起，所以它们证明下载完整，而不能证明来源。零件仓库提供了这些零件之后，下载或链接失败都会让命令停止：

```text
The prebuilt parts cannot provide PHP 8.4.29: The download of https://github.com/super-kernel-tools/parts/releases/download/php-8.4.29-f3947991010e8765/linux-x86_64-ext-swoole-0123456789abcdef.tar.gz does not match its expected checksum. Set "prebuilt" to false in skernel.json to build it on this machine.
```

零件仓库没有某个所需扩展的零件，或者没有运行时所需的版本时，SKERNEL 就构建这个运行时，并保留它的零件：

```text
The parts store offers no prebuilt parts of snmp for PHP 8.4.29 on linux-x86_64; building PHP 8.4.29 for linux-x86_64 with static-php-cli.
The prebuilt parts of PHP 8.4.29 for linux-x86_64 have swoole 6.2.7, where the project takes 6.2.8; building PHP 8.4.29 for linux-x86_64 with static-php-cli.
```

零件仓库没有这个 PHP 版本和配方的零件时（例如零件仓库还没有构建的 PHP 新版本），或者零件仓库无法访问时，SKERNEL 同样会构建运行时，后一种情况还会指出失败的请求，以及收到回应时最后一次回应的状态码：

```text
The parts store has no prebuilt parts of PHP 8.4.30 for linux-x86_64 with the recipe f3947991010e8765; building PHP 8.4.30 for linux-x86_64 with static-php-cli.
The parts store could not be reached: Unable to download https://github.com/super-kernel-tools/parts/releases/download/php-8.4.29-f3947991010e8765/linux-x86_64.json: github.com answered with status 503. Building PHP 8.4.29 for linux-x86_64 with static-php-cli.
```

这样的构建仍从零件仓库取得 SKERNEL 主目录中没有保存的源码，零件仓库给不出这些源码时构建会停止。

把 `prebuilt` 设为 `false` 后，SKERNEL 在本机构建所有运行时，或用本机先前构建留下的零件链接出它们，既不读取预构建零件的索引，也不下载 PHP 的零件。Linux 上的构建和每次链接都需要 Zig，它仍以 `.tar.gz` 的形式来自零件仓库或 `SKERNEL_PARTS_STORE` 指定的镜像，构建所需的源码也是如此，并且各自按 SKERNEL 固定的摘要校验；两者都无法篡改 Zig，因为 Zig 会按官方归档内容的固定摘要校验。

环境变量 `SKERNEL_PARTS_STORE` 可以指定零件仓库的一个镜像来代替仓库的 Releases，例如公司或某个地区自己运行的镜像。此时 SKERNEL 从镜像读取索引，并从镜像下载零件、Zig 的 `.tar.gz` 和构建所需的源码；下载提示中显示的是镜像的主机名：

```bash
export SKERNEL_PARTS_STORE=https://mirror.example.com/skernel-parts/
skernel new app
```

```text
Downloading 24 prebuilt parts of PHP 8.4.29 for linux-x86_64 (8.5 MB) from mirror.example.com.
```

镜像与 Releases 的布局相同：仓库的每个发布标签对应一个目录，里面是该发布的全部文件，例如 `<address>/php-8.4.29-f3947991010e8765/linux-x86_64.json` 和 `<address>/zig-0.17.1/`，构建还需要 `<address>/sources-c10d28299c059537/` 和 `<address>/sources-php-src/`（SKERNEL 源码清单中的源码和 PHP 的源码），此外还有 `<address>/sources-pecl/`（PHP 的 PECL 扩展的源码）；地址末尾缺少斜杠时，SKERNEL 会自动补上。限定了 `swoole` 或 `redis` 版本的项目（`skernel new` 创建的每个项目都是如此）即使不构建也需要 `sources-pecl`：SKERNEL 每天最多读取一次它的索引来选出这个版本，用预构建的零件链接的运行时和 SKERNEL 主目录中已有的运行时也不例外，所以缺少它的镜像会让这样的项目的命令失败。镜像的内容取自仓库的 Releases，例如在镜像目录中运行 `gh release download php-8.4.29-f3947991010e8765 -R super-kernel-tools/parts -D php-8.4.29-f3947991010e8765`，源码的目录也以同样方式填充。只接受 `https://` 地址；变量为空时表示仓库本身，其他任何值都会让命令以 `SKERNEL_PARTS_STORE must be an https:// address, not '<value>'.` 结束。请像信任零件仓库那样信任镜像：SKERNEL 依据镜像索引中的摘要校验零件，篡改了索引的镜像也就能篡改零件，`sources-pecl` 中的 PECL 扩展也是如此。Zig 和 SKERNEL 源码清单中的源码仍然按固定的摘要校验，PHP 的源码则按 php.net 公布的摘要校验。

SKERNEL 下载和构建的所有内容都放在它的主目录 `~/.skernel` 中，或者环境变量 `SKERNEL_HOME` 指定的目录中；相对路径相对于 SKERNEL 启动时所在的目录，SKERNEL 启动的步骤和程序得到的是这个目录的绝对路径：

```text
~/.skernel/
├── cache/                       php.net, PECL, and parts store release answers, refreshed daily
│   └── zig/                     Zig's caches
├── certificates/<digest>.pem    the Mozilla roots that SKERNEL carries, on a system without CA certificates
├── generator/<digest>/          the generator a standalone SKERNEL extracts for builds
├── parts/<platform>/php-<version>/<recipe>/<set>/
│   ├── index.json               what each part is and what it needs
│   ├── core/  ext/  lib/        the objects and libraries of a build, or those that links downloaded
│   ├── stubs/                   on macOS, stubs of the system's libraries
│   └── license/                 the licenses of the libraries
├── pkgroot/<platform>/          static-php-cli's pkg-config, and Zig laid out for its builds
├── runtimes/<platform>/php-<version>/<extension-hash>/
│   ├── php                      the static PHP CLI
│   ├── micro.sfx                the micro runtime
│   └── manifest.json
├── sources/<digest>.tar.gz      the verified sources of builds
├── tools/spc/<version>/         static-php-cli
├── tools/zig/<version>/         Zig
└── work/<job>/                  sources and build output of one build
```

用预构建的零件链接运行时只需要联网，除 SKERNEL 之外不需要任何程序。SKERNEL 按 php.ini、`SSL_CERT_FILE` 或 `SSL_CERT_DIR`、或系统的 CA 证书校验每一次下载；系统没有任何 CA 证书时，则按它自带的 Mozilla 根证书校验。在 macOS 上，SKERNEL 从一个文件读取系统的 CA 证书，通常是 `/etc/ssl/cert.pem`，而不读取钥匙串，所以组织只安装在钥匙串里的根证书不会被信任。请把这样的根证书加入那个文件（下载失败时的消息会写出它的路径），或者把 `SSL_CERT_FILE` 设为一个同时包含它和公共根证书的文件，因为这个文件会取代系统的证书。构建运行时除了联网，还需要 static-php-cli 要求的构建工具，例如 C 编译器、`perl`、`re2c`、`autoconf`、`automake`、`cmake`、`libtool` 和 `gettext`。SKERNEL 源码清单没有固定其源码的扩展（例如 `snmp`）仍由 static-php-cli 用 `curl` 从上游下载这些源码，需要克隆的源码则用 `git`，不做核对。构建从零件仓库或 `SKERNEL_PARTS_STORE` 指定的镜像下载源码，两者都无法提供时构建会停止；零件仓库尚未保存的 PHP 源码则来自 php.net。SKERNEL 从不安装系统软件包；构建失败时，static-php-cli 在 STDERR 上的输出会指出缺少什么，该次构建的目录会保留下来供检查。static-php-cli 的二进制在运行前会按固定的 SHA-256 摘要校验，零件仓库提供的 Zig `.tar.gz` 在 SKERNEL 安装它之前也会按官方归档内容的固定摘要校验，所以镜像和零件仓库都无法篡改或替换 Zig。php.net 和 PECL 的查询结果缓存一天，这些站点无法访问时沿用缓存的结果。

下载时使用环境变量指定的代理，规则与 curl 相同：HTTPS 用 `https_proxy` 或 `HTTPS_PROXY`，HTTP 用 `http_proxy` 或 `HTTP_PROXY`；`no_proxy` 或 `NO_PROXY` 列出不走代理的主机（以逗号分隔，包括其子域名）。SKERNEL 调用的 static-php-cli 和 Composer 也读取这些变量。经由代理无法访问服务器时，提示中会写明代理地址，但不包含其凭据。

服务器须在 20 秒内接受连接并开始回应。查询版本索引、列表或摘要的请求没有收到响应或收到服务器错误时，会在 1 秒和 2 秒后各再试一次，并给出提示；缺少文件之类的明确回答不再重试。收到回应后仍失败的下载，会写明发出最后一次回应的主机及其状态码，例如 `api.github.com answered with status 403`。下载连续 60 秒没有收到数据，或在服务器声明的长度之前中断时，命令停止并说明已收到多少，再次运行即可重试。

## 命令

### new

```text
skernel new <directory> [--composer=<binary>]
```

`new` 用 Composer 的 `create-project` 命令，从 [`super-kernel/skeleton`](https://github.com/super-kernel/skeleton) 包在 `<directory>` 创建项目；相对路径以全局选项 `-d`/`--working-dir` 或当前目录为基准。不会按运行 Composer 的 PHP 检查平台要求，因为项目运行在它的受管 PHP 上。

已发布的 SKERNEL 会创建与自身版本完全相同的骨架，例如 SKERNEL 1.0.0-alpha.3 创建 `super-kernel/skeleton` 1.0.0-alpha.3；从源码运行的 SKERNEL 没有版本，会从开发线创建。这个版本只用于选择模板：模板不带 `composer.lock`，所以 Composer 在创建项目时解析它的依赖要求。

指定 `--composer` 时使用该程序。否则 SKERNEL 使用找到的第一个可用的 Composer 2：先找 `PATH` 中的 `composer` 或 `composer.phar`，再找 `~/.local/bin/composer`、`~/bin/composer`、`~/.config/composer/vendor/bin/composer` 和 `~/.composer/vendor/bin/composer`。可用的 Composer 2 是指在 `--version` 中报告 PHP 8.4 或更高版本的 Composer：Composer 用它自己的 PHP 运行项目的脚本（例如骨架的安装器），而 SuperKernel 不支持更早的 PHP；明确指定的 Composer 不做检查。都没有时，它把固定版本的 Composer 下载到自己的主目录，按 SHA-256 摘要校验，再用受管 PHP 运行；这个 PHP 在首次使用时用预构建的零件链接出来或在本机构建，详见[受管 PHP](#受管-php)。这个 PHP 带有 `zip` 扩展，因此在没有 `unzip` 或 `7z` 的机器上 Composer 也能解压包，并会给出一条警告说明这一点；安装 `unzip` 后，Composer 改用该命令。此时还没有项目，也就没有配置文件，所以 `prebuilt` 设置在这里不起作用。

有终端时，Composer 会使用该终端，因此骨架可以询问是否添加引导入口脚本 `bin/bootstrap.php`。默认回答为否，因为 SKERNEL 在构建、运行或打包项目时会自行写入项目的入口。使用 `--no-interaction` 或没有终端时，骨架采用该默认回答。

```text
Project created in /path/to/my-app.
```

目录已存在且不为空、找不到 Composer 或 Composer 执行失败、无法提供受管 PHP 时，会在 STDERR 上打印一条简短的提示，退出码为 1。已发布的 SKERNEL 在 Composer 执行失败时，提示中还会写明它请求的骨架版本，并说明：如果 Composer 找不到该版本，请运行 `skernel self-update` 后重新创建项目。

### composer

```text
skernel composer [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`composer` 在项目目录中用给定的参数运行 Composer，因此不需要本机的 PHP 或 Composer 就能修改项目的依赖。给 Composer 的选项放在 `--` 之后，例如 `skernel composer -- require monolog/monolog -W`；只有参数时不需要，例如 `skernel composer update`。项目需要有 `composer.json`，但不必已安装依赖，所以在刚克隆的项目中也可以运行 `skernel composer install`。

它使用配置文件的 `composer` 设置指定的 Composer，否则使用 SKERNEL 自己的 Composer，后者运行在 8.4 分支的受管 PHP 上，详见 [`new`](#new)。它从不使用在 `PATH` 中找到的 Composer，因为那个 Composer 的 PHP 可能是别的版本。Composer 检查 PHP 版本，但不检查 `ext-*` 要求，因为 SKERNEL 会用项目安装所需的扩展构建项目的受管 PHP。为此 SKERNEL 设置 `COMPOSER_IGNORE_PLATFORM_REQ=ext-*`，Composer 会在 STDERR 上报告这一点：

```text
COMPOSER_IGNORE_PLATFORM_REQ is set to ignore ext-*. You may experience unexpected errors.
```

如需另作选择，请自己设置 `COMPOSER_IGNORE_PLATFORM_REQ` 或 `COMPOSER_IGNORE_PLATFORM_REQS`。有终端时 Composer 直接使用终端，因此它的提问和颜色都能正常工作；否则它的 STDOUT 和 STDERR 成为 SKERNEL 的输出。SKERNEL 的 `--ansi`、`--no-ansi` 和 `--no-interaction` 会传给 Composer，SKERNEL 以 Composer 的退出码退出。`composer` 不会构建项目：在修改依赖的命令之后，请运行 `skernel build`，或者运行会先构建的 `skernel run`。

缺少 `composer.json`、配置文件无效、无法提供或启动 Composer 或受管 PHP 时，会在 STDERR 上打印一条简短的提示，退出码为 1。

### exec

```text
skernel exec [-d|--working-dir=<dir>] [--] <program> [<arguments>...]
```

`exec` 在项目目录中，用项目的受管 PHP 运行项目依赖安装到 Composer bin 目录中的 PHP 程序，例如 `phpunit`，这样程序就具备项目依赖所需的扩展。bin 目录是项目的 `config.bin-dir`，默认为 `vendor/bin`。给程序的选项放在 `--` 之后，例如 `skernel exec phpunit -- --filter=Route`。`exec` 不会构建项目：需要构建产物的程序放在 `build` 步骤之后运行，例如 `["build", "exec phpunit"]`。

有终端时程序直接使用终端，SKERNEL 以程序的退出码退出。程序不在 bin 目录中（提示会列出目录中已有的程序，或提示先安装依赖）、程序不是 PHP 程序（例如 shell 脚本）、配置文件无效或无法提供受管 PHP 时，会在 STDERR 上打印一条简短的提示，退出码为 1。

### php

```text
skernel php [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`php` 在项目目录中，用给定的参数运行项目的受管 PHP，这样脚本或一行代码就运行在构建项目所用的 PHP 上：它的版本、项目依赖所需的扩展以及项目的 `ini` 设置，机器上不需要安装 PHP。第一个不是选项的参数是脚本，例如 `skernel php bin/import.php users.csv`。选项放在 `--` 之后：给 PHP 的选项，例如 `skernel php -- -r 'echo PHP_VERSION, PHP_EOL;'` 或 `skernel php -- -m`；给脚本的选项，例如 `skernel php -- bin/import.php --dry-run`。`php` 不会构建项目：需要构建产物的脚本放在 `build` 步骤之后运行，例如 `["build", "php bin/import.php"]`。

SKERNEL 的输入和输出都是终端时，PHP 直接使用终端。SKERNEL 的输入来自管道或重定向时，PHP 读取这些输入，例如 `skernel php < bin/import.php`。SKERNEL 以 PHP 的退出码退出。配置文件无效或无法提供受管 PHP 时，会在 STDERR 上打印一条简短的提示，退出码为 1。

### run

```text
skernel run [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`run` 先像 `build` 一样构建项目，再用受管 PHP 从源码运行项目，在项目目录中以单独的进程执行。`<arguments>` 传给应用，与传给打包后的应用一样，所以 `skernel run app:import` 会运行它的一条命令；要传给应用的选项放在 `--` 之后，例如 `skernel run -- list --raw`。有终端时应用直接使用终端，SKERNEL 以应用的退出码退出。`run` 只运行一次应用，从不监视文件；要启动项目并在文件变化时重新启动，请声明 `start`，见 [start 和 test](#start-和-test)。

Ctrl+C 和 SIGTERM 会先停止应用（先发送 SIGTERM，10 秒后发送 SIGKILL），SKERNEL 再退出。出现 `build` 的任一种失败或应用无法启动时，会在 STDERR 上打印一条简短的提示，退出码为 1。

### start 和 test

```text
skernel start [-d|--working-dir=<dir>] [--] [<arguments>...]
skernel test [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`start` 启动项目，`test` 测试项目，各自运行项目配置文件在 `commands` 中为它声明的步骤，就像 `new` 创建的项目那样：

```json
{
    "commands": {
        "start": {"steps": "run swoole:start", "watch": true},
        "test": ["build", "exec phpunit"]
    }
}
```

它们与项目声明的命令一样运行，见[项目命令](#项目命令)：按这些步骤，`skernel start` 构建项目并启动它的 Swoole 服务，被监视的文件变化时从头再来；`skernel test -- --filter=Route` 构建项目，再用受管 PHP 以 `--filter=Route` 运行 PHPUnit。项目没有声明对应命令时，会得到一条说明该声明什么的提示，退出码为 1。

### clean

```text
skernel clean [-d|--working-dir=<dir>]
```

`clean` 删除项目的 `target/` 目录和 `<vendor>/.cache` 构建产物，并说明删除了什么。通过 `package.output` 设置写到其他位置的包不会被删除；两个目录中任一个的位置上是链接时，链接及其指向的内容也都保留，`clean` 会说明它保留了该链接。项目的依赖不必已安装。

### self-update

```text
skernel self-update
```

`self-update` 把独立的 SKERNEL 替换为[最新 GitHub Release](https://github.com/super-kernel-tools/skernel/releases/latest) 中名为 `skernel-<platform>` 的二进制，例如 `skernel-linux-x86_64`。下载内容按 GitHub 报告的 SHA-256 摘要校验，二进制保留原有权限。SKERNEL 已经是该版本时不会下载；其他任何版本都会被替换。通过链接启动 SKERNEL 时，替换的是链接指向的文件，链接本身保持不变。

从 [`.deb` 或 `.rpm` 安装包](#apt-与-dnf-安装包)或用 [Homebrew](#homebrew) 安装的 SKERNEL 改由对应的包管理器升级。`self-update` 在二进制真实路径的旁边找到 `INSTALLER` 文件后不替换任何东西，并在访问 GitHub 之前于 STDERR 上说明如何升级，退出码为 1：

```text
SKERNEL was installed from its .deb package, so self-update replaces nothing. Upgrade it with the latest release's package:
  curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.deb
  sudo apt install ./skernel-linux-x86_64.deb
```

对于 `.rpm` 安装包，提示中给出的是 `.rpm` 和 `dnf`；对于 Homebrew，给出的是 `brew upgrade skernel`。

从源码运行、无法读取最新 Release 或其中没有当前平台可校验的二进制、无法替换二进制时，会在 STDERR 上打印一条简短的提示，退出码为 1。不带令牌时，GitHub 的 API 每个地址每小时允许 60 次请求，一台机器自己几乎不会用完，但许多机器共用的地址可能用完；SKERNEL 不发送令牌，GitHub 限制这次读取时，提示会转述 GitHub 回应中的内容：每小时限额已用完、到何时（UTC）恢复、还需多少分钟，并请届时再试；短时限制则写明 GitHub 要求等待多久：

```text
Unable to read the latest SKERNEL release from GitHub: its API allows 60 requests an hour from this address, and they are used up until 09:12 UTC, in 23 minutes; try again then.
Unable to download https://api.github.com/repos/super-kernel-tools/skernel/releases/latest: api.github.com answered with status 403.
```

### build

```text
skernel build [-d|--working-dir=<dir>]
```

`build` 生成应用启动时加载的构建产物，写到项目的 `<vendor>/.cache` 目录，vendor 目录遵循项目的 `config.vendor-dir`：包括带类映射的包记录、从这些类收集到的注解、构建戳，以及构建发布 `SuperKernel\Event\ApplicationBuild` 时项目各组件写出的产物，例如 `super-kernel/aop` 预先准备好的代理。SuperKernel 应用在缺少这些产物，或产物来自较旧的 `composer.lock` 时启动，会停止并给出提到 `skernel build` 的提示。项目必须已经安装好依赖，其中包括 `super-kernel/metadata`、`super-kernel/context` 和 `super-kernel/di`；构建覆盖的包以这次安装为准。

`build` 在生成任何内容之前，先用 Composer 的 `dump-autoload` 命令重新生成项目的 Composer autoloader，所以 `composer install` 之后新增的类能被构建和应用找到，不需要自己运行 `composer dump-autoload`。它使用 `composer` 设置指定的 Composer，否则是找到的第一个可用的 Composer 2，再否则是 SKERNEL 自己的，与 [`new`](#new) 相同。Composer 采用项目自己的 autoloader 设置，例如 `composer.json` 中的 `config.optimize-autoloader` 和 `config.classmap-authoritative`；开发环境的自动加载规则随安装方式而定：用 `--no-dev` 安装的项目不会重新获得这些规则。Composer 在自己的进程中运行，它执行的项目 `pre-autoload-dump` 和 `post-autoload-dump` 脚本也是如此。无法提供 Composer 或 Composer 执行失败时，构建会在生成任何内容之前停止，并保留之前的产物。

项目的 `build.before` 步骤在 Composer 重新生成 autoloader 之前运行，`build.after` 步骤在写出构建产物之后运行，见[项目命令](#项目命令)；步骤失败会停止构建。

构建在受管 PHP CLI 的两个单独进程中运行，所以 SKERNEL 自己从不加载项目的代码。第一个进程加载项目自己的 autoloader，确认已安装的 `super-kernel/metadata` 使用本 SKERNEL 生成的构建协议，为每个已安装的包建立类映射，收集声明了注解的类的注解，再通过项目自己的 `super-kernel/metadata` 和 `super-kernel/annotator` 发布这些记录。无法加载的类，或注解无法创建的类，会被跳过，即使加载它时进程因致命错误而结束也是如此。第二个进程从这些记录引导出容器，让 DI 创建它的定义器，由它们检查项目的声明；项目同时具备该事件和事件分发器时，再通过项目的 PSR-14 事件分发器发布 `ApplicationBuild`。整个过程不解析也不运行应用。DI 或某个组件拒绝的声明，例如两个类为同一个类声明的 `#[Provider]` 或 `#[FactoryProvider]`，或两个方法声明的 `#[Provision]`，会让构建停止，STDERR 上的第一行写明这两处声明，后面跟着由它引起的错误。

步骤、Composer 和这些进程写出的所有内容都转到 STDERR，之后列出项目自己被跳过的类，每行一个，按类排序：

```text
SKERNEL skipped 2 classes whose attributes could not be collected:
  acme/app App\Broken\Listener: Error: Class "App\Missing" not found
  acme/app App\Broken\Proxy: fatal error: Declaration of App\Broken\Proxy::run() must be compatible with ...
```

依赖中被跳过的类不会列出，因为项目无法修改它：已安装的包可能带有某个集成的类，而该集成自己的包并未被项目安装。构建记录保留每一个被跳过的类，应用通过 `SuperKernel\Contract\ScanDiagnosticsInterface` 读取它们。

成功时 STDOUT 只有一行：

```text
Build artifacts written to /path/to/my-app/vendor/.cache.
```

项目的 `super-kernel/metadata` 使用其他构建协议时，构建会在写入任何内容之前停止，并说明该升级哪一方：SKERNEL（例如用 `skernel self-update`），或项目的 SuperKernel 包。没有 `super-kernel/metadata` 的项目早于由 SKERNEL 生成产物的做法，需要 SuperKernel 1.0.0-alpha.2 或更高版本。出现这种情况，或项目或依赖不存在、配置文件无效、无法提供受管 PHP 或 Composer、Composer 重新生成 autoloader 失败、步骤失败、声明被拒绝、构建失败时，会在 STDERR 上打印一条简短的提示，退出码为 1。

### package

```text
skernel package [-d|--working-dir=<dir>]
```

`package` 把项目做成可直接执行的独立二进制，`package.phar` 为 `true` 时则做成 PHAR。它构建的是项目的临时副本，因此只有项目自己的打包前后步骤会作用于项目本身：

1. 在项目中运行项目的 `package.before` 步骤，见[项目命令](#项目命令)。
2. 复制项目，但不包括 vendor 目录、`.git` 等 VCS 元数据、`target/` 目录、`skernel.json` 和 `skernel.json.dist`，以及根目录下的 `.env` 和 `.env.*` 文件（这些文件通常保存本机密钥）；打包后的应用从进程环境变量读取环境配置。
3. 副本只保留 `composer archive` 会放进项目归档的文件，由 `build` 所用的 Composer 来挑选：根目录 `.gitattributes` 中标记为 `export-ignore` 的路径（包括通过宏标记的），以及匹配 `composer.json` 中 `archive.exclude` 模式的路径都会被排除，因此测试、文档和 CI 文件可以像不进入 Composer 归档那样不进入二进制。`composer.json` 和 `composer.lock` 即使被排除也会保留，因为安装和构建需要它们。项目的归档脚本不会运行，Composer 的输出只在它失败时显示。两项设置都没有的项目会保留复制的全部文件。
4. 按项目的 `composer.lock` 为副本安装依赖，使用的 Composer 与 `build` 相同：`composer` 设置指定的那个，否则是找到的第一个可用的 Composer 2，再否则是 SKERNEL 自己的。除非 `package.dev` 为 `true`，否则不安装开发依赖。项目必须有 `composer.lock`，但项目自身不必安装依赖。Composer 不会按运行它的那个 PHP 检查平台要求，因为包的运行平台是受管 PHP。
5. 用该次安装对应的受管 PHP 和同一个 Composer 对副本运行 `build`。项目的 `build.before` 和 `build.after` 步骤在副本中运行，并使用项目的设置；这些设置会在归档之前从副本中移除。
6. 把副本归档为 PHAR，它的 stub 加载副本的 autoloader、获取应用容器并运行应用，因此不需要入口脚本。
7. 把受管 micro 运行时（或 `package.runtime` 指定的文件）、项目的 `ini` 设置和 PHAR 依次写入输出路径；`package.phar` 为 `true` 时只写入 PHAR。结果文件会被设为可执行。由 `package.runtime` 指定的 micro 运行时必须把 `PHP_SAPI` 报告为 `cli`，结果文件才能启动 Swoole 服务；使用 static-php-cli 时，构建时加上 `--with-micro-fake-cli`。这样的运行时没有 SKERNEL 自己构建的运行时所带的补丁，因此在开启 Swoole 文件钩子的协程中，会从二进制读到错误的字节。
8. 在项目中运行项目的 `package.after` 步骤。

输出路径是 `package.output`，默认是 `target/<name>`，PHAR 为 `target/<name>.phar`；其中 `<name>` 是根包名称的最后一段，根包没有名称时取项目目录名。步骤以及副本的 Composer、构建和归档进程写出的所有内容都转到 STDERR；成功时 STDOUT 只有一行：

```text
Package written to /path/to/my-app/target/my-app.
```

缺少 `composer.lock`、找不到运行时文件、步骤失败、安装、构建或归档失败，或出现 `build` 的任一种失败时，会在 STDERR 上打印一条简短的提示，退出码为 1。

## 发布

推送一个符合 [SemVer 2.0](https://semver.org) 的标签（例如 `1.2.3` 或 `1.3.0-rc.1`，不带 `v` 前缀）就会发布一个 [GitHub Release](https://github.com/super-kernel-tools/skernel/releases)，其中包含 `linux-x86_64`、`linux-aarch64`、`macos-aarch64` 和 `macos-x86_64` 各一个二进制，以及每个 Linux 平台各一个 `.deb` 和 `.rpm` 安装包。发布之前，每个二进制都要通过创建、测试、打包并运行一个项目的检查，每个安装包都要经过安装、检查并再次卸载：`.deb` 在 Ubuntu 上用 apt，`.rpm` 在 Fedora 上用 dnf。每个二进制和安装包发布时都带有构建证明，详见[校验下载](#校验下载)。发布之前，会在 Linux 上用本次运行的二进制检查并安装 Homebrew formula；发布之后，发布流程把该 formula 提交到 tap，并再从那里安装一次 SKERNEL。其他标签会失败。

`macos-x86_64` 面向 Intel 版 Mac，Apple 和 Homebrew 都已不再支持这类机器。只要 GitHub 仍提供 Intel 版 macOS 构建机器，用来构建并检查它的二进制和预构建零件，SKERNEL 就继续支持 Intel 版 Mac。

最新的标签始终是[最新发布](https://github.com/super-kernel-tools/skernel/releases/latest)，`self-update` 安装的就是它，无论版本号如何。SKERNEL 不维护旧版本线，也不支持退回旧版本。

## 环境要求

- 已安装的 SKERNEL，仅在从源码运行 SKERNEL 时需要：它用带有克隆中 `composer.json` 所要求扩展的受管 PHP 运行该克隆，因此机器本身不需要 PHP，也不需要 Composer。
- 首次需要某个受管 PHP 时需要联网；不用预构建的零件链接而在本机构建时，还需要 static-php-cli 的构建工具，详见[受管 PHP](#受管-php)。

## 从源码运行

要开发 SKERNEL 本身，请用已安装的 SKERNEL 从本仓库的克隆中运行它，与运行任何项目一样：`skernel run` 先构建该克隆，重新生成它的自动加载器和构建产物，所以对 SKERNEL 源码的修改在下次运行时生效，然后用该克隆的受管 PHP 从源码运行它。SKERNEL 的每个类都是内部的，标有 `@internal`：SKERNEL 是工具而不是库，它的类都不是供其他代码使用的契约。`--` 之后的内容都交给从源码运行的 SKERNEL，它处理当前目录中的项目，或它自己的 `-d` 指定的目录中的项目：

```bash
git clone https://github.com/super-kernel-tools/skernel.git
cd skernel
skernel -n composer -- install --no-dev
skernel run -- list
skernel run -- build -d ../my-app
skernel run -- package -d ../my-app
```

## 许可证

SKERNEL 以 [MIT 许可证](LICENSE) 发布。
