# Changelog

Earlier versions are described in their GitHub releases:
https://github.com/se7enxweb/sevenx_valkey_cache/releases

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
