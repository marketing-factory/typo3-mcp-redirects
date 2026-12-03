# mcp_redirects: project notes for agents

TYPO3 extension `mfd/typo3-mcp-redirects`: MCP tools (`RedirectList/Create/Update/Delete/Test`) for `sys_redirect`, on top of
`hn/typo3-mcp-server`. Extracted from the T3CRR website (`packages/mcp_redirects`).

## Compatibility (keep it)

- PHP 8.2+, TYPO3 13.4 and 14.3. No typed class constants, no `#[\Override]` on properties, no `new X()->y()`.
- Rector is set to PHP 8.2 / TYPO3 13 floors. `DateTimeAspectInsteadOfGlobalsExecTimeRector` is skipped on purpose: it breaks
  `$GLOBALS['SIM_ACCESS_TIME'] ??= time()`. Check every Rector rewrite against 8.2 and 13 before keeping it.
- Writes via the tools hit `sys_redirect` live (not workspace-capable); keep that documented in the README.

## Commands

- `composer install`, then `composer qa` = php lint + php-cs-fixer (dry run) + Rector (dry run) + PHPStan (level 8).
  Fix with `composer cgl` and `composer rector`.
- Tests: `Build/test.sh <13|14> [lowest]` builds a scratch TYPO3 install outside the repo (needs composer and PHP on the host).
  `DB=mysql` switches the database, `KEEP=1` keeps the install.
- `Build/Scripts/runTests.sh` runs the same in the TYPO3 core-testing docker images (`-h` for options), e.g.
  `-s test -t 13 -l`, `-s phpstan`, `-s cgl -n`, `-p 8.5`.

## CI

`.github/workflows/ci.yml`: `qa` job (PHP 8.2) and `test` matrix (TYPO3 13/14 x highest/lowest x PHP 8.2/8.5). Unverified until
the first run on GitHub; the core-testing image tags in `runTests.sh` (`1.8`) are copied from typo3-dark-site, not pulled here.

## Git

Atomic commits, one topic each, message style `[TASK] ...` / `[BUGFIX] ...`, GPG-signed.
