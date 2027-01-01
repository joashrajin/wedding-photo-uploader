# Agent & Maintainer Guide

This repository contains **Aisle Album** (`aisle-album`), a WordPress plugin for wedding guest photo and video uploads with moderation and gallery Gutenberg blocks.

## Version parity requirements

All six version locations must match exactly before packaging or tagging a release:

1. `aisle-album.php` — plugin header `Version:`
2. `aisle-album.php` — constant `AISLE_ALBUM_VERSION` (used by `includes/class-aisle-album-activator.php` for upgrade detection)
3. `readme.txt` — `Stable tag:`
4. `package.json` — `"version"`
5. `blocks/uploader/block.json` — `"version"`
6. `blocks/gallery/block.json` — `"version"`

When creating a release tag, the tag name must match `v<version>` exactly (for example, `v1.5.0`).

## Local release-verification parity

Run these commands locally to match the checks executed in `.github/workflows/release.yml` (requires Node `>=18.12.0` and npm `>=8.19.2`):

```bash
# 1. Verify version parity across all six metadata locations (and optional tag)
./create-zip.sh --verify-version
./create-zip.sh --verify-version --tag "v$(node -p 'require("./package.json").version')"

# 2. Install exact locked dependencies
npm ci

# 3. Check PHP syntax across all plugin PHP files
find aisle-album.php uninstall.php includes -name '*.php' -exec php -l {} +

# 4. Build blocks cleanly and package the deterministic zip + SHA-256 checksum
npm run build
./create-zip.sh

# 5. Verify the generated SHA-256 checksum
VERSION="$(node -p 'require("./package.json").version')"
sha256sum -c "aisle-album-${VERSION}.zip.sha256"
# On macOS (if sha256sum is unavailable):
# shasum -a 256 -c "aisle-album-${VERSION}.zip.sha256"
```

### Packaging guarantees

- `./create-zip.sh` cleans stale `blocks/*/build` directories before running `npm run build`, stages files inside a temporary `mktemp -d` directory with `trap` cleanup, strips `.DS_Store` files, and creates a deterministic `aisle-album-<version>.zip` alongside `aisle-album-<version>.zip.sha256`.
- Non-runtime `package.json` is omitted from the packaged zip, while `blocks/*/src` is preserved to honor the readable source disclosure in `readme.txt`.

## Release workflow

- **Dry run**: Trigger `.github/workflows/release.yml` via `workflow_dispatch` to run `build-and-verify` without publishing a GitHub Release.
- **Tag release**: Push a semantic version tag (`vX.Y.Z`) to run `build-and-verify`, generate a SLSA build provenance attestation via `actions/attest-build-provenance`, and publish a GitHub Release containing both `aisle-album-<version>.zip` and `aisle-album-<version>.zip.sha256`.
- Automated WordPress.org SVN deployment and automated version-bump commits are intentionally out of scope.
