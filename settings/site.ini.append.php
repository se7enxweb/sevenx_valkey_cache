<?php /* #?ini charset="utf-8"?

[TemplateSettings]
# Load template function / operator autoloads from this extension.
ExtensionAutoloadPath[]=sevenx_valkey_cache

[Event]
# 1.0.2.13: every request starts with an empty LocalCache (valkeycache.ini). A persistent worker (Velocity) keeps
# the cache object from one request to the next, and an entry it held in memory was served after a purge had
# removed it from Valkey. The cache also starts again by itself when it sees a new request; this makes it explicit.
Listeners[]=request/preinput@sevenxValkeyCacheBlock::startRequest

[Cache]
# Tells the kernel's eZCache to call sevenxValkeyCacheClearListener for every cache it clears (ezcache, Setup >
# Cache, exp:velocity deploy) and for the nodes of every content change, so the view caches and
# {valkey-block} entries kept in Valkey are cleared with the kernel's own. Needs Exponential 6.0.15 or later;
# an older kernel does not read this setting.
ClearListeners[]=sevenxValkeyCacheClearListener
# 1.0.2.10: the compiled INI arrays kept in Valkey are a cache item of their own, tagged ini, so
# ezcache.php --clear-tag=ini, --clear-id=valkey_ini, --clear-all and Setup > Cache clear them on every
# 6.0.15 kernel, including the stable one that has no eZCache::clearValkeyINICache(). On a kernel that has
# it, the kernel clears them with its ini and global_ini items and this one does nothing.
CacheItems[]=valkey_ini

[Cache_valkey_ini]
name=Valkey INI cache
id=valkey_ini
tags[]=ini
class=sevenxValkeyINICacheClearItem
purgeClass=sevenxValkeyINICacheClearItem

[ContentSettings]
# Enable the static cache handler so node/subtree changes can purge cached content. This is set for every
# siteaccess that loads the extension: a siteaccess that needs another static cache handler must override it.
StaticCache=enabled
StaticCacheHandler=sevenxValkeyCacheHandler

# Keep view caching enabled so the patched kernel/content/view.php uses the
# Valkey cache block for full view cache storage.
ViewCaching=enabled

# For public/anonymous sites the per-user role, limit and discount lists do not
# affect the rendered full view. Skipping them avoids several DB queries and
# cuts page generation time. If your site shows role-dependent content, remove
# these lines or adjust them per node. The patched kernel view keeps signed-in visitors out of the shared view
# cache (doc/kernel_content_view.patch); a kernel without that guard must not use these lines.
ViewCacheTweaks[]
ViewCacheTweaks[global]=ignore_userroles;ignore_userlimitedlist;ignore_discountlist

*/ ?>