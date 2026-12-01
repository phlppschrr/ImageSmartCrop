# Prebuilt `smartcrop` Binaries

Prebuilt, verified `smartcrop` CLI binaries and portable SHA-256 checksums for all four supported platforms are bundled in this directory inside every **GitHub Release** (`ImageSmartCrop-module.zip`), and are intentionally gitignored (`bin/smartcrop-*`) in the source repository.

Install the complete module archive (including all four platform binaries for seamless macOS-to-Linux workflows) from:

```text
https://github.com/phlppschrr/ImageSmartCrop/releases/latest/download/ImageSmartCrop-module.zip
```

`ImageSmartCrop` automatically detects the server's operating system and CPU architecture and selects the matching binary at runtime:

| Platform | Binary Filename | Checksum File | Linking |
|---|---|---|---|
| Linux x86-64 (Intel/AMD) | `smartcrop-linux-x86_64` | `smartcrop-linux-x86_64.sha256` | Statically linked (musl) |
| Linux ARM64 | `smartcrop-linux-aarch64` | `smartcrop-linux-aarch64.sha256` | Statically linked (musl) |
| macOS Apple Silicon | `smartcrop-macos-aarch64` | `smartcrop-macos-aarch64.sha256` | Native macOS |
| macOS Intel | `smartcrop-macos-x86_64` | `smartcrop-macos-x86_64.sha256` | Native macOS |

## Integrity Verification

Verify any binary locally inside this directory:

```bash
# Linux
sha256sum -c smartcrop-linux-x86_64.sha256

# macOS
shasum -a 256 -c smartcrop-macos-aarch64.sha256
```

## Execute Permissions & Custom Paths

When ProcessWire extracts a module ZIP archive, PHP's ZIP extractor may strip Unix execute bits. `ImageSmartCrop` automatically restores safe execute permissions (`0755`, or preserving restrictive group/other read masks — never `0777`) on allowlisted bundled binaries inside this directory.

If your server prevents PHP from calling `chmod()` (or mounts the webroot `noexec`):

1. Set permissions manually via SSH/SFTP:
   ```bash
   chmod 755 smartcrop-linux-x86_64
   ```
2. Or move the binary outside your public webroot (for example `/home/account/bin/smartcrop-linux-x86_64`), make it executable, and configure **Custom Binary Path** in the ProcessWire module settings.

## Web Server Security

- **Apache**: `.htaccess` in this directory denies direct HTTP downloads.
- **Nginx**: Deny access to `/site/modules/ImageSmartCrop/bin/` in your server block, or relocate the binary outside the document root via **Custom Binary Path**.

## Licensing & Corresponding Source

The `smartcrop-*` binaries are licensed under **AGPL-3.0-only** (see `../LICENSES/AGPL-3.0` and `../LICENSES/THIRD-PARTY-NOTICES.md`). Matching corresponding source code and build definitions are published at https://github.com/phlppschrr/ImageSmartCrop.
