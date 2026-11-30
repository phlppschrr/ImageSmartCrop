# Prebuilt `smartcrop` Binaries

Place the compiled `smartcrop` binary matching your server platform in this directory (or in a directory outside the webroot and set **Custom Binary Path** in the module settings):

| Platform | Expected Filename |
|---|---|
| Linux x86-64 (Intel/AMD, static musl) | `smartcrop-linux-x86_64` |
| Linux ARM64 (static musl) | `smartcrop-linux-aarch64` |
| macOS Apple Silicon | `smartcrop-macos-aarch64` |
| macOS Intel | `smartcrop-macos-x86_64` |

Ensure the binary has execute permissions:

```bash
chmod +x smartcrop-linux-x86_64
```

On Apache servers, `.htaccess` in this directory denies direct HTTP downloads. On Nginx, deny access to `/site/modules/ImageSmartCrop/bin/` or store the binary outside the document root.
