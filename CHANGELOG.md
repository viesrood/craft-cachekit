# Changelog

## 1.3.0 - 2026-11-26

- The cache no longer goes cold. "Verversen" in the utility and
  `cachekit/cache/refresh` and `warm` re-render pages in place: the current
  version keeps being served until the new one is written. Rule patterns hit
  by a save are refreshed in place as well (new setting `refreshInPlace`,
  on by default); only the saved element's own page is removed right away.
- New "Alles opnieuw opbouwen" button and `cachekit/cache/refresh-all`
  command. "Alles legen" still empties everything, but now schedules a
  rebuild of what was cached plus every live entry.
- Craft's "Clear caches" utility and `clear-caches/all` rebuild the CacheKit
  cache instead of emptying it, so a deploy script no longer leaves the site
  cold.
- Warming is split into jobs of `warmBatchSize` URIs (default 25) with a TTR
  that fits the batch. One job with hundreds of URIs used to exceed the
  queue's TTR and restart forever.
- Warm jobs are also scheduled after every queue job, so saves inside a
  long-running `queue/listen` worker (Feed Me, resaving) get warmed too.
- New setting `elementRules`: refresh rules for global sets, category groups
  and asset volumes, e.g. "any global set saved → refresh `*`".
- New setting `maxAgeRules` (minutes per URI pattern) and the cron command
  `cachekit/cache/refresh-expired`, which refreshes pages past their maximum
  age and entries that went live or expired on their own (postDate,
  expiryDate) since the previous run.
- Cache files are stored under the decoded URI. Apache matches the decoded
  path, so pages with non-ASCII characters or spaces in their URI never got a
  hit before. Files under the old encoded names are cleaned up on clear.
- Pages that contain a filled-in CSRF field (plain `csrfInput()`, Formie) are
  not cached and a warning is logged, instead of handing every visitor the
  first visitor's token.
- A cached page that now returns a 404, a redirect or a non-cacheable
  response is removed, so a refresh can no longer leave a stale copy behind.
  A 5xx keeps the previous version.
- Exact URIs are deleted directly instead of scanning the whole cache folder.

## 1.2.0 - 2026-11-19

- New setting `excludedSites`: site handles CacheKit leaves alone entirely (no
  caching, warming or refreshing, and not in the emergency snapshot). Meant
  for a site that runs next to the public one without being public itself.
  Without it every login redirect of such a site counted as a failed snapshot
  page, and the nightly build tripped the failure limit.

## 1.1.1 - 2026-10-23

- The snapshot path error names the web root it checked against and points to
  `CRAFT_WEB_ROOT`, which the console needs on hosts that do not set it.

## 1.1.0 - 2026-10-23

- Emergency mode: `cachekit/snapshot/build` writes a complete static copy of
  the site (entries, extra URIs, sitemaps, the 404 page) and swaps it in
  atomically, and `cachekit/snapshot/server-config` generates the Apache rules
  that serve it without PHP while a flag file exists.
- `craft.cachekit.isSnapshot()` for templates, and the CSRF hydrator skips the
  token request on snapshot pages.
- `cachekit/cache/diagnose` and the utility show the snapshot's age and whether
  emergency mode is active; the utility can queue a new build.

## 1.0.0 - 2026-07-30

- First release. Static page caching for Craft CMS 5: pages are written to disk
  as HTML so Apache or Nginx can serve them without booting Craft.
- Explicit section and URI rules decide what gets cached and what gets
  invalidated on an entry save, so there is no database index of template
  queries to keep in sync.
- Cache utility in the control panel and a console controller
  (`cachekit/cache/clear`, `refresh`, `warm`, `diagnose`) that both take exact
  URIs and wildcards.
- Queue-driven warming after a save, so a cleared page is rebuilt before the
  first visitor arrives.
- `craft.cachekit.csrfInput()` and `craft.cachekit.csrfMeta()` with a
  JavaScript hydrator, so forms keep working on a statically cached page.
