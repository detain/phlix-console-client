# Contributing to phlix-console-client

This file is a pointer, not a second manual. Everything load-bearing already
lives in `docs/`; the job here is to get you to the right page in one click.

## Start here

1. **[docs/dev/client-console.md](docs/dev/client-console.md)** — the developer
   guide: the architecture overview, the directory structure, the key classes,
   the recipes for [adding a screen](docs/dev/client-console.md#how-to-add-a-new-screen)
   and [adding an API endpoint](docs/dev/client-console.md#adding-a-new-api-endpoint),
   the testing strategy and the coding standards.
2. **[docs/clients/console.md](docs/clients/console.md)** — the user manual:
   what the shipped client does, key for key and screen by screen. A change
   that moves behaviour moves this page too.
3. **[docs/steps/ci-baseline-C9.md](docs/steps/ci-baseline-C9.md)** — the CI
   gates, each command cited to the workflow file and line that runs it.

## The gates

Run them locally before you push; CI runs the same set.

```sh
composer test                                        # phpunit over tests/
composer phpstan                                     # src/ at level 9
vendor/bin/phpstan analyse -c phpstan-tests.neon     # tests/ analysed separately
composer cs                                          # phpcs PSR-12 over src/ + tests/
composer i18n:check                                  # hardcoded strings + catalogs
```

`composer cs:fix` autofixes the sniffer. Neither PHPStan config carries a
baseline file or `ignoreErrors`, so a new type error is a new failure — not a
suppression to add.

## Repo rules (`.claude/rules/`)

`.claude/rules/` holds the per-surface laws kept for this client. Most rule
files name the paths they guard in their frontmatter, so read the rule that
covers the directory you are about to edit before you edit it;
`msg-property-names.md` is the exception — read it before touching any `Msg`
class.

| Rule | What it pins |
| --- | --- |
| [api-dto-coercion](.claude/rules/api-dto-coercion.md) | `src/Api/Dto` factories normalise raw API arrays through the `Coerce` helpers |
| [msg-property-names](.claude/rules/msg-property-names.md) | one word per concept across the `Msg` namespaces (`$marker`, `$mediaId`) |
| [poster-placement-modes](.claude/rules/poster-placement-modes.md) | inline vs overlay poster hand-off and the `ImageLayer` digest dedupe |
| [poster-url-resolution](.claude/rules/poster-url-resolution.md) | relative poster/artwork URLs are resolved before a screen loads them |
| [server-route-manifest-gate](.claude/rules/server-route-manifest-gate.md) | every wire URL against the vendored server route manifest, plus how to re-vendor it |
| [syncplay-group-routes](.claude/rules/syncplay-group-routes.md) | the SyncPlay HTTP route contract (groups, not rooms) and the DTOs and guard tests that carry it |

## Docs are pinned

Claims made about the code in the README and the docs are re-derived from the
tree by the tests under `tests/Docs/` — a table that no longer matches the
source fails CI. When you change a surface a doc describes, change the doc in
the same commit and let those tests tell you the wording went stale.

## Commits and issues

- Work lands on `master` as one logical change per commit, subject
  `<type>: <summary>` with `type` from `fix` / `feat` / `refactor` / `test` /
  `docs` / `chore`.
- Bugs and ideas go to
  [the issue tracker](https://github.com/detain/phlix-console-client/issues).
- The client is MIT-licensed; see [LICENSE](LICENSE).
