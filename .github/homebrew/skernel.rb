# Rendered by the release of super-kernel-tools/skernel from its .github/homebrew/skernel.rb, which every new release
# replaces this file with; change that template instead.
class Skernel < Formula
  desc "Command-line project tool for SuperKernel applications"
  homepage "https://github.com/super-kernel-tools/skernel"
  version "@VERSION@"
  license "MIT"

  on_macos do
    on_arm do
      url "@BASE_URL@skernel-macos-aarch64"
      sha256 "@SHA256_MACOS_AARCH64@"
    end
    on_intel do
      url "@BASE_URL@skernel-macos-x86_64"
      sha256 "@SHA256_MACOS_X86_64@"
    end
  end

  on_linux do
    on_arm do
      url "@BASE_URL@skernel-linux-aarch64"
      sha256 "@SHA256_LINUX_AARCH64@"
    end
    on_intel do
      url "@BASE_URL@skernel-linux-x86_64"
      sha256 "@SHA256_LINUX_X86_64@"
    end
  end

  # The binary keeps a directory of its own, with the mark that tells self-update to leave upgrades to Homebrew. The
  # completion scripts are the ones that it prints. zsh loads _skernel as the body of a function of that name at the
  # first Tab, when the script only registers its own function, so the line appended to it completes that Tab too.
  def install
    libexec.install File.basename(stable.url) => "skernel"
    (libexec/"skernel").chmod 0755
    (libexec/"INSTALLER").write "homebrew\n"
    bin.install_symlink libexec/"skernel"
    generate_completions_from_executable(libexec/"skernel", "completion")
    (zsh_completion/"_skernel").append_lines '@ZSH_AUTOLOAD@'
  end

  test do
    assert_equal "SKERNEL #{version}", shell_output("#{bin}/skernel --version").strip
  end
end
