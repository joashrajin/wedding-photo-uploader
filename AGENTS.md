# AGENTS.md

Instructions for contributors and coding agents working in this repository (**Aisle Album – Wedding Guest Photo Uploads**).

## Repository Overview

- **Main plugin bootstrap**: `aisle-album.php` (declares `Requires PHP: 7.4`, `Requires at least: 5.8`).
- **PHP runtime files**: `aisle-album.php`, `uninstall.php`, `includes/*.php`, and generated `blocks/*/build/index.asset.php`.
- **Gutenberg blocks**: `blocks/uploader/` and `blocks/gallery/`. Built outputs in `blocks/*/build/` are committed to Git and shipped directly in releases (`create-zip.sh`).
- **Node/npm engines**: `node >= 18.12.0` and `npm >= 8.19.2` (CI runs Node 22).

## Local CI Parity Checks

Run the exact checks executed by `.github/workflows/ci.yml` before committing or opening a pull request.

### 1. Node Build and Drift Check (`node-build`)

```bash
npm ci
npm run check-engines
npm run build
git diff --exit-code blocks/
```

- Whenever you modify files under `blocks/uploader/src/` or `blocks/gallery/src/`, run `npm run build` and commit the updated `blocks/*/build/` files so `git diff --exit-code blocks/` exits `0`.
- CI never auto-commits build outputs.

### 2. PHP Syntax Check (`php-syntax`)

Lint all tracked PHP files (excluding `node_modules`):

```bash
status=0
count=0
while IFS= read -r -d '' file; do
  count=$((count + 1))
  php -l "$file" || status=1
done < <(git ls-files -z -- '*.php' ':!node_modules/**')
[ "$count" -gt 0 ] || { echo "Error: no tracked PHP files found to lint." >&2; exit 1; }
exit "$status"
```

- CI runs this check in parallel across PHP `7.4`, `8.0`, `8.1`, `8.2`, and `8.3` (`fail-fast: false`).
- Keep all PHP code compatible with PHP 7.4+.

## Additional Package Scripts

`package.json` also defines lint and license scripts (`npm run lint:js`, `npm run lint:css`, `npm run lint:pkg-json`, `npm run lint:md:docs`, `npm run check-licenses`) intended to be wired as parallel CI jobs once existing linter issues are resolved.
