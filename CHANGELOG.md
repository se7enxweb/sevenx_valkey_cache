# Changelog

Earlier versions are described in their GitHub releases:
https://github.com/se7enxweb/sevenx_valkey_cache/releases

## Unreleased

- Added: `sevenxValkeyClusterFileHandler::disconnect()` closes the connection before a process forks
  (`eZClusterFileHandler::preFork()`), so that no two processes share it.

## 1.0.2.19 (2026-12-23)

- Updated: `{valkey-block}` and the cluster file handler ask the kernel's cache guard before they store
  (`expCacheStoreGuard::allowStore()`, Exponential 6.0.15, site.ini `[DegradedRenderSettings]`). A block rendered
  while the database failed the request may miss parts (a fetch that failed returns an empty list); it is shown once
  and no longer kept in Valkey for its whole lifetime. The generation lock of a refused block is released at once.
  `sevenxValkeyClusterFileHandler::storeCache()` no longer pushes the local file to Valkey when the kernel refused
  the store. On a kernel without the guard nothing changes.

## 1.0.2.18 (2026-12-22)

- Fixed: the cluster file handler (sevenxValkeyClusterFileHandler) and the expiry store (sevenxValkeyExpiryStorage)
  keep one namespace per installation. With `InstallationHash=auto` the hash took the site name, the installation
  root and the database host, so each siteaccess with a site name of its own (and each document root, and each node
  reaching the database by another address) had caches and expiry timestamps of its own: a publish or cache clear in
  the administration did not expire the cache-blocks and view caches of the front siteaccesses. The new setting
  `FileHandlerHash` (default auto: a fixed `InstallationHash` when set, else the hash of the database name and the var
  directory) names it. The block cache, the view cache and the INI cache keep their prefixes.

## 1.0.2.17 (2026-12-16)

- Added: cluster mode for the block cache and the INI cache (Valkey or Redis Cluster, ElastiCache Serverless). With
  valkey.ini [ValkeySettings] Mode=cluster the block cache connects through sevenx_valkey's connection layer and keeps
  every key of an installation under one hash tag (`{<KeyPrefix>:<installation hash>}:...`), so its multi-key commands
  (lock and entry, the index RENAME on purge, batched UNLINK, the scripts) stay in one slot; batches go as MULTI
  transactions instead of pipelines, which RedisCluster has not; clears scan every primary. The INI cache connects from
  `EXP_INI__valkey__ValkeySettings__...` environment variables (needs sevenx_valkey 1.0.8); its commands touch one key
  each. Trade-off: in cluster mode one installation's block cache lives on one shard.
- Added: `ezvalkeycacheclear.php --purge-old` removes the entries of earlier generations of the cache cluster file
  handler at once (on every primary in cluster mode); `--dry-run` counts them.
- Updated: with the connection layer configured (Host, Seeds or Mode) the block cache and its read replica connect
  through it (TLS, ACL user, password from the environment); without it they connect as before.
- Fixed: the INI cache never reads valkey.ini through eZINI while settings are being loaded (that recursed).

Tested against a three-node Valkey 8 cluster with an ACL user: the block cache integration test (9 of 10; the Lua
fallback stand-in runs on one server only), the cluster file handler (10/10) and the cluster mode test (2/2).
Redmine #16915.

## 1.0.2.16 (2026-12-16)

- Added: `sevenxValkeyClusterFileHandler`, a cluster file handler for cache paths: every cache the kernel writes below
  its cache directory is kept in Valkey, shared by every server or function instance, as the `CacheHandler` of the
  kernel's `expDispatchClusterFileHandler` (Exponential 6.0.15). Entries are hashes with data, mtime, size and
  datatype and a lifetime (`FileTTL`, 7 days); callers that include or read a file get a local copy that follows the
  entry; a node's view cache clear and a wildcard in the last segment delete exactly their entries through directory
  indexes; clearing all caches raises a generation number instead of scanning keys; while one instance regenerates an
  expired entry the others serve the expired one; locks are `SET NX PX` with a token. Without Valkey it works on the
  local files.
- Added: `sevenxValkeyExpiryStorage` for `site.ini [FileSettings] ExpiryStorage`: the expiry timestamps in one hash
  per site, raised atomically and never lowered, outside the cache generation.
- Added: `bin/php/ezvalkeycachecheck.php`: writes, reads and deletes a test entry, reports version, mode, memory and
  eviction policy, and warns about `allkeys-*` and `noeviction` (use `volatile-lru`).
- Updated: requires `se7enxweb/sevenx_valkey` ~1.0.7, whose `sevenxValkeyConnection` (TLS, ACL user, password from the
  environment, cluster mode) opens the connections of the new classes.

Redmine #16915.

## 1.0.2.15 (2026-12-15)

- Fixed: A content change purged its subtree and node indexes one by one, three round trips per index and siteaccess;
  a forum post clears some hundred nodes and their paths, and over a remote Valkey its publish waited more than two
  minutes. `sevenxValkeyCacheBlock::purgeIndexList()` purges them all in three pipelined round trips (take every index
  with `RENAME`, read the taken ones, unlink their members and them); `generateNodeListCache()` uses it. A missing
  index is nothing to purge; any other refused take (a read-only replica) is a failure, logged with every subtree and
  node that was not purged.
- Added: `sevenxValkeyCacheHandler::needsCacheURLs()` answers false: the handler stores no page by URL, so a kernel
  that asks (Exponential 6.0.15 from 2026-12-15 on) skips the URL alias lookup of every node it clears.

- Fixed: A request that cannot read its installation's INI generation (a timeout under load, a value it cannot
  decode) works with a generation of its own ("x..."). It still wrote every INI array it compiled to Valkey and APCu
  under that generation, with `IniTTL`, although no other request ever reads it: a full set of about 50 arrays, up to
  200 KB each, per request. On 2026-12-12 one installation wrote 190 000 such keys (10 GB) in 90 minutes and filled
  the shared cache, which then evicted everything else. Nothing is read or written under such a generation any more;
  `save()` answers false, so eZINI keeps its own cache file for the next request.

## 1.0.2.14 (2026-12-09)

Code review of the whole extension by ekked (pull request #1), merged with 1.0.2.13. The cache starts cold once
after the upgrade: see "Upgrading to 1.0.2.14" in the README.

- Fixed: The node and subtree indexes live as long as their longest entry. `put()` sent `EXPIRE` on the index with
  the TTL of every entry it stored, so a short-lived cache-block cut the index of a node to its own life, and a
  purge of the node afterwards missed every older variant (a blog listing had 14 entries, its index listed 1). The
  indexes are sorted sets (`zidx:node:`, `zidx:subtree:`) scored by the moment each entry expires; their TTL is only
  ever raised, with `EXPIRE ... NX` and `EXPIRE ... GT` on Valkey/Redis 7 and phpredis 6, else with a Lua script.
  Expired members are pruned on every write.
- Fixed: A purge takes the index with `RENAME` before deleting its members, so an entry indexed meanwhile is not lost.
- Fixed: Generation locks carry a token and are released only by their holder (compare-and-delete); locks a request
  still holds are released at shutdown and at the start of the next request of a persistent worker.
- Fixed: Every server call is guarded: a failing server switches the cache off for the rest of the request and is
  logged, a failed pipeline counts as a failure, and the next request tries again.
- Fixed: A change purges the subtree entries of every ancestor of the changed node.
- Fixed: The installation hash (`InstallationHash=auto`) is derived from the database server, port, name, the site
  name and the installation root, and the key prefix carries the serializer marker.
- Fixed: The INI cache and the clear script read the global `settings/override/valkeycache.ini.append.php`; the clear
  script is limited to its own installation.
- Fixed: The per-request reset of 1.0.2.13 and the one of the review are one: `forRequest()` (process id and
  `REQUEST_TIME_FLOAT`) also runs from `get()`, `put()`, `purgeByKey()` and the prefetches.
- Added: `ConnectTimeout` and `ReadTimeout` settings.
- Added: An in-memory connection fake and DB-less tests of behaviour, failures, locks, sorted indexes, purges, the
  clear and the settings file; integration tests against a real Valkey and a CI job that runs them.

## 1.0.2.13 (2026-12-09)

- Fixed: The in-memory LocalCache lives for one request only. A persistent worker (Velocity) kept the cache object
  from one request to the next, and an entry it held in memory was served after a purge had removed it from Valkey,
  until the worker was restarted (a blog page stayed empty after the fix that refilled it). The copy is now emptied
  when a request starts (the kernel's `request/preinput` event, `sevenxValkeyCacheBlock::startRequest()`) and
  whenever the object sees a request it has not served (process id and `REQUEST_TIME_FLOAT`).
- Fixed: `purgeByNode()` and `purgeBySubTree()` empty the local copy too, including entries the node index no longer
  lists, and the node's prefetch is done again on the next read.
- Fixed: A prefetch keeps no expired key as an empty entry; the next read goes to Valkey and takes the lock.
- Added: `settings/site.ini.append.php` `[Event] Listeners[]=request/preinput@sevenxValkeyCacheBlock::startRequest`.
- Added: DB-less tests: two requests share no local entries, a purge clears them
  (`tests/sevenxValkeyCacheBlockLocalCacheTest.php`).
