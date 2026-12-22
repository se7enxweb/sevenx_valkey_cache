<?php /* #?ini charset="utf-8"?

[ValkeyCacheSettings]
# Redis/Valkey connection settings. Defaults assume a local Valkey or Redis server.
# This file and the global override settings/override/valkeycache.ini.append.php are read, the override last.
# The INI cache and the clear script read only these two files (they run before any siteaccess is known); the block
# and view cache also honours siteaccess INI. Set Host, Port and Database in the global override, or the two
# caches may talk to different servers.
Host=127.0.0.1
Port=6379
Database=0
# 1.0.2.4: reads (blocks, view cache, INI) go to this server when set, a local replica of Host, and fall back to
# Host when it does not answer; writes, locks and clears always go to Host. Empty: everything goes to Host.
ReadHost=
ReadPort=6379
# Seconds to wait for a connection to Host (and ReadHost) to be made; a server that accepts no packets then costs
# a request at most this long, and the request carries on without the cache. A float; zero, negative or empty
# means the default.
ConnectTimeout=1.0
# Seconds to wait for a reply once connected (a stalled server). It applies to every reply, also to the SCAN calls of a
# clear, so a very large key space may need a higher value. A float; zero, negative or empty means the default.
ReadTimeout=2.0

# Prefix applied to every key written by this extension. Keep it unique per
# installation when several sites share a single Redis/Valkey instance.
KeyPrefix=sevenx_valkey_cache:

# Unique identifier for this installation. Set to "auto" to generate a hash
# of the database server, port, name, site name and installation root (not the
# host name: every web host and the CLI of one installation share the keys).
# Use a fixed string when you want several installations to share the same
# cache. Either way the key prefix of view caches and cache-blocks also carries
# the serializer (i: igbinary, p: PHP), so processes that serialize differently
# never read each other's entries; a clear removes the entries of both.
InstallationHash=auto

# Default TTL in seconds for cache entries when no expiry is specified ({valkey-block} without expiry, and the
# compiled and runtime paths alike).
DefaultTTL=3600

# TTL in seconds for generation locks. If a generating process crashes the lock
# will be released after this time.
LockTTL=30
# Lifetime in seconds of an entry of the cache cluster file handler
# (sevenxValkeyClusterFileHandler, 1.0.2.16), renewed on every write.
FileTTL=604800
# The hash of the cluster file handler's keys and of the expiry store
# (sevenxValkeyExpiryStorage), 1.0.2.18. Their caches and expiry timestamps belong
# to the whole installation, as its var directory does: every siteaccess, host and
# node must share them. auto: a fixed InstallationHash when one is set, else the
# hash of the database name and the var directory (InstallationHash=auto differs
# per siteaccess, document root and database host, so a publish in the
# administration would not reach the front siteaccesses). Set a fixed string when
# two installations with the same database name and var directory share one Valkey.
FileHandlerHash=auto

# How long, in milliseconds, a request waits for a cache entry that another request is generating before it
# generates the entry itself, and the pause between two looks. Keep the wait short: requests that wait on each other
# chain their waits, and a page with several locked entries must still finish well inside the web server's timeout
# (the old fixed wait of 10 s per entry made pages time out under load). LockWait=0 never waits.
LockWait=2000
LockRetryDelay=100

# Use Redis/Valkey persistent connections (pconnect). May reduce connect time
# but can cause issues if several databases share a php-fpm pool. Use with care.
Persistent=disabled

# Keep a request-scoped in-memory copy of retrieved cache entries. This avoids
# repeated Redis round-trips when the same key is requested more than once per
# page. Set to disabled only when debugging cache consistency.
# 1.0.2.13: the copy lives for one request only, also in a persistent worker (Velocity): it is emptied when a
# request starts and by every purge, so a purge in Valkey takes effect on the next request without a restart.
LocalCache=enabled
# 1.0.2.4: a block with node or subtree expiry prefetches the other entries of that node with one MGET only when
# the node has at most this many (an index lists every variant: per user, address and siteaccess). 0 never prefetches.
PrefetchMaxKeys=32

# Cache compiled eZINI arrays in Redis/Valkey instead of local PHP files.
# This removes per-request disk touches for var/cache/ini/ files and lets the web hosts of an installation
# share the compiled arrays. Disable this if you prefer the default filesystem cache or if Redis is not available.
IniCache=enabled
# 1.0.2.3: keep the compiled INI arrays in APCu as well, under the generation that a clear raises, so a request reads
# one key from Valkey (the generation) instead of one per INI file. Ignored where APCu is not usable.
IniLocalCache=enabled
# One copy of the compiled INI arrays for every web host of the installation instead of one per host name (with
# InstallationHash=auto). A compiled INI file is the same for every host of a siteaccess: its name already says which
# files and siteaccess it was built from.
IniSharedAcrossHosts=enabled
# 1.0.2.8: each compiled array is also keyed by the content of its settings files on this node (the files of that
# INI below settings/ and the settings/ folder of every extension), worked out once per INI generation. The nodes of a cluster share
# the arrays of the INIs they set alike and each keeps its own of an INI set differently there (a per-node override),
# so no node reads another node's per-node values. disabled: keyed by the file name alone, as before.
IniNodeFingerprint=enabled
# Seconds a compiled INI array is kept (they change only with the settings, and a clear raises the generation), and
# the largest random number of seconds added to each, so the arrays written together do not expire together.
IniTTL=21600
IniTTLJitter=3600

*/ ?>