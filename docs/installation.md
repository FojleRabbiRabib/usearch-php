# Installation Guide — usearch-php

This extension provides in-process vector similarity search (HNSW) for PHP 8.3, 8.4, and 8.5,
backed by a statically linked build of USearch 2.26.2.

---

## 1. Using PIE (Recommended)

[PIE (PHP Installer for Extensions)](https://github.com/php/pie) is the official modern replacement
for PECL.

```bash
pie install usearch-php/usearch
```

PIE will automatically match and download the pre-packaged binary archive for your exact PHP version,
architecture, and libc flavour (`glibc` or `musl`).

---

## 2. Installing from the package repository (apt and dnf)

One signed repository serves the extension through `apt` (Debian, Ubuntu) and `dnf`
(Enterprise Linux, Fedora), and normal system upgrades keep it current. Supported and tested:
Ubuntu 22.04, 24.04 and 26.04, Debian 12 and 13, EL 8, 9 and 10, and Fedora 44, each on
`amd64`/`arm64` (x86_64/aarch64).

The one-step setup adds the key and the repository source and refreshes the indexes:

```bash
curl -fsSL https://pkg.rabib.me/setup.sh | sudo bash
sudo apt install php8.3-usearch      # Debian/Ubuntu (php8.4-, php8.5- likewise)
sudo dnf install php-usearch         # EL/Fedora, distribution PHP (php83-php-usearch: Remi versioned)
```

The manual flow is the keyring package first, a fingerprint comparison second, and the
repository source third. The first download is trust on first use: compare the printed
fingerprint with the one published in the repository documentation before trusting it.

Debian and Ubuntu:

```bash
curl -fsSLO https://pkg.rabib.me/keyring/rabib-archive-keyring.deb
apt-get install -y ./rabib-archive-keyring.deb
gpg --show-keys --with-fingerprint /usr/share/keyrings/rabib-archive-keyring.gpg   # compare
```

Then write `/etc/apt/sources.list.d/rabib.sources` with `Signed-By:` limited to the keyring
file, run `apt-get update`, and install `php8.3-usearch` (or `php8.4-`, `php8.5-`).

Enterprise Linux and Fedora:

```bash
curl -fsSLO https://pkg.rabib.me/keyring/rabib-release.rpm
dnf install -y ./rabib-release.rpm
gpg --show-keys --with-fingerprint /etc/pki/rpm-gpg/RPM-GPG-KEY-rabib   # compare
```

Then import the key, write `/etc/yum.repos.d/rabib.repo` enabling only the section that
matches the installed PHP (`rabib-php83`, `rabib-php84`, `rabib-php85`), run
`dnf -y makecache`, and install `php-usearch` (distribution PHP) or `php83-php-usearch`
(Remi versioned PHP).

The complete walkthrough, including the exact sources and repository files, lives at
[pkg.rabib.me](https://pkg.rabib.me/); every command there is run on a real `apt` or `dnf`
of each supported distribution by the repository's own container tests.

---

## 3. Compiling from Source

### Prerequisites
- PHP 8.3, 8.4, or 8.5 with development headers (`php-dev` or `php8.x-dev`)
- A C++17-capable compiler (`g++` >= 9 or `clang++` >= 10)
- `curl`, `tar`, and `sha256sum` to fetch the verified vendored USearch tree

### Build steps

```bash
# 1. Clone the repository
git clone https://github.com/FojleRabbiRabib/usearch-php.git
cd usearch-php

# 2. Fetch and SHA-256 verify the pinned USearch core + submodules
./tools/fetch-usearch.sh

# 3. Configure and build
phpize
./configure --enable-usearch
make -j$(nproc)

# 4. Run tests
php tools/test-phpt.php

# 5. Install
sudo make install
```

### Enable the extension

Add the extension directive to your `php.ini` or `/etc/php/8.x/mods-available/usearch.ini`:

```ini
extension=usearch.so
```

Verify that the extension is active:

```bash
php -m | grep usearch
php -r 'echo Usearch\Index::version() . PHP_EOL;'
```

---

## 4. Prebuilt Binaries (Manual Install)

GitHub Releases publishes standalone per-ABI `.so` binaries alongside the PIE archives, a
`SHA256SUMS` covering every asset, and a cosign bundle per asset:

```bash
curl -fsSLO https://github.com/FojleRabbiRabib/usearch-php/releases/latest/download/usearch-php8.3-linux-x86_64.so
curl -fsSLO https://github.com/FojleRabbiRabib/usearch-php/releases/latest/download/usearch-php8.3-linux-x86_64.so.bundle
cosign verify-blob --bundle usearch-php8.3-linux-x86_64.so.bundle \
    --certificate-identity \
    https://github.com/FojleRabbiRabib/usearch-php/.github/workflows/release.yml@refs/tags/<tag> \
    --certificate-oidc-issuer https://token.actions.githubusercontent.com \
    usearch-php8.3-linux-x86_64.so
sudo install -m 0755 usearch-php8.3-linux-x86_64.so "$(php-config --extension-dir)/usearch.so"
echo "extension=usearch.so" | sudo tee /etc/php/8.3/mods-available/usearch.ini
```

`<tag>` is the tag of the release the asset came from — `releases/latest` always names the
newest one. Musl builds are published the same way (`usearch-php8.N-linux-musl-x86_64.so`).
The identity pins the exact release workflow and tag, so a bundle signed anywhere else fails.

---

## 5. Control-panel PHP stacks

cPanel / EasyApache 4 and CloudLinux alt-php are closed PHP ecosystems with their own extension
directories and toolchains, and are not covered by the package repository. Build from source
against the stack's own `php-config` (for example under `/usr/local/bin/php-config` or the
alt-php path), install the module into the directory that stack's `php-config --extension-dir`
reports, and add the `extension=` directive to that stack's ini. A prebuilt binary installs
the same way; the glibc floor below applies.

---

## 6. Minimum glibc floor

Prebuilt glibc Linux binaries are built on AlmaLinux 8 and require **glibc 2.28 or newer**
(Ubuntu 20.04+, Debian 10+, RHEL and derivatives 8+; the provenance record shipped with every
release names the exact symbol floor). They link the C++ runtime statically and depend on the C
library only. Older systems should build from source.
