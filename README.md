# sevenx_valkey_cache

A Redis/Valkey backed cache handler for Exponential 6.0.15 or later.

It replaces disk file storage for:

* `{valkey-block ...}` template blocks
* content `content/view` full view cache
* compiled `eZINI` cache files

Cache entries are stored in Redis/Valkey with TTL based expiry, generation locks
and reverse node / subtree indexes so that publishing content selectively
purges the affected cache entries.

## License

This program is free software; you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation; either version 2 of the License, or (at your option) any later
version.

See the `LICENSE` file or <http://www.gnu.org/licenses/> for the full license
text.

## Author

Developed and maintained by **7x** — https://se7enx.com

## Requirements

* Exponential 6.0.15 or later
* The PHP redis extension (`ext-redis`, required by `composer.json`); igbinary is optional and makes the
  stored values smaller. phpredis 6 or later and a Redis 7.0 / Valkey server are needed for the `EXPIRE ... NX/GT`
  that keeps the node and subtree indexes alive; with an older phpredis or server the extension falls back to a
  small Lua script for the same effect.
* A running Redis or Valkey server reachable from the web server. Authentication, TLS and Redis Cluster are not
  supported by this version.

### Kernel integration

Exponential 6.0.15 is expected to ship the kernel hooks this extension needs:

* `kernel/content/view.php` calls `sevenxValkeyCacheBlock` for the content view
  cache.
* `lib/ezutils/classes/ezini.php` calls `sevenxValkeyINICache` from
  `loadCache()`, `saveCache()` and `resetCache()` for compiled INI arrays.

If the kernel does not yet contain these calls, the same hooks can be applied
as a manual patch (`doc/kernel_content_view.patch` for the content view; see the note at its top).

Two settings of the extension's `settings/site.ini.append.php` apply to every siteaccess that loads it, and the
extension relies on both:

* `ContentSettings` `StaticCacheHandler=sevenxValkeyCacheHandler` is set globally. A siteaccess that needs another
  static cache handler must override it, or content changes there will not purge the Valkey entries by node.
* `ContentSettings` `ViewCacheTweaks[global]=ignore_userroles;...` is set without any check of the kernel. It keeps
  the user's roles out of the view cache key, which is only safe with a kernel that keeps signed-in visitors out of
  the shared view cache (the guard in `doc/kernel_content_view.patch`, in the Exponential 6.0.15 line).
  On a kernel without that guard remove the `ViewCacheTweaks` lines.

The current rollout (which kernels are already patched) is
tracked in `/root/bin/doc/SEVENX_VALKEY_CACHE_ROLLOUT.md`.

## Installation

### Manual install

1. Copy or checkout the extension into `extension/sevenx_valkey_cache`.

2. Make the extension active in `settings/override/site.ini.append.php`:

```ini
[ExtensionSettings]
ActiveExtensions[]=sevenx_valkey_cache
```

3. Regenerate autoloads:

```bash
php bin/php/ezpgenerateautoloads.php
```

4. (Optional) Clear caches:

```bash
php bin/php/ezcache.php --clear-all --allow-root-user
```

### Composer install

```bash
composer require se7enxweb/sevenx_valkey_cache
```

Then activate the extension and regenerate autoloads as described above.

## Configuration

Configure the Redis/Valkey connection in `settings/override/valkeycache.ini.append.php`. The extension reads its
own `settings/valkeycache.ini.append.php` and then this global override (the override wins) directly from disk, because
the INI cache and the clear script run before any siteaccess is known, so **they read only these two global
files and ignore siteaccess-specific values of `[ValkeyCacheSettings]`**. The block and view cache also honours
the siteaccess INI. Set `Host`, `Port` and `Database` in the global override, or the two caches may talk to
different servers. The shipped
`DefaultTTL` is 3600 seconds.

```ini
[ValkeyCacheSettings]
Host=127.0.0.1
Port=6379
Database=0
KeyPrefix=sevenx_valkey_cache:

# Unique identifier for this installation. Set to "auto" to derive a hash from
# the database name and site name, or use a fixed string when sharing a cache
# between servers.
InstallationHash=auto

DefaultTTL=3600
LockTTL=30

# Persistent connections may reduce connect time but should be used with care
# when several databases share a php-fpm pool.
Persistent=disabled

# Request-scoped in-memory cache. Keeps a per-request copy of retrieved entries
# to avoid repeated Redis round-trips for the same key on the same page.
LocalCache=enabled

# Cache compiled eZINI arrays in Redis/Valkey instead of local PHP files.
# Requires Exponential 6.0.15 or later.
IniCache=enabled
```

## Content view cache

In Exponential 6.0.15 `kernel/content/view.php` uses `sevenxValkeyCacheBlock`
for the content view cache backend. This stores full view results in
Redis/Valkey instead of disk and dramatically reduces render time for cached
nodes.

## Compiled INI cache

Exponential 6.0.15 adds `eZINI` hooks that let the extension store compiled INI
arrays in Redis/Valkey through `sevenxValkeyINICache`. This removes the
per-request `var/cache/ini/*.php` disk touches and makes INI caches
cluster-safe.

To enable it, set `IniCache=enabled` in `valkeycache.ini` (shown in the
configuration example above).

Since 1.0.2.3 a request makes one round trip for its settings, whatever the
number of INI files it reads:

* Every compiled array is its own key, named by a generation number of the
  installation. A request reads the generation once (one `GET`), then each
  array from APCu (`IniLocalCache=enabled`), and from Valkey only when APCu
  does not have it yet. Clearing the INI caches, or deleting one, raises the
  generation, so every node and every PHP process drops its copies at once.
* Every array expires after `IniTTL` seconds plus a random part of up to
  `IniTTLJitter`, so arrays written together never all expire in the same
  second.
* The installation hash of the INI cache (`InstallationHash=auto`) takes the database server, port and name from
  `[DatabaseSettings]` in the global `settings/override/site.ini.append.php` only, as the INI cache runs before
  any siteaccess is known. A database set only in a siteaccess file is not part of the hash.
* `IniSharedAcrossHosts=enabled` keeps one copy for all web hosts of the
  installation, instead of one per host name. A compiled INI file is the same
  for every host of a siteaccess.
* `IniNodeFingerprint=enabled` (the default since 1.0.2.8) also keys each
  compiled array by the content of that INI's settings files on the node that
  reads it. Nodes that share one Valkey but set an INI differently (a per-node
  override, such as a Katalyst transport) each keep their own copy of that INI
  and still share every other one. Before, whichever node compiled an INI last
  decided its values for all nodes. The fingerprints are worked out once per
  INI generation (a walk of `settings/` and `extension/*/settings/`, about
  70 ms) and kept in APCu.

Since 1.0.2.10 the INI arrays in Valkey are a kernel cache item of their own,
"Valkey INI cache" (`valkey_ini`, tag `ini`, `[Cache_valkey_ini]` in the
extension's `site.ini.append.php`). `ezcache.php --clear-tag=ini`,
`--clear-id=valkey_ini`, `--clear-all` and Setup > Cache raise the generation
on every 6.0.15 kernel, also the stable one that clears only the INI caches on
disk. `--clear-id=ini` alone reaches only the kernel's own item on such a
kernel (the command takes the first item of an id), so use
`--clear-id=ini,valkey_ini` or `--clear-tag=ini` there. A kernel that has
`eZCache::clearValkeyINICache()` clears Valkey itself with its `ini` and
`global_ini` items, and the extension's item then does nothing, so a clear
never raises the generation more often than before. Web workers that keep
settings in memory (Velocity) still need a restart to read changed settings,
as with any INI change.

Since 1.0.2.10 the generation is stored as a plain string, without the
connection's serializer, and the arrays written through igbinary have keys of
their own. A PHP with igbinary and one without it (a command line PHP and the
web PHP of one installation) now read the same generation: before, a clear
from a PHP with igbinary left a value the others could not read, so they kept
no compiled INI array at all, and their own clears never reached the first.
Values written by earlier versions are still read.

Since 1.0.2.5 the generation is a random token, not a counter: a flush that
deleted the counter made it start again at 0 and meet the arrays of before the
last clear. The hashes written by versions before 1.0.2.3 are never read. A clear
raises the generation and deletes the old hash of its own host; the arrays of
earlier generations are not deleted, they expire after `IniTTL` seconds. The
clear script deletes the old hash of the host it runs on as well.

## Reads from a local replica (1.0.2.4)

With `ReadHost` and `ReadPort` set, every read (cache-blocks, the view cache,
the compiled INI arrays) goes to that server, a replica of `Host` on the same
machine, and falls back to `Host` when it does not answer. Writes, locks and
clears always go to `Host`. Connecting to the replica waits at most `ConnectTimeout` (1.0 second by default). A replica may lag a few milliseconds behind; a read
that misses an entry written a moment ago renders it again, as any miss does.

A cache-block with node or subtree expiry prefetches the other entries of that
node with one `MGET` only while the node has at most `PrefetchMaxKeys` entries
(32). The index of a node lists every variant of its blocks (per user, address
and siteaccess); an `MGET` of thousands of keys blocked Valkey to serve one.

## The in-memory copy lives for one request (1.0.2.13)

`LocalCache=enabled` keeps the entries a request has read in memory, so a page
that shows the same block twice reads it from Valkey once. That copy belongs to
the request that read it and to no other:

* the kernel's `request/preinput` event empties it when a request starts
  (`settings/site.ini.append.php` `[Event]`,
  `sevenxValkeyCacheBlock::startRequest()`), and does nothing in a request that
  has not used the cache yet;
* the cache object also empties it by itself whenever it sees a request it has
  not served (the process id and `$_SERVER['REQUEST_TIME_FLOAT']`), which covers
  entry points that do not pass through `index.php` and the copy of the
  warm-up's object a Velocity worker starts from;
* `purgeByNode()`, `purgeBySubTree()`, `flush()` and `clearBlocks()` empty it
  as well, including entries a node index no longer lists.

Before 1.0.2.13 a persistent worker (Velocity, `ForkPerRequest=disabled`) kept
the object, and its in-memory entries, from one request to the next. A purge
removed an entry from Valkey, but a worker that held it in memory went on
serving it until it was restarted. Under PHP-FPM, where every request starts a
fresh object, nothing changes.

A prefetch (`PrefetchMaxKeys`) no longer keeps a key that has expired as an
empty entry: the read that follows goes to Valkey and takes the generation lock
like any miss.

## Usage

### `{valkey-block}` template function

Use `{valkey-block}` anywhere you would use the built-in `{cache-block}` but want
the rendered output stored in Redis/Valkey.

```eztemplate
{valkey-block expiry=3600 subtree_expiry=$node.node_id keys=array( 'my-block', $node.node_id )}
    ... expensive template logic ...
{/valkey-block}
```

Parameters:

* `expiry` — TTL in seconds (default: `DefaultTTL` of `valkeycache.ini`, 3600).
* `subtree_expiry` — Node id to use as a subtree dependency. When any node under
  this subtree changes, the block is purged.
* `node_expiry` — Node id to use as a node dependency. When the node changes,
  the block is purged.
* `keys` — Additional cache key components (array or scalar).
* `lock` — Use generation locks to avoid cache stampedes (default `true`).
* `ignore_content_expiry` — If `true`, ignore the global `template-block-cache`
  and `global-template-block-cache` expiry timestamps.

### Manual cache management

The `sevenxValkeyCacheBlock` singleton can be used directly in custom code:

```php
$cache = sevenxValkeyCacheBlock::instance();
$cache->put( 'my-key', $content, 3600 );
$content = $cache->get( 'my-key' );
$cache->purge( 'my-key' );
$cache->flush();
```

### Clear script

`bin/php/ezvalkeycacheclear.php` clears the kernel's caches, flushes this
extension's keys in Valkey and regenerates the extension autoloads. It works
while the extension is disabled, for example after removing an extension.

```bash
php extension/sevenx_valkey_cache/bin/php/ezvalkeycacheclear.php --dry-run
php extension/sevenx_valkey_cache/bin/php/ezvalkeycacheclear.php
```

* Only the keys of this installation are flushed: the view caches and
  cache-blocks of every siteaccess in `AvailableSiteAccessList[]` and
  `RelatedSiteAccessList[]`, and the compiled INI arrays. Other installations
  that use the same server and `KeyPrefix` keep their entries. `--dry-run`
  names every key pattern it would flush.
* `--all-installations` flushes every key under `KeyPrefix`, also those of
  every other installation on the server, as earlier versions did. The
  script warns when it is given.
* The autoload map leaves out only extensions that are active nowhere: an
  extension in `ActiveExtensions[]` or in any siteaccess's
  `ActiveAccessExtensions[]` stays in it. When a siteaccess's settings cannot
  be read, nothing is left out.
* `--skip-ezcache`, `--skip-valkey` and `--skip-autoload` skip a step.

### Static cache handler

`sevenxValkeyCacheHandler` is registered as `ContentSettings.StaticCacheHandler`.
It is invoked when content changes and purges the Redis/Valkey view cache and
block cache entries that are indexed by the affected node ids and their
ancestors.

### Cleared with the kernel's caches (1.0.2.6)

From 1.0.2.6 the kernel's own cache clearing reaches the caches this extension
keeps in Valkey. The extension registers `sevenxValkeyCacheClearListener` in its
`settings/site.ini.append.php`:

```ini
[Cache]
ClearListeners[]=sevenxValkeyCacheClearListener
```

The kernel's `eZCache` calls it after every cache item it clears or purges, so
the same thing happens from `bin/php/ezcache.php` (`--clear-id`, `--clear-tag`,
`--clear-all`, `--purge`), from Setup > Cache in the administration interface
and from the cache steps of `exp:velocity deploy` (the compiled INI arrays are
cleared by the kernel itself with its `ini` and `global_ini` caches, since
eZINI reads them by this extension's class name):

| Kernel cache cleared        | Cleared in Valkey |
|-----------------------------|-------------------|
| `content`, `template-block` | the content view caches and `{valkey-block}` entries, with their node and subtree indexes; the INI arrays stay |

`eZContentCacheManager` calls it for the nodes of every content change
(publish, move, hide ...) whatever `StaticCacheHandler` the site uses: the view
caches and node-expiry entries of those nodes go through the node index, and
the subtree-expiry entries of the nodes and their path up to the root through
the subtree index. A site with `sevenxValkeyCacheHandler` as its static cache
handler is cleared by that handler and not a second time. The root node (id 1) is
never purged by subtree, as in the core subtree cache; an entry that expires with node 1 is purged
by its TTL, by a clear, or by `purgeBySubTree( 1 )` called directly.

Only the keys of this installation (its `KeyPrefix` and `InstallationHash`) are
touched. Without the PHP redis extension, or with Valkey not answering, nothing
is cleared in Valkey and the kernel's clear goes on with a warning. The listener
needs a kernel with `expCacheClearListener` (Exponential 6.0.15 after
2026-11-27); an older kernel does not read the setting, and the extension
works with it as before (its static cache handler, cache-blocks and INI cache
are unchanged).

Also in 1.0.2.6: the INI cache class loads without the PHP redis extension.
Before, eZINI's first use of it stopped with "Class Redis not found" where the
extension was missing; it now reports itself disabled and the INI files are
read as usual.

In 1.0.2.7 a clear covers every siteaccess of the installation. With
`InstallationHash=auto` each siteaccess with a site name of its own has a key
prefix of its own, and a clear (ezcache.php `--clear-id=content`, Setup > Cache)
or a publish used to reach only the siteaccess it ran in. The clear, the flush
and the purge by node and subtree now cover the prefixes of every siteaccess of
`AvailableSiteAccessList[]` and `RelatedSiteAccessList[]` that uses the same
Valkey server and database. A siteaccess without an installation hash is never
cleared from another one. The prefixes themselves are unchanged.

Since then, only siteaccesses that read the same content database (site.ini
`[DatabaseSettings]` implementation, server, port and database) are included:
a node id of another database is another node. A publish in the administration
therefore purges the changed nodes from the views of every front siteaccess of
the site at once, and nothing else. The template-block expiry and the kernel's
HTTP cache purges are global already (one expiry file, one shared purge state),
so they had no such gap.

In 1.0.2.9 the kernel view patch (`doc/kernel_content_view.patch`) keeps
signed-in visitors out of the shared view cache. The cache key leaves out the
user's roles (ViewCacheTweaks `ignore_userroles`), so a page rendered for an
editor, with its edit and remove buttons, could be served to anonymous
visitors; signed-in visitors now neither read nor write it and render live. A
view whose template sets `cache_ttl=0` (the view result's `no_cache` flag) is
never stored, and the generation lock it took is released so waiting requests
render it themselves. A positive `cache_ttl` is used as the lifetime instead of
the fixed 3600 seconds. Kernels already patched need the new patch applied;
The Exponential 6.0.15 kernel line carries the same logic in
`kernel/private/classes/views/content/view.php`.

## All caches in Valkey: serverless and multi-node (1.0.2.16)

With Exponential 6.0.15 and sevenx_valkey 1.0.7 every cache can live in Valkey, while stored files (images, uploads)
stay on the file storage (the DFS cluster, on S3 too). Instances then need no shared or writable cache directory:

```ini
# settings/override/file.ini.append.php
[ClusteringSettings]
FileHandler=expDispatchClusterFileHandler
[DispatchClusteringSettings]
CacheHandler=sevenxValkeyClusterFileHandler
StorageHandler=eZDFSFileHandler

# settings/override/site.ini.append.php
[FileSettings]
ExpiryStorage=sevenxValkeyExpiryStorage
```

The connection comes from `valkey.ini [ValkeySettings]` (sevenx_valkey: `Host` or `Mode=cluster` with `Seeds[]`,
`TLS`, `Username`, `PasswordEnvVar`). Check it with `php extension/sevenx_valkey_cache/bin/php/ezvalkeycachecheck.php`
and set the server's eviction policy to `volatile-lru`. Then clear all caches. Rollback: restore the previous
`FileHandler`, empty `ExpiryStorage`, clear all caches.

- Entries live `FileTTL` seconds (default 7 days); clearing all caches raises a generation number at once.
- One namespace per installation (1.0.2.18): the entries and the expiry timestamps are keyed by `FileHandlerHash`
  (auto: a fixed `InstallationHash`, else the database name and the var directory), so every siteaccess, host and
  node reads and invalidates the same entries. Before, `InstallationHash=auto` gave each siteaccess with a site name
  of its own a namespace of its own, and a publish in the administration did not expire the front's caches.
- An instance that needs a file (compiled templates, user and class caches) gets a local copy below its var
  directory, refreshed when the entry changes.
- While one instance regenerates an expired entry, the others serve the expired one.
- Valkey down: caches are kept on local files of each instance and the error is logged once per request.

## Cluster mode (1.0.2.17)

ElastiCache Serverless for Valkey, Memorystore and self-run Valkey or Redis clusters:

```ini
# settings/override/valkey.ini.append.php
[ValkeySettings]
Mode=cluster
Seeds[]
Seeds[]=my-cache.serverless.euc1.cache.amazonaws.com:6379
TLS=enabled
Username=exponential
PasswordEnvVar=VALKEY_PASSWORD
```

- The block cache keeps every key of one installation under one hash tag, so its multi-key commands stay in one slot.
  One installation's block cache therefore lives on one shard; the cache cluster file handler
  (`sevenxValkeyClusterFileHandler`) spreads its entries over all of them.
- The INI cache reads its connection from `EXP_INI__valkey__ValkeySettings__...` environment variables (sevenx_valkey
  1.0.8), because it runs while settings are being loaded.
- `ezvalkeycacheclear.php` and `--purge-old` scan every primary.

## Upgrading to 1.0.2.15

* Code update only: no setting, key or index format changes, the cache stays warm. On Exponential Velocity restart the
  workers so they load the changed classes.
* With a kernel that asks the static cache handler `needsCacheURLs()` (Exponential 6.0.15 from 2026-12-15 on), a
  publish no longer works out the URL alias of every node it clears; with an older kernel nothing changes there.

## Upgrading to 1.0.2.14

* **The cache starts cold once.** The key prefix of view caches and cache-blocks now carries the installation hash and
  the serializer marker, and the node and subtree indexes are sorted sets under new keys (`zidx:`); the compiled
  keys of the `{valkey-block}` template function change with it. Entries written by the previous version are not read
  any more and are not removed by a clear: they expire by their TTL. Nor are the `idx:` sets of the previous version
  read, so a publish does not purge entries written before the upgrade; they are gone with the cold start.
* A staging and a production installation that use the same installation root share the INI generation
  (the generation key is named after the root folder). Clearing the INI cache on one raises it for both.
* The index entries of a node are pruned on every write, with a grace of 5 seconds past their expiry. An index
  lists every variant (per user, address and siteaccess) of the blocks of a node, so the index of a busy node
  holds as many members as it has live entries; a node with more than `PrefetchMaxKeys` entries is not prefetched.
* The INI cache and the clear script read the connection settings from the extension's file and the global
  override only (see "Configuration"); the block and view cache also honours siteaccess INI. Move `Host`, `Port` and
  `Database` set in a siteaccess `valkeycache.ini.append.php` to the global override, so both caches use one server.
* `ReadTimeout` (2.0 seconds) now applies to every reply, `ConnectTimeout` (1.0 second) to the replica too.
* `ext-redis` is a hard requirement in `composer.json`; `minimum-stability` is no longer set.

## Known limits

* **Purge failure.** A purge takes the index of the node first (`RENAME`) and then deletes its members. If it fails
  after taking the index (the server stops answering), the entries it listed stay until their TTL; a second purge
  does not see them.
* **Stale write.** A request that read old data before a purge may write it back after the purge. There is no
  per-node version in the key.
* **Locks.** A generation lock stays until `LockTTL` if the shutdown function does not run (a killed process). A
  long-running worker (FrankenPHP, RoadRunner, Swoole) releases the locks of its last request only when it
  starts the next one (`forRequest()`). A purge deletes only the locks its own request holds, never those of
  other requests. Without `$_SERVER['REQUEST_TIME_FLOAT']` the per-request state is not reset.
* **Timeouts.** A failing server costs a request at most `ConnectTimeout` or `ReadTimeout`, and the request then
  runs without the cache. `ReadTimeout` also applies to the `SCAN` replies of a clear.
* **SCAN, clusters.** Clears by key prefix (`flush()`, `clearBlocks()`, the clear script) walk the whole key space with
  `SCAN`, which costs time on a large server, and they do not support Redis Cluster. Purges by node and subtree use
  the indexes and do not scan.
* **Prefetch.** A block with node or subtree expiry makes one round trip for the index and one for its entries;
  blocks without an index are read one by one.
* **Global expiry.** `global-template-block-cache` and direct calls to `expireAllViewCache()` are not translated
  into purges of the entries kept in Valkey: those entries live until their TTL ends, unless the kernel's own
  cache clear (and with it the clear listener) runs.
* **Replica lag.** See "Reads from a local replica".

## Security

With the PHP serializer (no igbinary) a stored value is read with `unserialize()`. Anyone who can write to the
Valkey server can therefore make the web servers instantiate objects of their choosing. Treat write access to the
server as code execution on the web servers: bind it to a private interface or a Unix socket, restrict it
with a firewall, and do not share it with untrusted tenants. Authentication, TLS and Redis Cluster are out of
scope of this version, so network isolation is the protection.

## Implementation notes

The extension deliberately follows the architecture of the `mugo_memcache`
proof-of-concept: a lightweight cache block class, a static cache handler for
selective purging, a template function for block caching, a `kernel/content/view.php`
content view cache integration, and a `sevenxValkeyINICache` backend for compiled
INI caches. The storage backend has been changed from Memcache to Redis/Valkey,
with added support for TTL based expiry, atomic generation locks, and
node/subtree reverse indexes without requiring a relational database.

## Current rollout

As of 2026-07-20, `sevenx_valkey_cache` is installed and active on the following
Exponential/eZ Publish docroots:

- `alpha.se7enx.com` — `/var/www/vhosts/alpha.se7enx.com/doc/alpha.se7enx.com`
- `edit.alpha.se7enx.com` — `/var/www/vhosts/alpha.se7enx.com/doc/edit.alpha.se7enx.com`

All other `*.se7enx.com`, `*.ezpublish.se7enx.com`, `*.exponential.earth` and
related eZ installations do not yet have the extension or the required kernel
hooks. The full rollout status (including kernel patch state per docroot) is
tracked in `/root/bin/doc/SEVENX_VALKEY_CACHE_ROLLOUT.md`.

**Official status:** Officially Supported for Exponential 6.
