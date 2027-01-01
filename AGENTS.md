# AGENTS.md

Guidelines and local verification commands for contributors and coding agents working on **Aisle Album** (`joashrajin/wedding-photo-uploader`).

## Setup

Install both Node and Composer dependencies before making changes:

```bash
npm install
composer install
```

`npm install` runs `"prepare": "husky"` automatically, which configures Git hooks in `.husky/`.

## Local Verification Commands

Run these checks before opening a pull request or pushing changes:

### PHP (PHPCS / WordPress Coding Standards)

```bash
composer run lint:php
composer run format:php
```

- Configuration: `phpcs.xml.dist` (enforces `WordPress-Extra` and excludes `blocks/*/build/*`, `vendor/*`, and `node_modules/*`).
- Do not weaken or disable `WordPress-Extra` sniffs.

### CSS / SCSS, Markdown, `package.json`, and Formatting

```bash
npm run lint:css
npm run lint:md:docs
npm run lint:pkg-json
npm run format:check
npm run format
```

- `.stylelintignore` excludes `blocks/*/build/**`, `vendor/**`, `node_modules/**`, and vendored `assets/css/simple-lightbox.min.css`.
- `.prettierignore` excludes `blocks/*/build/**`, `vendor/**`, `node_modules/**`, `package-lock.json`, and vendored `assets/js/simple-lightbox.min.js`.
- Note: `npm run lint:js` and `npm run check-licenses` are currently affected by an existing `package.json` `overrides` issue tracked separately.

### Block Builds and Packaging

```bash
npm run build
./create-zip.sh
```

- `blocks/*/build/` outputs are committed as part of the shipped plugin.
- `create-zip.sh` uses an explicit runtime allowlist so dev tooling (`vendor/`, `.husky/`, `composer.json`, `phpcs.xml.dist`, `AGENTS.md`, etc.) is never shipped in the release zip.

## Pre-Commit Hook

`.husky/pre-commit` runs `npx lint-staged` in strict mode on staged files:

- `*.php`: runs `vendor/bin/phpcs` (fails fast with `composer install` instructions if `vendor/bin/phpcs` is missing).
- `*.{css,scss}`: runs `npx wp-scripts lint-style`.
- `*.{js,json}`: runs `npx prettier --check` using `@wordpress/prettier-config`.
- `*.md`: runs `npx wp-scripts lint-md-docs`.
- `package.json`: runs `npx wp-scripts lint-pkg-json`.

Never bypass pre-commit hooks (`--no-verify`) to hide lint or formatting failures.
