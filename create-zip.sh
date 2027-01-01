#!/bin/bash
#
# Builds the distributable plugin zip (the file you upload to WordPress) and
# its SHA-256 checksum.
#
# Enforces exact version parity across all six metadata locations before
# cleaning blocks/*/build, rebuilding blocks, staging in a temporary directory
# with trap cleanup, and producing a deterministic zip archive.
#
# Usage:
#   ./create-zip.sh [--verify-version] [--tag <vX.Y.Z>]

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${ROOT_DIR}"

PLUGIN_SLUG="aisle-album"
MAIN_FILE="aisle-album.php"

VERIFY_ONLY=0
EXPECTED_TAG=""

while [ "$#" -gt 0 ]; do
    case "$1" in
        --verify-version)
            VERIFY_ONLY=1
            shift
            ;;
        --tag)
            if [ "$#" -lt 2 ]; then
                echo "ERROR: --tag requires a value (e.g. --tag v1.5.0)" >&2
                exit 1
            fi
            EXPECTED_TAG="$2"
            shift 2
            ;;
        -h|--help)
            echo "Usage: $0 [--verify-version] [--tag <vX.Y.Z>]"
            exit 0
            ;;
        *)
            echo "ERROR: unknown argument: $1" >&2
            echo "Usage: $0 [--verify-version] [--tag <vX.Y.Z>]" >&2
            exit 1
            ;;
    esac
done

STAGE_ROOT=""
cleanup() {
    if [ -n "${STAGE_ROOT}" ] && [ -d "${STAGE_ROOT}" ]; then
        rm -rf "${STAGE_ROOT}"
    fi
}
trap cleanup EXIT INT TERM

read_json_version() {
    local file="$1"
    node -e '
const fs = require("fs");
const data = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));
if (typeof data.version === "string") {
  process.stdout.write(data.version.trim());
}
' "${file}"
}

# 1. Extract all six version locations.
HEADER_VERSION="$(
    grep -iE '^[[:space:]]*\*[[:space:]]*Version:' "${MAIN_FILE}" \
        | head -n 1 \
        | sed -E 's/.*[Vv][Ee][Rr][Ss][Ii][Oo][Nn]:[[:space:]]*//' \
        | tr -d '[:space:]' \
        || true
)"

CONST_VERSION="$(
    grep -E "define\([[:space:]]*['\"]AISLE_ALBUM_VERSION['\"][[:space:]]*," "${MAIN_FILE}" \
        | head -n 1 \
        | sed -E "s/.*define\([[:space:]]*['\"]AISLE_ALBUM_VERSION['\"][[:space:]]*,[[:space:]]*['\"]([^'\"]+)['\"].*/\1/" \
        | tr -d '[:space:]' \
        || true
)"

README_VERSION="$(
    grep -iE '^[[:space:]]*Stable tag:' readme.txt \
        | head -n 1 \
        | sed -E 's/.*[Ss]table [Tt]ag:[[:space:]]*//' \
        | tr -d '[:space:]' \
        || true
)"

PKG_VERSION="$(read_json_version package.json)"
UPLOADER_BLOCK_VERSION="$(read_json_version blocks/uploader/block.json)"
GALLERY_BLOCK_VERSION="$(read_json_version blocks/gallery/block.json)"

# 2. Validate exact version parity across all six locations.
if [ -z "${HEADER_VERSION}" ]; then
    echo "ERROR: could not read plugin header Version: from ${MAIN_FILE}" >&2
    exit 1
fi

VERSION="${HEADER_VERSION}"
PARITY_FAILED=0

check_version_match() {
    local label="$1"
    local actual="$2"
    if [ -z "${actual}" ]; then
        echo "ERROR: missing version in ${label} (expected ${VERSION})" >&2
        PARITY_FAILED=1
    elif [ "${actual}" != "${VERSION}" ]; then
        echo "ERROR: version mismatch in ${label}: found '${actual}', expected '${VERSION}' (from ${MAIN_FILE} header)" >&2
        PARITY_FAILED=1
    fi
}

check_version_match "${MAIN_FILE} (AISLE_ALBUM_VERSION)" "${CONST_VERSION}"
check_version_match "readme.txt (Stable tag)" "${README_VERSION}"
check_version_match "package.json (version)" "${PKG_VERSION}"
check_version_match "blocks/uploader/block.json (version)" "${UPLOADER_BLOCK_VERSION}"
check_version_match "blocks/gallery/block.json (version)" "${GALLERY_BLOCK_VERSION}"

if [ "${PARITY_FAILED}" -ne 0 ]; then
    echo "ERROR: all six version locations must match before packaging." >&2
    exit 1
fi

# 3. If a git tag was provided, verify it matches v<version> exactly.
if [ -n "${EXPECTED_TAG}" ]; then
    if [ "${EXPECTED_TAG}" != "v${VERSION}" ]; then
        echo "ERROR: tag '${EXPECTED_TAG}' does not match plugin version 'v${VERSION}'" >&2
        exit 1
    fi
fi

if [ "${VERIFY_ONLY}" -eq 1 ]; then
    echo "Version parity verified: ${VERSION}"
    exit 0
fi

ZIP_FILE="${PLUGIN_SLUG}-${VERSION}.zip"
CHECKSUM_FILE="${ZIP_FILE}.sha256"

echo "Building ${ZIP_FILE} ..."

# Remove only the release files we are about to rebuild.
rm -f "${ZIP_FILE}" "${CHECKSUM_FILE}"

# Clean stale block build outputs before rebuilding.
for block_dir in blocks/*/; do
    if [ -d "${block_dir}build" ]; then
        rm -rf "${block_dir}build"
    fi
done

# Build the block bundles (blocks/*/build).
npm run build

# Stage the plugin inside a temporary directory with WordPress's expected layout.
# Omit non-runtime package.json while retaining blocks/*/src per readme.txt.
STAGE_ROOT="$(mktemp -d)"
STAGE_DIR="${STAGE_ROOT}/${PLUGIN_SLUG}"
mkdir -p "${STAGE_DIR}"

cp -R assets blocks includes uninstall.php "${MAIN_FILE}" \
    readme.txt LICENSE README.md CHANGELOG.md "${STAGE_DIR}/"

# Strip any macOS metadata files from the staged tree.
find "${STAGE_DIR}" -name '.DS_Store' -delete

# Normalize timestamps bottom-up for deterministic zip output.
if [ -n "${SOURCE_DATE_EPOCH:-}" ]; then
    ARCHIVE_EPOCH="${SOURCE_DATE_EPOCH}"
elif git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    ARCHIVE_EPOCH="$(git log -1 --format=%ct)"
else
    ARCHIVE_EPOCH="1577836800"
fi

node -e '
const fs = require("fs");
const path = require("path");
const root = process.argv[1];
const epoch = Number(process.argv[2]);

function normalize(dir) {
  const entries = fs.readdirSync(dir, { withFileTypes: true });
  for (const entry of entries) {
    const fullPath = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      normalize(fullPath);
    } else {
      fs.utimesSync(fullPath, epoch, epoch);
    }
  }
  fs.utimesSync(dir, epoch, epoch);
}

normalize(root);
' "${STAGE_DIR}" "${ARCHIVE_EPOCH}"

# Zip entries in deterministic lexicographical order without extra file attributes.
(
    cd "${STAGE_ROOT}"
    find "${PLUGIN_SLUG}" -print | LC_ALL=C sort | zip -q -X -@ "${ROOT_DIR}/${ZIP_FILE}"
)

# Generate and verify the SHA-256 checksum alongside the zip archive.
if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "${ZIP_FILE}" > "${CHECKSUM_FILE}"
    sha256sum -c "${CHECKSUM_FILE}"
elif command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "${ZIP_FILE}" > "${CHECKSUM_FILE}"
    shasum -a 256 -c "${CHECKSUM_FILE}"
else
    echo "ERROR: neither sha256sum nor shasum is installed" >&2
    exit 1
fi

echo "Created ${ZIP_FILE} and ${CHECKSUM_FILE}"
