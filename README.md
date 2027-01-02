<p align="right">
  <strong>English</strong> | <a href="README.zh-CN.md">中文文档</a>
</p>

# SKERNEL

`super-kernel/skernel` is SKERNEL, the command-line project tool for SuperKernel applications. It is itself built as a SuperKernel console application and is distributed as a standalone binary.

> [!NOTE]
> SKERNEL is under active development. It provides the `new`, `composer`, `exec`, `php`, `run`, `start`, `test`, `build`, `package`, `clean`, and `self-update` commands, and runs the commands that a project declares. Its console also offers the `help`, `list`, and `completion` commands and the `--version` option. Binaries are published through this repository's [GitHub Releases](https://github.com/super-kernel-tools/skernel/releases).

## Installation

SKERNEL is a single binary that needs no PHP. Install it in three steps:

1. Download the binary for your platform, one of `linux-x86_64`, `linux-aarch64`, `macos-aarch64`, and `macos-x86_64`, from the [latest release](https://github.com/super-kernel-tools/skernel/releases/latest), and make it executable:

   ```bash
   curl -fsSL -o skernel https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64
   chmod +x skernel
   ```

2. Move it into a directory on your `PATH`, such as `~/.local/bin`, and check that your shell finds it:

   ```bash
   mkdir -p ~/.local/bin && mv skernel ~/.local/bin/
   skernel --version
   ```

3. Enable shell completion, so that Tab completes SKERNEL's commands and their options. In bash, add its line to `~/.bashrc` once and start a new shell; [Shell completion](#shell-completion) gives the lines for zsh and fish. A package or Homebrew installs completion itself, so this step is only for the standalone binary:

   ```bash
   echo 'eval "$(skernel completion bash)"' >> ~/.bashrc
   ```

### Packages for apt and dnf

Each release also offers SKERNEL as a `.deb` and an `.rpm` package for `linux-x86_64` and `linux-aarch64`, named like the binaries, such as `skernel-linux-x86_64.deb`, so that the system's package manager installs, upgrades, and removes it. A package depends on nothing, because the binary is static, and runs no scripts. It installs the binary as `/usr/libexec/skernel/skernel`, links `/usr/bin/skernel` to it, and puts a file named `INSTALLER` beside it, which tells [`self-update`](#self-update) which package manager installed SKERNEL. It also installs the completion scripts for bash, zsh, and fish where each shell loads them, so that Tab completes SKERNEL in a new shell, as [Shell completion](#shell-completion) describes. SKERNEL still runs as your user and keeps everything it downloads and builds in its home directory under yours, `~/.skernel`, as described under [Managed PHP](#managed-php).

On Debian or Ubuntu:

```bash
curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.deb
sudo apt install ./skernel-linux-x86_64.deb
```

On Fedora:

```bash
curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.rpm
sudo dnf install ./skernel-linux-x86_64.rpm
```

The same commands upgrade SKERNEL to a later release. A package's version is the release's, with `~` before a pre-release, such as `1.0.0~rc.23` for `1.0.0-rc.23`, so that apt and dnf place it before `1.0.0`. Remove SKERNEL with `sudo apt purge skernel` or `sudo dnf remove skernel`. Neither touches `~/.skernel` or a standalone SKERNEL elsewhere on the machine, which keeps updating itself.

### Homebrew

On macOS, and on Linux with Homebrew, install SKERNEL from its tap, [super-kernel-tools/homebrew-tap](https://github.com/super-kernel-tools/homebrew-tap), and upgrade it with Homebrew:

```bash
brew install super-kernel-tools/tap/skernel
brew upgrade skernel
```

The formula installs the binary that the release publishes for the machine's platform, checked against its SHA-256 digest, into the keg's `libexec` with the `INSTALLER` file beside it, and links it into Homebrew's `bin`. It also installs the completion scripts for bash, zsh, and fish into Homebrew's completion directories, as [Shell completion](#shell-completion) describes. Each release updates the formula when it is published. `brew uninstall skernel` removes it; as with the packages, `~/.skernel` and a standalone SKERNEL elsewhere stay.

### Verifying a download

Every binary and package of a release has a GitHub build attestation, which records that this repository's release workflow built it from the release's tag. With the [GitHub CLI](https://cli.github.com), check a downloaded file before you use it:

```bash
gh attestation verify skernel-linux-x86_64.deb -R super-kernel-tools/skernel
```

The check fails for a file that the workflow did not build or that changed since. apt and dnf do not check attestations, and the packages are not signed with a key.

### Shell completion

SKERNEL completes its commands and their options in bash, zsh, and fish.

With a `.deb` or `.rpm` package, completion works in a new shell with nothing to add. The package installs each shell's script where that shell loads it: `/usr/share/bash-completion/completions/skernel`, `_skernel` in zsh's directory for packaged completions, which is `/usr/share/zsh/vendor-completions` for the `.deb` and `/usr/share/zsh/site-functions` for the `.rpm`, and `/usr/share/fish/vendor_completions.d/skernel.fish`. bash needs the `bash-completion` package, and zsh needs `compinit` to run, as most zsh configurations do.

With Homebrew, the formula installs the same scripts into Homebrew's completion directories. A fish installed with Homebrew reads them as they are; bash, zsh, and a fish installed otherwise read them once the shell is set up as Homebrew's [Shell Completion](https://docs.brew.sh/Shell-Completion) guide describes.

With the standalone binary, add the line for your shell to its configuration file and start a new shell.

In bash, add it to `~/.bashrc`; the script needs the `bash-completion` package:

```bash
eval "$(skernel completion bash)"
```

In zsh, add it to `~/.zshrc` after `compinit`:

```zsh
eval "$(skernel completion zsh)"
```

In fish, add it to `~/.config/fish/config.fish`:

```fish
eval "$(skernel completion fish)"
```

Tab completes what SKERNEL knows itself: its commands, their options, and the values that SKERNEL defines for an option or an argument, such as the shells of `completion`, the commands of `help`, and the formats of `list --format`. It offers nothing for the arguments that a command passes on to another program, which are those of `composer`, `exec`, `php`, `run`, `start`, `test`, and the commands that a project declares, and nothing after `--`. Nor does it offer the commands that a project declares, since finding them means reading the project's configuration file: completing reads no file, starts no program, and uses no network.

With these lines, every new shell asks SKERNEL for the script, so completion stays current after `self-update`; a package or Homebrew installs the new scripts with each upgrade. `skernel completion --help` also describes installing the script as a file.

## Console

Running SKERNEL without a command prints the overview: the SKERNEL logo, the usage, the options, and the commands. `--help`, `help`, and `list` print the same. In a project that declares commands of its own, the overview lists them after SKERNEL's commands, under `Project commands`. `--help` after a command, or `help` before its name, explains that command and gives examples:

```bash
skernel --help
skernel composer --help
skernel help composer
```

The raw, JSON, XML, and Markdown listings, namespace listings, and command help omit the logo. `--version` prints `SKERNEL`, followed by the version when the package declares one.

SKERNEL writes log records of WARNING and above, including the framework's exception reports, to STDERR, so STDOUT carries only command output; for example, `list --format=json` writes plain JSON to STDOUT.

On a terminal that supports colors, SKERNEL colors its output: a command's result is green, notices such as a fallback or a restart are yellow, errors are shown on red, and log records color their level. The output of Composer and static-php-cli that SKERNEL shows is colored exactly when SKERNEL's own output is. Output into a pipe or a file stays plain text. `--ansi` forces colors and `--no-ansi` turns them off; the `NO_COLOR` and `FORCE_COLOR` environment variables are honored.

Before each download, SKERNEL says on STDERR what it downloads and from which host. Where it colors its output, a progress bar then shows how much has arrived and how fast, until the download ends:

```text
Downloading SKERNEL 1.0.0 for linux-x86_64 from github.com.
  6.2 MB of 17.8 MB [=========>------------------]  34%  1.2 MB/s
```

When no data arrives for three seconds, the bar shows for how long instead of the speed. Plain-text output gets a line with the same information every ten seconds, so a short download adds none. Ctrl+C stops a download and leaves no partial file behind.

A failure, such as an invalid option or a missing project, prints a short message on STDERR, followed by the running command's usage, such as `skernel new [--composer COMPOSER] [--] <directory>`, and exits with status 1; an unknown command prints only the message. Add `-v` to also print the exception class and trace.

While SKERNEL waits for a program that it runs, such as Composer, the processes of a build, or the program of `exec`, Ctrl+C and SIGTERM stop that program first, with SIGTERM and then SIGKILL after 10 seconds, so that nothing SKERNEL started keeps running. SKERNEL then exits with status 128 plus the signal number, 130 after Ctrl+C, and reports no error. `run`, `start`, `test`, and the commands that a project declares stop their application or step the same way and exit with its exit status.

Commands work on the SuperKernel application in the current directory, or in the directory given with the global `-d`/`--working-dir` option.

## Configuration file

A project's settings for SKERNEL's commands live in two files in its root directory: `skernel.json.dist`, which the project commits with the settings it shares, and `skernel.json`, which a machine keeps for itself and the project ignores. SKERNEL reads `skernel.json` over `skernel.json.dist`: objects merge key by key, and a list or a single value replaces the one beneath it. So a command that the local file declares as an object changes the settings it names, and one that it declares as a step or a list of steps replaces the shared command. With `start` shared as `{"steps": "run swoole:start"}`, a local `skernel.json` such as this one makes it watch the project's files without repeating its steps; were `start` shared as `"run swoole:start"`, the object would replace those steps, and SKERNEL says so:

```json
{
    "commands": {
        "start": {"watch": true}
    }
}
```

The files have no command-line options: the command line says only where to work, with the global `-d`/`--working-dir` option, and passes arguments on to the application or another program after `--`. Every setting looks like this:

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

| Key | Used by | Default |
| --- | --- | --- |
| `php` | `build`, `run`, `package`, `exec`, `php` | the latest PHP release that the root package's `require.php` allows, see [Managed PHP](#managed-php) |
| `prebuilt` | `build`, `run`, `package`, `exec`, `php`, `composer` | `true`: a managed PHP that is not in the SKERNEL home yet and that no parts there serve is linked from prebuilt parts when the parts store offers them, see [Managed PHP](#managed-php) |
| `composer` | `build`, `run`, `package`, `composer` | the first working Composer 2 SKERNEL finds, or else its own, as for [`new`](#new); for [`composer`](#composer), SKERNEL's own |
| `ini` | `build`, `run`, `package`, `exec`, `php` | none: the managed PHP starts with PHP's defaults, see [Managed PHP](#managed-php) |
| `commands` | `start`, `test`, and the commands that the project declares | none, see [Project commands](#project-commands) |
| `build.before`, `build.after` | `build`, `run`, `package`, and the steps that build | none |
| `package.runtime` | `package` | the managed micro runtime |
| `package.output` | `package` | `target/<name>`, or `target/<name>.phar` for a PHAR |
| `package.dev` | `package` | `false` |
| `package.phar` | `package` | `false` |
| `package.before`, `package.after` | `package` | none |

A setting that neither file holds, and every setting of a project without them, takes its default. Relative paths resolve against the project's root directory, and a `composer` value without a `/` is a name looked up in `PATH`. Each file must be valid on its own, and together they must declare the steps of every command. An unknown key, a value of the wrong type, `null` among them, or a step that cannot run stops the command with a message that names the file and the key, and the former `run` settings get a message that shows where watching went. [`skernel.schema.json`](skernel.schema.json) describes each file on its own for editors that support JSON Schema, so it accepts a command object without `steps`, such as the local file above; that together the files declare the steps of every command is SKERNEL's check.

## Project commands

A project declares commands of its own under `commands` in its configuration file. Each runs as `skernel <name>`, in the current directory's project or the one that `-d`/`--working-dir` names, and `skernel list` shows it under `Project commands`. When the configuration file cannot be read, `list` shows SKERNEL's own commands as usual, names the reason in one line on STDERR, and exits with status 0, and running a project command prints the reason. `start` and `test` are SKERNEL's own commands whose steps the project declares the same way, see [start and test](#start-and-test).

A command is a step, a list of steps, or an object with its `steps` and settings: `description`, the line that `list` and the command's help show as it is written, by default one that names its steps; `watch`, whether it starts over when the project changes, by default `false`; and `watch-files`, the patterns of the files it watches.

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

A step is an SKERNEL command written as its words would follow `skernel` on the command line, and it runs as SKERNEL in the project directory: `build`, `clean`, `composer`, `exec`, `package`, `php`, `run`, `start`, `test`, or a command that the project declares. It is a string of words separated by spaces, or a list of words when a word contains a space, which in a list of steps is a list inside the list, as `greet` above; a string in a list of steps that does not start with a command name gets a message that explains this. No shell takes part, so a step has no pipes, variables, or quotes, though a command's help shows each step as a shell would take it, with a word that holds a space or a shell character in quotes, and every program it runs is one that SKERNEL manages: the application with `run`, Composer with `composer`, a PHP program of the project's dependencies with `exec`, and the managed PHP itself with `php`. Logic of the project's own belongs in a console command of its application, which a `run` step starts. A step works on its own project and cannot name another directory with `-d` or `--working-dir`; options for the application or another program go after `--`, as on the command line.

A name consists of lowercase letters and digits, joined by `-`, `_`, or `:`, such as `format:check`. The names of SKERNEL's other commands cannot be declared, nor can `deploy` and `install`, which SKERNEL keeps for later.

A command runs its steps in order, with the terminal when there is one. The first step that fails ends the command with its exit status; otherwise the command exits with status 0. The arguments after the command go to its last step, after a `--` that SKERNEL adds when the step has none, so `skernel test -- --filter=Route` ends with `exec phpunit -- --filter=Route` when `test` is `["build", "exec phpunit"]`. Every step gets SKERNEL's `--ansi` or `--no-ansi`, so that it colors its output exactly when SKERNEL does, and its `--no-interaction` when SKERNEL runs without interaction. Ctrl+C and SIGTERM stop the running step, which has 15 seconds before SIGKILL, so that it stops its own programs first.

A command whose `watch` is `true` starts over from its first step whenever a watched file changes. It checks once a second for changes to the files whose name matches a pattern of `watch-files`, with `*`, `?`, and `[...]`, by default PHP files, `.env` and `.env.*` files, `composer.json`, and `composer.lock`. It always leaves out the vendor directory, `target/`, and directories whose name starts with a dot, so the logs and caches that a running application writes do not restart it. On a change, it stops the running step and starts the first one again; after a step fails or the last one exits, it waits for the next change. Ctrl+C and SIGTERM end it.

`build` and `package` run steps around their work. `build.before` runs before Composer regenerates the autoloader, and `build.after` after the build artifacts are written, wherever a build runs: in the project for `build`, `run`, and the steps that build, and in the copy that `package` builds, where SKERNEL puts the project's settings for them. `package.before` runs in the project before the copy is made, and `package.after` after the package is written. These steps write into the command's output on STDERR, without the terminal, and ask no questions; the first that fails stops the command with a message that names it. A step around a build cannot build, package, or run the project, and a step around packaging cannot package it.

Loading the configuration checks the steps: a step that names no command, a command that reaches itself through its steps, a step around a build or packaging that reaches what it may not, and a step that runs a `start` or `test` that the project does not declare stop the command with a message that names the file and the key.

## Managed PHP

SKERNEL builds, runs, and packages a project with a static PHP build of its own rather than with the PHP on your system. The `php` setting gives the version as `major.minor`, such as `8.4`, which selects that branch's latest release on php.net, or as `major.minor.patch`, such as `8.4.27`. Without a version, SKERNEL selects the latest supported PHP release that satisfies the root package's `require.php`.

The build contains the PHP extensions that the project's installation requires through `ext-*` requirements in the root manifest, in its development requirements when they are installed, and in every installed package, together with `phar`, which packaging needs, and `tokenizer`, which `build` needs. SKERNEL builds it once per platform, version, and extension set with a pinned release of [static-php-cli](https://github.com/crazywhalecc/static-php-cli), producing a static PHP CLI and a micro runtime for standalone binaries, and reuses it afterwards. The micro runtime reports `cli` as `PHP_SAPI`, so a standalone binary starts what requires the CLI, such as a Swoole server, and SKERNEL patches it to keep reading the code inside the binary when Swoole's file hooks, which `SWOOLE_HOOK_ALL` includes, are enabled. On Linux, both are linked statically against musl and compiled for the architecture's baseline CPU, so they do not depend on the Linux distribution; SKERNEL builds them with a pinned release of [Zig](https://ziglang.org), which also links PHP from parts on every platform, as described below. SKERNEL installs Zig itself into its home on first use, where Zig keeps its caches too: it downloads the release as `.tar.gz` from its parts store, which holds each official archive of Zig compressed again, unpacks it without any program of the machine, and installs it only once its content matches the pinned digest of the official archive's.

Building the same runtime again in the same SKERNEL home yields the same files. A build runs in a directory named after the runtime, records the day of the PHP release on php.net as the time it was built, and records the operating system and the architecture as the system that built it, instead of the machine's name: for PHP 8.4.29, `php -v` reports `built: Dec 17 2026 00:00:00`, and `phpinfo()` reports `Build System => Linux x86_64`. When php.net lists no date for the release, the build records the time it runs.

The managed PHP reads no `php.ini` file and scans no directory for one, whatever PHP the machine has installed, and SKERNEL starts it with `-n`, so a `php.ini` that `PHPRC` or `PHP_INI_SCAN_DIR` names stays out as well. It runs with PHP's defaults and the project's `ini` setting, which `build`, `run`, `exec`, and `php` pass as `-d name=value` and `package` writes into the standalone binary, so the project behaves alike on every machine and in its package:

```json
{
    "ini": {
        "memory_limit": "512M",
        "swoole.use_shortname": "Off"
    }
}
```

A value is a string on one line, an integer, or `true` or `false`, which become `1` and `0`, and PHP reads it as it reads `-d name=value`, so `"E_ALL & ~E_DEPRECATED"` sets `error_reporting` as on the command line. The extensions come from the `ext-*` requirements and are built in, so `extension` and `zend_extension` are refused. A PHAR that `package.phar` writes carries no settings and runs with those of the PHP that starts it. A PHP process that the application starts through `PHP_BINARY` gets PHP's defaults, as with `php -d`, unless the application passes the settings on.

When the installation limits the version of `ext-swoole` or `ext-redis`, through a requirement or a conflict, SKERNEL builds the latest stable PECL release that it accepts among those that the parts store keeps, and says so when PECL already lists a newer one that the store does not keep yet. Any other extension is built at the version of SKERNEL's source manifest, such as `zip` 1.22.8, or at the version static-php-cli selects where the manifest pins none of its sources, and a build that ends up with an extension version the installation does not accept fails instead of being used.

static-php-cli builds an extension with only the libraries that it cannot do without, which leaves two extensions short of what a developer expects of them, so SKERNEL asks for the rest. `mbstring` has its regular expression functions, `mb_ereg` and the others. `gd` reads and writes JPEG and WebP beside PNG, GIF, and BMP, and draws text with FreeType; AVIF is not included. A build whose `mbstring` or `gd` lacks one of these fails instead of being used.

A build on the machine keeps its objects as a set of parts: PHP's core, each extension, and the libraries that they use, without debug information, up to about 120 MB for a PHP version. A later runtime whose extensions are all in a set is linked from it with Zig in seconds instead of being built:

```text
Linking PHP 8.4.29 for linux-x86_64 with the extensions phar, tokenizer, and with zlib, which they need, from the parts that a build on this machine kept.
```

A set serves a runtime of its platform and PHP version that SKERNEL would build with the same toolchain, build options, and patches, when it has every required extension at the version that the runtime would be built with: the PECL release that SKERNEL selects for `ext-swoole` or `ext-redis`, and for any other extension a version that the installation accepts. Of the sets that serve, the one with the fewest extensions is used. The linked PHP has the required extensions and those that they need, as a build of them has: `swoole` brings `curl`, `openssl`, and `sockets`, for example. It is checked as a build is before it is used, and every part is checked against the digest that the set recorded. On macOS, Zig links against stubs of the system libraries that the set carries, so a link needs neither Xcode nor its command line tools. Zig prepares itself for a machine once, at its first link there:

```text
Zig prepares itself for this machine once, which takes up to a minute.
```

When a set cannot link the runtime, SKERNEL says why and goes on as if there were no parts:

```text
The parts of this machine could not link PHP 8.4.29: The part ext/swoole/0123-swoole.o in ~/.skernel/parts/linux-x86_64/php-8.4.29/f3947991010e8765/e294ed588299c85e does not match its digest.
```

Keeping the parts needs `nm` and `strip`, which come with the C compiler that a build needs: binutils on Linux and the command line tools on a Mac. Without them, or when the objects cannot be read, the built runtime is used all the same, and SKERNEL says why no parts were kept:

```text
The objects of this build are not kept as parts: nm is not installed.
```

When no set of parts on the machine serves a runtime, SKERNEL links it from prebuilt parts. The releases of [super-kernel-tools/parts](https://github.com/super-kernel-tools/parts), the parts store, publish the parts of every extension that they offer, so that any combination of those extensions links without a build. SKERNEL reads the store's index of its PHP version, recipe, and platform each time a runtime is missing, and downloads only the parts of the link that the machine lacks, eight at a time, into a set of its home, so a later runtime whose extensions are among them links without the network. For a project that `new` creates, that is about 13 MB, of which the PHP of SKERNEL's own Composer, when `new` needs it, brings about 8 MB first; adding `super-kernel/redis` downloads another 0.3 MB:

```text
Downloading 33 prebuilt parts of PHP 8.4.29 for linux-x86_64 (13.1 MB) from github.com.
Linking PHP 8.4.29 for linux-x86_64 with the extensions dom, filter, iconv, libxml, mbstring, pcntl, phar, posix, sockets, swoole, tokenizer, xmlwriter, and with curl, openssl, xml, zlib, which they need, from prebuilt parts.
```

A new release of the store, such as one with a newer Swoole, fills a new set of its own. The parts of the link whose every file another set of parts on the machine already holds come from that set instead of the network, as hard links where the file system allows them and as copies otherwise, each checked against the digest of the new index; only the other parts are downloaded, and the new set stays whole when an older one is removed:

```text
Taking 10 prebuilt parts of PHP 8.4.29 for linux-x86_64 (6.3 MB) from the other sets of parts on this machine.
Downloading 20 prebuilt parts of PHP 8.4.29 for linux-x86_64 (6.7 MB) from github.com.
```

The first link on a machine also downloads Zig from the parts store, 86 to 93 MB, and Zig prepares itself for the machine once; later links take seconds. The store offers the official extensions, `swoole`, and `redis`, at the versions that SKERNEL selects for a SuperKernel project, and its own README lists what it leaves out, such as `snmp`. Its parts serve a runtime as a set that a build kept serves one, and `curl` from them speaks LDAP, because the store builds it beside OpenLDAP. Each archive has to match the size and the SHA-256 digest that the index names, and each file in it the digest of the index, before it joins the set. The digests are published beside the parts, so they prove an intact download, not its origin. Once the store offers the parts, a failure to download or link them stops the command:

```text
The prebuilt parts cannot provide PHP 8.4.29: The download of https://github.com/super-kernel-tools/parts/releases/download/php-8.4.29-f3947991010e8765/linux-x86_64-ext-swoole-0123456789abcdef.tar.gz does not match its expected checksum. Set "prebuilt" to false in skernel.json to build it on this machine.
```

When the store offers no parts of a required extension, or not the version that the runtime takes, SKERNEL builds the runtime and keeps its parts:

```text
The parts store offers no prebuilt parts of snmp for PHP 8.4.29 on linux-x86_64; building PHP 8.4.29 for linux-x86_64 with static-php-cli.
The prebuilt parts of PHP 8.4.29 for linux-x86_64 have swoole 6.2.7, where the project takes 6.2.8; building PHP 8.4.29 for linux-x86_64 with static-php-cli.
```

It builds as well when the store has no parts of the PHP version and recipe, such as a PHP release that the store has not built yet, and when the store cannot be reached, naming the request that failed and the status of its last answer, if one arrived:

```text
The parts store has no prebuilt parts of PHP 8.4.30 for linux-x86_64 with the recipe f3947991010e8765; building PHP 8.4.30 for linux-x86_64 with static-php-cli.
The parts store could not be reached: Unable to download https://github.com/super-kernel-tools/parts/releases/download/php-8.4.29-f3947991010e8765/linux-x86_64.json: github.com answered with status 503. Building PHP 8.4.29 for linux-x86_64 with static-php-cli.
```

Such a build still takes from the store the sources that the SKERNEL home does not keep, and stops when the store cannot give them.

With `prebuilt` set to `false`, SKERNEL builds every runtime on the machine, or links it from the parts of an earlier build there, and reads no index of prebuilt parts and downloads no parts of PHP. Zig, which a build on Linux and every link need, still comes as `.tar.gz` from the parts store, or from the mirror that `SKERNEL_PARTS_STORE` names, and so do the sources of a build, each checked against the digest SKERNEL pins; neither can alter Zig, which is checked against the pinned digest of the official archive's content.

The `SKERNEL_PARTS_STORE` environment variable names a mirror of the parts store, such as one that a company or a region runs, in place of the store's releases. SKERNEL then reads the indexes and downloads the parts, Zig's `.tar.gz`, and the sources of builds from the mirror, and the download lines name the mirror's host:

```bash
export SKERNEL_PARTS_STORE=https://mirror.example.com/skernel-parts/
skernel new app
```

```text
Downloading 24 prebuilt parts of PHP 8.4.29 for linux-x86_64 (8.5 MB) from mirror.example.com.
```

A mirror holds a directory for each release tag of the store with all of that release's files, as the releases do, such as `<address>/php-8.4.29-f3947991010e8765/linux-x86_64.json` and `<address>/zig-0.17.1/`, for builds `<address>/sources-c10d28299c059537/` and `<address>/sources-php-src/`, the sources of SKERNEL's source manifest and of PHP, and `<address>/sources-pecl/`, the sources of PHP's PECL extensions; SKERNEL adds the trailing slash when the address lacks it. A project that limits the version of `swoole` or `redis`, as every project that `skernel new` creates does, needs `sources-pecl` even without a build: SKERNEL reads its index at most once a day to select the release, also for a runtime linked from prebuilt parts or already in the SKERNEL home, so a mirror without it fails such a project's commands. Fill the mirror from the store's releases, for example with `gh release download php-8.4.29-f3947991010e8765 -R super-kernel-tools/parts -D php-8.4.29-f3947991010e8765` in its directory, and the sources' directories the same way. Only an `https://` address is accepted; an empty variable means the store itself, and any other value stops the command with `SKERNEL_PARTS_STORE must be an https:// address, not '<value>'.`. Trust a mirror as you trust the store: its index decides the digests that SKERNEL checks the parts against, so a mirror that alters an index can alter the parts, and likewise the PECL extensions in `sources-pecl`. Zig and the sources of SKERNEL's source manifest are still checked against their pinned digests, and the source of PHP against the digest that php.net publishes.

Everything SKERNEL downloads and builds lives in its home directory, `~/.skernel`, or the directory given by the `SKERNEL_HOME` environment variable, which a relative path names against the directory that SKERNEL starts in; the steps and programs that SKERNEL starts get that directory as an absolute path:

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

Linking a runtime from prebuilt parts needs only network access, and no program besides SKERNEL. SKERNEL verifies every download against the CA certificates of php.ini, of `SSL_CERT_FILE` or `SSL_CERT_DIR`, or of the system, and on a system without any, against the Mozilla roots that it carries. On macOS, SKERNEL reads the system's CA certificates from a file, usually `/etc/ssl/cert.pem`, and not from the keychain, so a root that an organization installs only in the keychain is not trusted. Add such a root to that file, which the message of a failed download names, or set `SSL_CERT_FILE` to a file that holds it together with the public roots, since that file replaces the system's certificates. Building a runtime needs network access and the build tools that static-php-cli requires, such as a C compiler, `perl`, `re2c`, `autoconf`, `automake`, `cmake`, `libtool`, and `gettext`. An extension whose sources SKERNEL's source manifest does not pin, such as `snmp`, still has static-php-cli download those sources from their upstreams, unchecked, with `curl`, and with `git` for a source that it clones. A build downloads its sources from the parts store, or from the mirror that `SKERNEL_PARTS_STORE` names, and stops when neither can give them; the source of PHP comes from php.net where the store does not keep it yet. SKERNEL never installs system packages; when a build fails, static-php-cli's output on STDERR names what is missing, and the job's directory is kept for inspection. The static-php-cli binary is verified against its pinned SHA-256 digest before it runs, and Zig's `.tar.gz` from the parts store against the pinned digest of the official archive's content before SKERNEL installs it, so neither a mirror nor the store can alter or replace Zig. php.net and PECL answers are cached for a day and reused when those sites cannot be reached.

Downloads go through the proxy that the environment names, as with curl: `https_proxy` or `HTTPS_PROXY` for HTTPS, `http_proxy` or `HTTP_PROXY` for HTTP, and `no_proxy` or `NO_PROXY` for the comma-separated hosts, with their subdomains, that bypass it. static-php-cli and Composer, which SKERNEL runs, read the same variables. When a server cannot be reached through a proxy, the message names the proxy, without its credentials.

A server has 20 seconds to accept a connection and to begin its answer. A request for a release index, a list, or a digest that receives no response or a server error is tried twice more, after one second and after two, and SKERNEL says so; an answer such as a missing file is final. A download that fails after an answer names the host that sent the last one and its status, such as `api.github.com answered with status 403`. A download that receives nothing for 60 seconds, or that ends before the length the server announced, stops the command and says how much arrived, so that running it again retries it.

## Commands

### new

```text
skernel new <directory> [--composer=<binary>]
```

`new` creates a project in `<directory>`, a path relative to the global `-d`/`--working-dir` option or the current directory, from the [`super-kernel/skeleton`](https://github.com/super-kernel/skeleton) package with Composer's `create-project` command. Platform requirements are not checked against the PHP that runs Composer, because the project runs on its managed PHP.

A released SKERNEL creates the skeleton at exactly its own version, so SKERNEL 1.0.0-alpha.3 creates `super-kernel/skeleton` 1.0.0-alpha.3; SKERNEL run from source, which has no version, creates it from the development line. The version only selects the template: the template has no `composer.lock`, so Composer resolves its requirements when it creates the project.

With `--composer`, that binary is used. Otherwise SKERNEL uses the first working Composer 2 it finds: `composer` or `composer.phar` in `PATH`, then `~/.local/bin/composer`, `~/bin/composer`, `~/.config/composer/vendor/bin/composer`, and `~/.composer/vendor/bin/composer`. A working Composer 2 is one that reports PHP 8.4 or later in `--version`, because Composer runs the project's scripts, such as the skeleton's installer, with its own PHP, and SuperKernel supports no older PHP; an explicitly chosen Composer is not checked. When there is none, it downloads a pinned Composer release, verified against its SHA-256 digest, into its home directory and runs it with a managed PHP, which it links from prebuilt parts or builds the first time, as described under [Managed PHP](#managed-php). That PHP has the `zip` extension, so Composer unpacks packages on a machine without `unzip` or `7z` too, and says so with a warning; with `unzip` installed, it uses that command instead. No project and so no configuration file exists yet, so a `prebuilt` setting cannot apply here.

Composer gets the terminal when there is one, so the skeleton can ask whether to add a bootstrap entry script, `bin/bootstrap.php`. The answer defaults to no, because SKERNEL writes the project's entry itself when it builds, runs, or packages the project. With `--no-interaction`, or without a terminal, the skeleton takes that default.

```text
Project created in /path/to/my-app.
```

A directory that exists and is not empty, a Composer that is not found or fails, or a managed PHP that cannot be provided prints a short message on STDERR and exits with status 1. When Composer fails for a released SKERNEL, the message also names the skeleton version it asked for and says to run `skernel self-update` and create the project again if Composer could not find that version.

### composer

```text
skernel composer [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`composer` runs Composer in the project directory with the given arguments, so that the project's dependencies change without a PHP or a Composer on the machine. Options for Composer go after `--`, as in `skernel composer -- require monolog/monolog -W`; arguments alone need none, as in `skernel composer update`. The project needs a `composer.json` but no installed dependencies, so `skernel composer install` works in a fresh clone.

It uses the Composer that the configuration file's `composer` setting names, or else SKERNEL's own, which runs on a managed PHP of the 8.4 branch, as described under [`new`](#new). It never uses a Composer found in `PATH`, whose PHP may be another version. Composer checks the PHP version but not the `ext-*` requirements, because SKERNEL builds a project's managed PHP with the extensions that its installation requires. For that, SKERNEL sets `COMPOSER_IGNORE_PLATFORM_REQ=ext-*`, and Composer reports it on STDERR:

```text
COMPOSER_IGNORE_PLATFORM_REQ is set to ignore ext-*. You may experience unexpected errors.
```

Set `COMPOSER_IGNORE_PLATFORM_REQ` or `COMPOSER_IGNORE_PLATFORM_REQS` yourself to choose otherwise. Composer gets the terminal when there is one, so its questions and colors work; otherwise its STDOUT and STDERR become SKERNEL's. SKERNEL's `--ansi`, `--no-ansi`, and `--no-interaction` are passed on, and SKERNEL exits with Composer's exit status. `composer` does not build: after a command that changes the dependencies, run `skernel build`, or `skernel run`, which builds first.

A missing `composer.json`, an invalid configuration file, or a Composer or managed PHP that cannot be provided or started prints a short message on STDERR and exits with status 1.

### exec

```text
skernel exec [-d|--working-dir=<dir>] [--] <program> [<arguments>...]
```

`exec` runs a PHP program that the project's dependencies install in Composer's bin directory, such as `phpunit`, on the project's managed PHP in the project directory, so that the program has the extensions that the project's dependencies require. The bin directory is the project's `config.bin-dir`, by default `vendor/bin`. Options for the program go after `--`, as in `skernel exec phpunit -- --filter=Route`. `exec` does not build: a program that needs the build artifacts runs after a `build` step, as in `["build", "exec phpunit"]`.

The program gets the terminal when there is one, and SKERNEL exits with its exit status. A program that is not in the bin directory, for which the message lists the programs that are there or says to install the dependencies first, a program that is not PHP, such as a shell script, an invalid configuration file, or a managed PHP that cannot be provided prints a short message on STDERR and exits with status 1.

### php

```text
skernel php [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`php` runs the project's managed PHP with the arguments, in the project directory, so that a script or a line of code runs on the PHP that the project is built with: its version, the extensions that the project's dependencies require, and the project's `ini` setting, without a PHP on the machine. The first argument that is not an option is a script, as in `skernel php bin/import.php users.csv`. Options go after `--`, those of PHP as in `skernel php -- -r 'echo PHP_VERSION, PHP_EOL;'` or `skernel php -- -m`, and those of a script as in `skernel php -- bin/import.php --dry-run`. `php` does not build: a script that needs the build artifacts runs after a `build` step, as in `["build", "php bin/import.php"]`.

PHP gets the terminal when SKERNEL's input and output are a terminal. When SKERNEL's input is piped or redirected, PHP reads it instead, as in `skernel php < bin/import.php`. SKERNEL exits with PHP's exit status. An invalid configuration file or a managed PHP that cannot be provided prints a short message on STDERR and exits with status 1.

### run

```text
skernel run [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`run` builds the project as `build` does and then runs it from source with its managed PHP, in a separate process in the project directory. `<arguments>` go to the application, as they go to a packaged one, so `skernel run app:import` runs one of its commands; put options for the application after `--`, as in `skernel run -- list --raw`. The application gets the terminal when there is one, and SKERNEL exits with its exit status. `run` runs the application once and never watches; to start the project and start it over when its files change, declare `start`, see [start and test](#start-and-test).

Ctrl+C and SIGTERM stop the application, with SIGTERM and then SIGKILL after 10 seconds, before SKERNEL exits. The failures of `build`, and an application that cannot start, print a short message on STDERR and exit with status 1.

### start and test

```text
skernel start [-d|--working-dir=<dir>] [--] [<arguments>...]
skernel test [-d|--working-dir=<dir>] [--] [<arguments>...]
```

`start` starts the project and `test` tests it, each with the steps that the project's configuration file declares for it under `commands`, as in a project that `new` creates:

```json
{
    "commands": {
        "start": {"steps": "run swoole:start", "watch": true},
        "test": ["build", "exec phpunit"]
    }
}
```

They run as the commands that a project declares, see [Project commands](#project-commands): with these steps, `skernel start` builds the project and starts its Swoole server, and starts over whenever a watched file changes, and `skernel test -- --filter=Route` builds the project and runs PHPUnit on its managed PHP with `--filter=Route`. A project that declares no such command gets a message that shows what to declare, and SKERNEL exits with status 1.

### clean

```text
skernel clean [-d|--working-dir=<dir>]
```

`clean` removes the project's `target/` directory and its `<vendor>/.cache` build artifacts, and says what it removed. A package written elsewhere through the `package.output` setting stays, and so does a link in place of either directory, with what it points to: `clean` says it left the link. The project's dependencies do not have to be installed.

### self-update

```text
skernel self-update
```

`self-update` replaces a standalone SKERNEL with the binary of the [latest GitHub Release](https://github.com/super-kernel-tools/skernel/releases/latest), named `skernel-<platform>`, such as `skernel-linux-x86_64`. The download is verified against the SHA-256 digest that GitHub reports for it, and the binary keeps its permissions. When SKERNEL already has that version, nothing is downloaded; any other version is replaced. When SKERNEL is started through a link, the file that the link names is replaced and the link stays.

A SKERNEL installed from its [`.deb` or `.rpm` package](#packages-for-apt-and-dnf) or with [Homebrew](#homebrew) is upgraded with that package manager instead. `self-update` finds the `INSTALLER` file beside the binary's real path, replaces nothing, and, before it contacts GitHub, says on STDERR how to upgrade and exits with status 1:

```text
SKERNEL was installed from its .deb package, so self-update replaces nothing. Upgrade it with the latest release's package:
  curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/skernel-linux-x86_64.deb
  sudo apt install ./skernel-linux-x86_64.deb
```

For an `.rpm` package it names the `.rpm` and `dnf`, and for Homebrew `brew upgrade skernel`.

Running from source, a latest release that cannot be read or has no verified binary for the platform, or a binary that cannot be replaced prints a short message on STDERR and exits with status 1. GitHub's API allows 60 requests an hour from one address without a token, which a machine of its own practically never reaches, but an address that many machines share can; SKERNEL sends no token, and when GitHub limits the read, the message says what GitHub's answer says: for the hourly limit, that it is used up, until when in UTC and in how many minutes, and to try again then; for a short limit, how long GitHub asks to wait:

```text
Unable to read the latest SKERNEL release from GitHub: its API allows 60 requests an hour from this address, and they are used up until 09:12 UTC, in 23 minutes; try again then.
Unable to download https://api.github.com/repos/super-kernel-tools/skernel/releases/latest: api.github.com answered with status 403.
```

### build

```text
skernel build [-d|--working-dir=<dir>]
```

`build` generates the build artifacts that the application loads at start and writes them to the project's `<vendor>/.cache` directory, honouring its `config.vendor-dir`: the package records with their class maps, the attributes collected from those classes, a build stamp, and whatever the project's components write when the build publishes `SuperKernel\Event\ApplicationBuild`, such as the prepared proxies of `super-kernel/aop`. A SuperKernel application started without them, or with artifacts from an older `composer.lock`, stops with a message that names `skernel build`. The project must have its dependencies installed, including `super-kernel/metadata`, `super-kernel/context`, and `super-kernel/di`, and the build covers the packages of that installation.

Before it generates anything, `build` regenerates the project's Composer autoloader with Composer's `dump-autoload` command, so the build and the application find a class added since `composer install` without a `composer dump-autoload` of your own. It uses the Composer that the `composer` setting names, or else the first working Composer 2 it finds, or else its own, as [`new`](#new) does. Composer applies the project's own autoloader settings, such as `config.optimize-autoloader` and `config.classmap-authoritative` in `composer.json`, and the development autoload rules follow the installation: a project installed with `--no-dev` stays without them. Composer runs in its own process, and so do the project's `pre-autoload-dump` and `post-autoload-dump` scripts that it runs. When Composer cannot be provided or fails, the build stops before it generates anything and keeps the previous artifacts.

The project's `build.before` steps run before Composer regenerates the autoloader, and its `build.after` steps after the build artifacts are written, see [Project commands](#project-commands); a step that fails stops the build.

The build runs in two separate processes of the managed PHP CLI, so SKERNEL never loads the project's code itself. The first loads the project's own autoloader, checks that the installed `super-kernel/metadata` uses the build protocol this SKERNEL generates, maps the classes of every installed package, collects the attributes of the classes that declare any, and publishes the records through the project's own `super-kernel/metadata` and `super-kernel/annotator`. A class that cannot be loaded or whose attribute cannot be created is skipped, even when loading it ends the process with a fatal error. The second process bootstraps the container from the records, has DI create its definers, which check the project's declarations, and then publishes `ApplicationBuild` through the project's PSR-14 event dispatcher, when the project has both the event and a dispatcher, without resolving or running the application. A declaration that DI or a component rejects, such as a `#[Provider]` or `#[FactoryProvider]` that two classes declare for the same class, or a `#[Provision]` that two methods declare, stops the build, and the first line on STDERR names both declarations, followed by the errors that it caused.

Everything that the steps, Composer, and the processes write goes to STDERR, followed by the project's own skipped classes, one per line, sorted by class:

```text
SKERNEL skipped 2 classes whose attributes could not be collected:
  acme/app App\Broken\Listener: Error: Class "App\Missing" not found
  acme/app App\Broken\Proxy: fatal error: Declaration of App\Broken\Proxy::run() must be compatible with ...
```

A skipped class of a dependency is not listed, because the project cannot change it: an installed package can carry classes for an integration whose own packages the project does not install. The build records keep every skipped class, and the application reads them through `SuperKernel\Contract\ScanDiagnosticsInterface`.

On success STDOUT carries one line:

```text
Build artifacts written to /path/to/my-app/vendor/.cache.
```

When the project's `super-kernel/metadata` uses another build protocol, the build stops before it writes anything and says which side to upgrade: SKERNEL, for example with `skernel self-update`, or the project's SuperKernel packages. A project without `super-kernel/metadata` predates SKERNEL-generated artifacts and needs SuperKernel 1.0.0-alpha.2 or later. That, a missing project or dependencies, an invalid configuration file, a managed PHP or Composer that cannot be provided, a Composer that fails to regenerate the autoloader, a step that fails, a rejected declaration, or a failed build prints a short message on STDERR and exits with status 1.

### package

```text
skernel package [-d|--working-dir=<dir>]
```

`package` turns the project into a standalone executable binary, or into a PHAR when `package.phar` is `true`. It builds a temporary copy of the project, so that only the project's own steps around packaging work on the project itself:

1. It runs the project's `package.before` steps in the project, see [Project commands](#project-commands).
2. It copies the project without its vendor directory, VCS metadata such as `.git`, its `target/` directory, its `skernel.json` and `skernel.json.dist`, and the `.env` and `.env.*` files in its root directory, which usually hold machine-local secrets; a packaged application reads its environment from the process environment.
3. It keeps in the copy only the files that `composer archive` would put into the project's archive, as the Composer that `build` uses selects them: the paths that the root `.gitattributes` marks `export-ignore`, also through a macro, and those that match the patterns of `archive.exclude` in `composer.json` stay out, so that tests, documentation, and CI files can stay out of the binary as they stay out of a Composer archive. `composer.json` and `composer.lock` stay even when they are excluded, because the installation and the build need them. The project's archive scripts do not run, and Composer's output shows only when it fails. A project with neither setting keeps every copied file.
4. It installs the copy's dependencies from the project's `composer.lock` with the Composer that `build` uses: the one the `composer` setting names, or else the first working Composer 2 it finds, or else its own. Development dependencies are left out unless `package.dev` is `true`. The project must have a `composer.lock`, but its own dependencies need not be installed. Composer does not check platform requirements against the PHP that runs it, because the managed PHP is the package's platform.
5. It runs `build` on the copy with the managed PHP of that installation and the same Composer. The project's `build.before` and `build.after` steps run in the copy, with the project's settings, which leave the copy again before it is archived.
6. It archives the copy into a PHAR whose stub loads the copy's autoloader, obtains the application container, and runs the application, so no entry script is needed.
7. It writes the managed micro runtime, or the file that `package.runtime` names, followed by the project's `ini` settings and the PHAR to the output path, or only the PHAR when `package.phar` is `true`, and makes the result executable. A micro runtime named by `package.runtime` must report `cli` as `PHP_SAPI` for the result to start a Swoole server; with static-php-cli, build it with `--with-micro-fake-cli`. Such a runtime lacks the patch of SKERNEL's own runtimes, so a coroutine with Swoole's file hooks reads wrong bytes from the binary.
8. It runs the project's `package.after` steps in the project.

The output path is `package.output`, by default `target/<name>`, or `target/<name>.phar` for a PHAR, where `<name>` is the last segment of the root package's name, or the project directory's name when the package has none. Everything that the steps and the copy's Composer, build, and archive processes write goes to STDERR, and on success STDOUT carries one line:

```text
Package written to /path/to/my-app/target/my-app.
```

A missing `composer.lock`, a runtime file that is not found, a step that fails, a failed installation, build, or archive, or any of the failures of `build` prints a short message on STDERR and exits with status 1.

## Releases

Pushing a tag that is a [SemVer 2.0](https://semver.org) version, such as `1.2.3` or `1.3.0-rc.1`, without a `v` prefix, publishes a [GitHub Release](https://github.com/super-kernel-tools/skernel/releases) with a binary for each of `linux-x86_64`, `linux-aarch64`, `macos-aarch64`, and `macos-x86_64`, and a `.deb` and an `.rpm` package for each Linux one. Before anything is published, each binary is checked by creating, testing, packaging, and serving a project, and each package is installed, checked, and removed again, the `.deb` with apt on Ubuntu and the `.rpm` with dnf on Fedora. Every binary and package is published with a build attestation, as described under [Verifying a download](#verifying-a-download). Before the release, the Homebrew formula is checked and installed with this run's binaries on Linux; after it, the release commits the formula to the tap, and SKERNEL is installed from there once more. Any other tag fails.

`macos-x86_64` is for Intel Macs, which Apple and Homebrew no longer support. SKERNEL supports them for as long as GitHub provides Intel macOS runners to build and check their binary and their prebuilt parts.

The newest tag is always the [latest release](https://github.com/super-kernel-tools/skernel/releases/latest), which `self-update` installs, whatever its version says. SKERNEL keeps no older version line and does not support moving back to an older version.

## Requirements

- An installed SKERNEL, only to run SKERNEL from source: it runs the clone on a managed PHP with the extensions that the clone's `composer.json` requires, so the machine needs no PHP and no Composer of its own.
- Network access the first time a managed PHP is needed, and static-php-cli's build tools when it is built on the machine instead of linked from prebuilt parts, as described under [Managed PHP](#managed-php).

## Running from source

To work on SKERNEL itself, run it from a clone of this repository with an installed SKERNEL, as any project runs: `skernel run` builds the clone, which regenerates its autoloader and its build artifacts, so a change to SKERNEL's sources takes effect at the next run, and then runs it from source with the clone's managed PHP. Every class of SKERNEL is internal, marked `@internal`: SKERNEL is a tool, not a library, and none of its classes is a contract for other code. Everything after `--` goes to the SKERNEL from source, which works on the project in the current directory, or in the one that its own `-d` names:

```bash
git clone https://github.com/super-kernel-tools/skernel.git
cd skernel
skernel -n composer -- install --no-dev
skernel run -- list
skernel run -- build -d ../my-app
skernel run -- package -d ../my-app
```

## License

SKERNEL is released under the [MIT License](LICENSE).
