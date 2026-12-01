#!/usr/bin/env bash
#
# Build script for phlix PHAR distribution.
#
# Usage: ./scripts/build-phar.sh
#
# Requires:
#   - PHP >= 8.3 with ext-gd, ext-phar, ext-zlib
#   - box (https://box-project.github.io/box4/) — resolved from PATH, from the
#     declared humbug/box dev dependency via `composer install`, or downloaded
#     by this script. It never mutates the tracked composer.json/composer.lock.
#
# The PHAR will be built at build/phlix.phar
#
# PHAR CONTENTS CONSTRAINT [review phlix-console-once-056]: the vendor finder
# in box.json ships *.php only. A dependency that reads non-PHP data files at
# runtime (schema .json, .pem roots, ...) would silently 404 inside the PHAR.
# That is a deliberate purity trade-off, not an oversight: measured at review
# time the build was clean at 1957 entries with zero vendor data files needed
# (the 7 locale catalogs ride the resources/*.php finder). If a future
# dependency does need its data files shipped, widen the box.json vendor
# finder deliberately, rebuild, re-measure the entry census, and rotate the
# BuildPharScriptGuardTest vendor-finder pin together with this note — the
# guard test reddens on finder/doc drift so the constraint cannot rot silently.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
BUILD_DIR="$PROJECT_DIR/build"
PHAR_PATH="$BUILD_DIR/phlix.phar"
BOX_JSON="$PROJECT_DIR/box.json"

echo "=== Phlix PHAR Build Script ==="
echo ""

# Check PHP version
PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION . "." . PHP_RELEASE_VERSION;')
echo "PHP version: $PHP_VERSION"

# Check required extensions. The probe is CASE-INSENSITIVE [stable-PHAR]:
# php -m lists builtins in engine display case ("Phar", not "phar"), so the
# old case-sensitive grep failed on its own required extension and the script
# died before box ever ran. -i matches extension_loaded() semantics.
for ext in gd phar zlib; do
	if ! php -m | grep -qi "^${ext}$"; then
		echo "ERROR: Required PHP extension '$ext' is not loaded."
		exit 1
	fi
done
echo "Required extensions: OK (gd, phar, zlib)"

# Ensure build directory exists
mkdir -p "$BUILD_DIR"

# Resolve box without touching tracked composer files (review console minors
# M-CONSOLE-24/28: this used to run `composer require --dev humbug/box`
# mid-build, dirtying composer.json + composer.lock for anyone who ran it).
BOX_BIN=""
if command -v box &>/dev/null; then
	BOX_BIN="box"
elif [ -f "$PROJECT_DIR/vendor/bin/box" ]; then
	BOX_BIN="$PROJECT_DIR/vendor/bin/box"
else
	echo ""
	echo "box not found. Installing declared dev dependencies via composer install..."
	cd "$PROJECT_DIR"
	composer install --no-interaction 2>&1 || echo "composer install failed; falling back to box.phar download."
	cd - >/dev/null
	if [ -f "$PROJECT_DIR/vendor/bin/box" ]; then
		BOX_BIN="$PROJECT_DIR/vendor/bin/box"
	else
		echo "Downloading latest box release as a fallback..."
		BOX_BIN="/tmp/box.phar"
		curl -fsSL https://github.com/box-project/box/releases/latest/download/box.phar \
			-o "$BOX_BIN" 2>/dev/null || {
			echo "ERROR: Could not obtain box. Please install it manually:"
			echo "  composer install   # box is a declared dev dependency"
			echo "  or download from: https://box-project.github.io/box4/"
			exit 1
		}
		chmod +x "$BOX_BIN"
	fi
fi

echo "Using box: $BOX_BIN"
BOX_VERSION=$("$BOX_BIN" --version 2>/dev/null || echo "unknown")
echo "box version: $BOX_VERSION"

# Check box.json exists
if [ ! -f "$BOX_JSON" ]; then
	echo "ERROR: box.json not found at $BOX_JSON"
	echo "Please create box.json with PHAR configuration"
	exit 1
fi

# Build the PHAR
echo ""
echo "Building PHAR..."
cd "$PROJECT_DIR"
# No --no-progress: humbug/box ^4 has no such option (it is a box 3 relic and
# made this script die with "The --no-progress option does not exist" on the
# declared dev dependency). CI invokes the same bare `box compile`.
"$BOX_BIN" compile 2>&1 || {
	echo "ERROR: PHAR build failed"
	exit 1
}

# Verify the PHAR was created
if [ ! -f "$PHAR_PATH" ]; then
	echo "ERROR: PHAR not found at $PHAR_PATH after build"
	exit 1
fi

PHAR_SIZE=$(stat -c%s "$PHAR_PATH" 2>/dev/null || stat -f%z "$PHAR_PATH" 2>/dev/null)
echo ""
echo "=== Build Complete ==="
echo "PHAR: $PHAR_PATH"
echo "Size: $PHAR_SIZE bytes"

# Verify PHAR can run --version
echo ""
echo "Verifying PHAR..."
if php "$PHAR_PATH" --version; then
	echo "PHAR verification: OK"
else
	echo "ERROR: PHAR --version failed"
	exit 1
fi

# Assert reproducible build [stable-PHAR]: the phar must be a pure function of
# the tree. Compile a second time and require the same sha256. Box's random
# stub alias used to break exactly this (fixed by the pinned "alias" key in
# box.json). Fail loud — a drifted rebuild is a supply-chain defect.
echo ""
echo "Asserting reproducible build (second compile, sha256 equality)..."
phar_sha() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | cut -d' ' -f1
	else
		shasum -a 256 "$1" | cut -d' ' -f1
	fi
}

SHA_FIRST=$(phar_sha "$PHAR_PATH")
rm -f "$PHAR_PATH"
"$BOX_BIN" compile 2>&1 || {
	echo "ERROR: second PHAR build failed"
	exit 1
}
SHA_SECOND=$(phar_sha "$PHAR_PATH")
echo "build #1 sha256: $SHA_FIRST"
echo "build #2 sha256: $SHA_SECOND"
if [ "$SHA_FIRST" != "$SHA_SECOND" ]; then
	echo "ERROR: phar build is not reproducible — consecutive builds disagree"
	exit 1
fi
echo "Reproducible: $SHA_SECOND"

echo ""
echo "Build successful: $PHAR_PATH"
