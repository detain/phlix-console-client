#!/usr/bin/env bash
#
# check-i18n-hardcoded.sh
#
# CI check that fails if a hardcoded user-facing string is added to the
# guarded i18n surface: every non-admin src/Screen/*.php plus the two
# hand-converted src/Ui files (FilterBar, KeyReference). The scope is pinned
# by tests/Docs/I18nGuardScopeTest.php — new screens are born inside the
# guard. Admin screens and the rest of src/Ui are tracked separately in
# docs/i18n.md; their conversion waves own them.
#
# The check itself is token-based (see scripts/check-i18n-hardcoded.php): it
# inspects real PHP string literals via token_get_all() instead of regex over
# raw text — both quote forms and interpolated double-quoted fragments — so
# it cannot mistake the code between two quotes for a string, and prose that
# moved into a "double-quoted" literal no longer slips through.
#
# Deliberately-displayed literals ride an explicit ratchet in the guard with
# a per-row reason; the guard fails loudly on ratchet entries that stop
# matching any live literal, so the ledger cannot rot.
#
# Usage: ./scripts/check-i18n-hardcoded.sh
#
# Exits 0 if the scope is clean (new flags zero, stale keeps zero),
# exits 1 otherwise.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR/.."

echo "Checking for hardcoded user-facing strings in converted i18n files..."

exec php scripts/check-i18n-hardcoded.php
