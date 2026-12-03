# mfd/typo3-mcp-redirects

MCP tools for TYPO3 redirects (`sys_redirect`), for [hn/typo3-mcp-server](https://github.com/hauptsacheNet/typo3-mcp-server).
The server's own `WriteTable` cannot touch redirects (the table is not workspace-capable); this extension adds
dedicated tools instead.

Requires TYPO3 13.4 or 14.3, PHP 8.2+, `hn/typo3-mcp-server` ^0.7 and the core extension `redirects`.
Install with Composer; the tools register themselves (tag `mcp.tool`), no configuration needed.

> **Redirects are not workspace-capable, so every write is live immediately.** There is no "publish" step.
> Delete is a soft delete (restore it in the recycler).

## Tools

| Tool | What it does |
|---|---|
| `RedirectList` | List redirects, sorted by host and path, with hit count and last hit. Filters `host`, `path`, `target` (substring), `statuscode`, `disabled`; paging with `limit` (default 50, max 200) and `offset`. Returns `total` and `items`. |
| `RedirectCreate` | Create redirects (`redirects: [...]`). |
| `RedirectUpdate` | Change redirects by `uid`; only the given properties change. |
| `RedirectDelete` | Delete redirects by `uids`. |
| `RedirectTest` | For a URL: which redirect matches (the real matching, incl. regular expressions, query parameters, start/end time) and the chain behind it (up to 10 hops) with loop detection. Changes nothing. |

Redirect properties: `source_host` (default `*`), `source_path`, `target`, `target_statuscode` (301 default, 302, 303, 307, 308),
`is_regexp`, `keep_query_parameters`, `respect_query_parameters`, `force_https`, `protected`, `disabled`, `description`.

`target` is `t3://page?uid=24` (optionally `#c453`), `t3://file?uid=5`, an absolute http(s) URL or a path starting with `/`.
Page and file uids must exist.

## Rules

- **All or nothing**: a batch is validated first. If any item is invalid, nothing is written and every problem is reported.
- **Duplicates** (same host and path) are rejected; use `RedirectUpdate`.
- **Loops** (including a redirect to itself) are rejected. **Chains** (A → B → C) are allowed and reported as warnings.
  Loop and chain detection follow plain (non-regexp, enabled) redirects, and resolve page targets by their slug
  (site base paths and languages are not considered).
- QR codes and short URLs (other `redirect_type`s in `sys_redirect`) are neither listed nor changed.
- Hit counters, integrity status and creation type are read-only. Redirects created here count as manually created.

## Permissions

Tools run as the MCP backend user and write through the DataHandler, so the usual rules apply. A non-admin user needs
select/modify permission for the table `sys_redirect` ("Redirects") and the workspace permission "Live"; the redirects
extension's own checks for source hosts and targets apply too.

## Tests

```
composer install   # in this directory
Build/test.sh 13   # or 14: runs unit and functional tests against that TYPO3 version
```

In a project that has the package installed, the tests also run with the project's PHPUnit configuration
(`Tests/Unit`, `Tests/Functional`).
