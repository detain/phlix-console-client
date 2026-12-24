#!/usr/bin/env bash
#
# Build script for phlix PHAR distribution.
#
# Usage: ./scripts/build-phar.sh
#
# Requires:
#   - PHP >= 8.3 with ext-gd, ext-phar, ext-zlib
#   - composer — the PHAR compiles from a staged, dev-free vendor tree
#     (see VENDOR PURITY below), which only composer can produce.
#   - box (https://box-project.github.io/box4/) — resolved from PATH (the CI
#     build leg installs it as a setup-php tool), or downloaded by this script
#     from a version-tagged, SHA256-pinned release asset [review
#     phlix-console-once-051]. The former vendored humbug/box dev dependency
#     was retired: box 4.7.x unconditionally replaces symfony/polyfill-php80,
#     which collides with the root polyfill dedupe claim in composer.json —
#     two replacers of one virtual package cannot coexist in a locked graph,
#     so the dependency made every dev-inclusive composer install fail.
#     This script never mutates the tracked composer.json/composer.lock.
#
# The PHAR will be built at build/phlix.phar
#
# VENDOR PURITY [review phlix-console-once-050, step S-console-once-41]: box
# compiles every vendor *.php it can see, and the historical shape ran the
# compile against the PROJECT vendor tree — the box ladder itself made that
# tree dev-ful (humbug/box was THEN a declared require-dev dependency, so
# `composer install` pulled phpunit/phpstan/squizlabs in beside it). Box has
# since been retired from require-dev (see the header: its replace of
# symfony/polyfill-php80 collides with the root dedupe claim) and the binary
# now resolves from PATH or the pinned, digest-verified 4.7.1 download — but
# the dev tooling still rides in beside a plain `composer install`, and the
# documented one-command local build silently shipped test and tooling code
# inside the distributed PHAR while CI (`composer install --no-dev` + bare
# `box compile`) shipped a pure one. The fix is structural: both compiles now run in build/phar-staging,
# a copy of the box.json compile inputs whose vendor tier is freshly installed
# with `composer install --no-dev` (mirroring the CI posture). An enumerated
# dev-detector gate then re-checks the staged tree against the require-dev
# names in composer.json and refuses to compile if ANY of them made it in —
# belt over braces: if --no-dev ever misbehaves, the build halts loud instead
# of distributing dev code. The gate runs before the first compile, so the
# reproducibility rebuild is covered by the same tree it gates.
#
# PHAR CONTENTS CONSTRAINT [review phlix-console-once-056; license arm added
# by review phlix-console-once-032, step S-cononce-029]: the vendor finder in
# box.json ships *.php plus license texts (a second vendor arm matching
# LICENSE*, COPYING* and NOTICE*), and a depth-0 project-root finder adds the
# repo's own LICENSE — open-source redistribution must carry its
# attributions. Beyond those inert texts, runtime data files are still NOT
# shipped: a dependency that reads non-PHP data at runtime (schema .json, .pem
# roots, ...) would silently 404 inside the PHAR. That remains a deliberate
# purity trade-off, not an oversight: measured at review time the build was
# clean at 1957 entries with zero vendor data files needed (the 7 locale
# catalogs ride the resources/*.php finder). Widening the license arm to the
# 2491-entry build (48 license texts) re-measured the census on 2026-12-24. If
# a future dependency does need its data files shipped, widen the box.json
# vendor finder deliberately, rebuild, re-measure the entry census, and rotate
# the BuildPharScriptGuardTest vendor-finder pin together with this note — the
# guard test reddens on finder/doc drift so the constraint cannot rot silently.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
BUILD_DIR="$PROJECT_DIR/build"
PHAR_PATH="$BUILD_DIR/phlix.phar"
BOX_JSON="$PROJECT_DIR/box.json"
STAGING_DIR="$BUILD_DIR/phar-staging"

# Fallback box binary [review phlix-console-once-051]: the last arm of the box
# ladder used to fetch `releases/latest` — a moving artifact with no checksum —
# while every other resolution path was pinned (composer.lock on the
# dev-dependency arm). Supply-chain asymmetry closed by pinning BOTH the
# release version and the sha256 of the downloaded binary: the artifact must
# hash to BOX_PHAR_SHA256 before it is ever executed, and a mismatch is a hard
# stop naming the rotation ritual (re-derive the digest from a release you
# have inspected, advance BOX_PHAR_URL + BOX_PHAR_SHA256 together with the
# BuildPharScriptGuardTest constraint pin in one deliberate commit).
BOX_PHAR_URL="https://github.com/box-project/box/releases/download/4.7.1/box.phar"
BOX_PHAR_SHA256="aedabb38bad96a90868603f118956c3faa662b545c06be66df1b145aba703c0a"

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

# Portable sha256 helper (GNU coreutils or the BSD shasum). Shared by the
# box.phar digest gate and the reproducibility gate below.
phar_sha() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | cut -d' ' -f1
	else
		shasum -a 256 "$1" | cut -d' ' -f1
	fi
}

# Ensure build directory exists
mkdir -p "$BUILD_DIR"

# Resolve box without touching tracked composer files (review console minors
# M-CONSOLE-24/28: this used to run `composer require --dev humbug/box`
# mid-build, dirtying composer.json + composer.lock for anyone who ran it).
# The ladder only ever supplies the box BINARY now — it no longer determines
# what ships inside the PHAR, because the compile runs against the staged
# --no-dev tree (see VENDOR PURITY in the header).
#
# The composer arm is retired (CI sweep 2026-12-08): humbug/box 4.7.x
# unconditionally replaces symfony/polyfill-php80, the same virtual the root
# polyfill dedupe claim in composer.json replaces, and two replacers of one
# virtual cannot coexist in a locked graph — keeping box declared made every
# dev-inclusive composer install fail. CI (build.yml) and this script both
# resolve box from PATH or from the pinned, digest-verified download below.
BOX_BIN=""
if command -v box &>/dev/null; then
	BOX_BIN="box"
else
	echo ""
	echo "box not found. Downloading box (version-tagged, digest-verified) from $BOX_PHAR_URL ..."
	BOX_BIN="/tmp/box.phar"
	curl -fsSL "$BOX_PHAR_URL" -o "$BOX_BIN" || {
		echo "ERROR: Could not obtain box. Please install it manually:"
		echo "  put box on PATH (https://box-project.github.io/box4/)"
		echo "  or download the pinned release: $BOX_PHAR_URL"
		exit 1
	}
	BOX_ACTUAL_SHA=$(phar_sha "$BOX_BIN")
	if [ "$BOX_ACTUAL_SHA" != "$BOX_PHAR_SHA256" ]; then
		echo "ERROR: box.phar digest mismatch — refusing to execute an unpinned binary."
		echo "  pinned: $BOX_PHAR_SHA256"
		echo "  actual: $BOX_ACTUAL_SHA"
		echo "  url:    $BOX_PHAR_URL"
		echo "If box published a release you want, re-derive the digest from the"
		echo "inspected artifact and rotate BOX_PHAR_URL + BOX_PHAR_SHA256 together"
		echo "with the BuildPharScriptGuardTest version pin. The pinned download is"
		echo "the supported fallback (CI resolves box as a setup-php tool on PATH)."
		rm -f "$BOX_BIN"
		exit 1
	fi
	echo "box.phar digest verified: $BOX_ACTUAL_SHA"
	chmod +x "$BOX_BIN"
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

if ! command -v composer >/dev/null 2>&1; then
	echo "ERROR: composer is required — the PHAR compiles from a staged 'composer install --no-dev' tree."
	exit 1
fi

# Box probes for composer itself when a compile starts, and its executable
# finder prefers a composer.phar sitting next to the real composer binary.
# A stale composer.phar left on the host (a common leftover from old
# self-updates) crashes that probe and kills the build. The composer we just
# used to stage the tree is the only correct answer for the probe, so pass it
# to both compiles explicitly via --composer-bin.
COMPOSER_BIN="$(command -v composer)"

# Enumerated dev-detector gate [review phlix-console-once-050]: read the
# require-dev names from composer.json (DERIVED, never a restated list) and
# refuse the build if the compile tree's vendor census contains ANY of them.
# The exit(2) arm makes an unparseable census a hard failure too — a silent
# vacuous pass is exactly the rot this gate exists to prevent.
assert_vendor_purity() {
	local purity_tree="$1"
	local purity_offenders
	if ! purity_offenders=$(php -r '
		$tree = $argv[1];
		$manifest = json_decode((string) file_get_contents($tree . "/composer.json"), true);
		$installed = json_decode((string) file_get_contents($tree . "/vendor/composer/installed.json"), true);
		if (!is_array($manifest) || !is_array($installed) || !isset($manifest["require-dev"])) {
			exit(2);
		}
		$present = [];
		foreach (($installed["packages"] ?? $installed) as $package) {
			if (isset($package["name"])) {
				$present[strtolower($package["name"])] = true;
			}
		}
		foreach (array_keys((array) $manifest["require-dev"]) as $devPackage) {
			if (isset($present[strtolower($devPackage)])) {
				echo $devPackage, "\n";
			}
		}
	' "$purity_tree"); then
		echo "ERROR: vendor purity assertion could not run (composer metadata unreadable in $purity_tree)."
		exit 1
	fi
	if [ -n "$purity_offenders" ]; then
		echo "ERROR: vendor purity assertion FAILED — the compile tree still carries dev packages:"
		while IFS= read -r purity_offender; do
			echo "  - $purity_offender"
		done <<<"$purity_offenders"
		echo "box would ship their PHP code inside the distributed PHAR [review phlix-console-once-050]."
		exit 1
	fi
	echo "Vendor purity: OK ($purity_tree is dev-free; enumerated require-dev census finds zero offenders)"
}

# Stage the pure compile tree [review phlix-console-once-050]: copy exactly the
# inputs box.json references (composer manifest + lock, box.json, bin/, src/,
# resources/) and rebuild the vendor tier dev-free. The vendor tree is
# deliberately NOT copied — copying it is precisely how dev code used to ride
# into the PHAR. Staging lives under the repository, so box's git metadata
# resolution (the @git_commit@ stamp in bin/phlix) still walks up to the
# project .git exactly as a project-root compile would.
echo ""
echo "Staging pure compile tree (composer install --no-dev)..."
rm -rf "$STAGING_DIR"
mkdir -p "$STAGING_DIR"
cd "$PROJECT_DIR"
cp composer.json composer.lock box.json "$STAGING_DIR/"
cp -R bin src resources "$STAGING_DIR/"
cd "$STAGING_DIR"
composer install --no-dev --no-interaction --prefer-dist 2>&1

assert_vendor_purity "$STAGING_DIR"

# Build the PHAR
echo ""
echo "Building PHAR..."
# No --no-progress: humbug/box ^4 has no such option (it is a box 3 relic and
# made this script die with "The --no-progress option does not exist" on the
# formerly vendored box). CI invokes the same bare `box compile` against its
# own --no-dev tree.
"$BOX_BIN" compile --composer-bin "$COMPOSER_BIN" 2>&1 || {
	echo "ERROR: PHAR build failed"
	exit 1
}

# box.json's output is relative to the compile working directory, so the fresh
# phar lands inside the staging tree; publish it to the documented location.
STAGED_PHAR="$STAGING_DIR/build/phlix.phar"
if [ ! -f "$STAGED_PHAR" ]; then
	echo "ERROR: staged PHAR not found at $STAGED_PHAR after build"
	exit 1
fi
cp "$STAGED_PHAR" "$PHAR_PATH"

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

SHA_FIRST=$(phar_sha "$PHAR_PATH")
rm -f "$STAGED_PHAR"
"$BOX_BIN" compile --composer-bin "$COMPOSER_BIN" 2>&1 || {
	echo "ERROR: second PHAR build failed"
	exit 1
}
if [ ! -f "$STAGED_PHAR" ]; then
	echo "ERROR: staged PHAR not found at $STAGED_PHAR after rebuild"
	exit 1
fi
cp "$STAGED_PHAR" "$PHAR_PATH"
SHA_SECOND=$(phar_sha "$PHAR_PATH")
echo "build #1 sha256: $SHA_FIRST"
echo "build #2 sha256: $SHA_SECOND"
if [ "$SHA_FIRST" != "$SHA_SECOND" ]; then
	echo "ERROR: phar build is not reproducible — consecutive builds disagree"
	exit 1
fi
echo "Reproducible: $SHA_SECOND"

echo ""
echo "Build successful: $PHAR_PATH (dev-free staged vendor, both compiles gated)"
