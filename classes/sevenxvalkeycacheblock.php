<?php
//
// Sevenx Valkey Cache extension for Exponential / eZ Publish Legacy
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
//
// This program is free software; you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation; either version 2 of the License, or
// (at your option) any later version.
//

/*!
  \class sevenxValkeyCacheBlock sevenxvalkeycacheblock.php
  \brief Redis/Valkey backed cache block storage.

  Replaces file based storage for selected cache blocks and content view caches
  by storing the rendered data in Redis/Valkey. It supports TTL based expiry,
  generation locks, and reverse indexes by node/subtree id for selective purging.
*/

class sevenxValkeyCacheBlock
{
    /**
     * Singleton instance.
     * @var sevenxValkeyCacheBlock
     */
    private static $instance;

    /**
     * Redis/Valkey connection object.
     * @var Redis|null
     */
    private $redis = null;

    /**
     * If true the handler is ready to store and retrieve cache data.
     * @var bool
     */
    private $enabled = false;

    private $host;
    private $port;
    private $db;
    private $prefix;
    /** @var string[]|null the key prefixes of every siteaccess (installationPrefixes()), null until asked for */
    private $installationPrefixes = null;
    private $defaultTtl;
    private $lockTtl;
    private $persistent;
    private $useLocalCache;
    /** Largest index (entries of one node or subtree) prefetched with one MGET (PrefetchMaxKeys); a larger one is not */
    private $prefetchMaxKeys = 32;
    /** 1.0.2.4: the server reads go to (ReadHost, ReadPort: a local replica), '' for the primary; its connection */
    private $readHost = '';
    private $readPort = 6379;
    private $reader = null;

    /**
     * Request-scoped in-memory cache to avoid repeated Redis round-trips (LocalCache).
     *
     * 1.0.2.13: it belongs to one request only. A persistent worker (Velocity) serves many requests with the same
     * object, or with a copy of the one its warm-up made, and an entry it kept answered every later request from
     * memory: a purge in Valkey never reached it, so a page stayed as it was until the worker was restarted. The
     * entries, and the nodes and subtrees prefetched, are now dropped when a new request starts (startRequest(), on
     * the kernel's request/preinput event) and whenever the object sees a request it has not served (forRequest()).
     * @var array
     */
    private $localCache = array();

    /** @var string|null the request the local cache belongs to (requestId()), null before the first */
    private $request = null;

    /**
     * Node/subtree ids that have already been prefetched this request.
     * @var array
     */
    private $prefetchedNodes = array();
    private $prefetchedSubtrees = array();

    /**
     * Maximum number of retries while waiting for another process to generate
     * a cache entry (valkeycache.ini LockWait / LockRetryDelay).
     * @var int
     */
    private $maxRetries = 20;

    /**
     * Microseconds to sleep between retries.
     * @var int
     */
    private $retryDelay = 100000;

    private function __construct()
    {
        if ( !class_exists( 'Redis' ) )
        {
            eZDebug::writeError( 'The PHP redis extension is not available. Valkey cache is disabled.', __METHOD__ );
            return;
        }

        $ini = eZINI::instance( 'valkeycache.ini' );

        $this->host = $this->iniString( $ini, 'ValkeyCacheSettings', 'Host', '127.0.0.1' );
        $this->port = $this->iniInt( $ini, 'ValkeyCacheSettings', 'Port', 6379 );
        $this->db   = $this->iniInt( $ini, 'ValkeyCacheSettings', 'Database', 0 );

        $this->prefix = $this->prefixOfSettings( $ini, eZINI::instance( 'site.ini' ), eZSys::hostname() . '|' . eZSys::rootDir() );

        $this->defaultTtl = $this->iniInt( $ini, 'ValkeyCacheSettings', 'DefaultTTL', 3600 );
        $this->lockTtl = $this->iniInt( $ini, 'ValkeyCacheSettings', 'LockTTL', 30 );
        list( $this->maxRetries, $this->retryDelay ) = self::lockWaitRetries(
            $this->iniInt( $ini, 'ValkeyCacheSettings', 'LockWait', 2000 ),
            $this->iniInt( $ini, 'ValkeyCacheSettings', 'LockRetryDelay', 100 ) );
        $this->persistent = $this->iniString( $ini, 'ValkeyCacheSettings', 'Persistent', 'disabled' ) === 'enabled';
        $this->useLocalCache = $this->iniString( $ini, 'ValkeyCacheSettings', 'LocalCache', 'enabled' ) !== 'disabled';
        $this->prefetchMaxKeys = max( 0, $this->iniInt( $ini, 'ValkeyCacheSettings', 'PrefetchMaxKeys', 32 ) );
        $this->readHost = trim( $this->iniString( $ini, 'ValkeyCacheSettings', 'ReadHost', '' ) );
        $this->readPort = $this->iniInt( $ini, 'ValkeyCacheSettings', 'ReadPort', 6379 );

        if ( $this->defaultTtl <= 0 )
            $this->defaultTtl = 3600;
        if ( $this->lockTtl <= 0 )
            $this->lockTtl = 30;

        $this->redis = new Redis();
        try
        {
            if ( $this->persistent )
            {
                $this->redis->pconnect( $this->host, $this->port );
            }
            else
            {
                $this->redis->connect( $this->host, $this->port );
            }
            $this->redis->select( $this->db );

            $serializer = Redis::SERIALIZER_NONE;
            if ( defined( 'Redis::SERIALIZER_IGBINARY' ) && function_exists( 'igbinary_serialize' ) )
            {
                $serializer = Redis::SERIALIZER_IGBINARY;
            }
            elseif ( defined( 'Redis::SERIALIZER_PHP' ) )
            {
                $serializer = Redis::SERIALIZER_PHP;
            }
            $this->redis->setOption( Redis::OPT_SERIALIZER, $serializer );
            $this->enabled = true;
        }
        catch ( Exception $e )
        {
            eZDebug::writeError( 'Could not connect to Redis/Valkey at ' . $this->host . ':' . $this->port . ': ' . $e->getMessage(), __METHOD__ );
            $this->redis = null;
            $this->enabled = false;
        }
    }

    /**
     * The connection reads go to: a local replica (ReadHost) when one is set and answers, else the primary. Writes,
     * locks and clears always go to the primary. A replica may lag a few milliseconds: a read that misses an entry
     * written a moment ago renders it again, as any miss does.
     *
     * @return Redis
     */
    private function reader()
    {
        if ( $this->reader !== null )
            return $this->reader;
        $this->reader = $this->redis;
        if ( $this->readHost === '' || ( $this->readHost === $this->host && $this->readPort === $this->port ) )
            return $this->reader;
        try
        {
            $r = new Redis();
            if ( $this->persistent )
                $r->pconnect( $this->readHost, $this->readPort, 0.5 );
            else
                $r->connect( $this->readHost, $this->readPort, 0.5 );
            $r->select( $this->db );
            $r->setOption( Redis::OPT_SERIALIZER, $this->redis->getOption( Redis::OPT_SERIALIZER ) );
            $this->reader = $r;
        }
        catch ( Exception $e )
        {
            eZDebug::writeWarning( 'The read replica ' . $this->readHost . ':' . $this->readPort . ' does not answer; reading from the primary', __METHOD__ );
        }
        return $this->reader;
    }

    public static function instance()
    {
        if ( !isset( self::$instance ) )
        {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * The request being served: the process and the time the request started ($_SERVER['REQUEST_TIME_FLOAT'], set
     * for every request by PHP-FPM, Apache, the CLI and Velocity's workers). Two requests never share it.
     *
     * @return string
     */
    public static function requestId()
    {
        return getmypid() . ':' . ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (string) $_SERVER['REQUEST_TIME_FLOAT'] : '' );
    }

    /**
     * Listener of the kernel's request/preinput event (settings/site.ini.append.php [Event]): a new request starts
     * with no local entries. Does nothing when no object exists yet, so a request that never uses the cache never
     * connects to Valkey because of it.
     */
    public static function startRequest()
    {
        if ( self::$instance !== null )
        {
            self::$instance->resetLocalCache();
            self::$instance->request = self::requestId();
        }
    }

    /** Drops the entries kept in memory and the record of the nodes and subtrees prefetched. */
    public function resetLocalCache()
    {
        $this->localCache = array();
        $this->prefetchedNodes = array();
        $this->prefetchedSubtrees = array();
    }

    /** The number of entries kept in memory (for tests and diagnostics). */
    public function localCacheCount()
    {
        return count( $this->localCache );
    }

    /**
     * Starts the local cache again when this object serves a request it has not served before. Covers what does not
     * pass through the kernel's request/preinput event: the copy of the warm-up's object a Velocity worker starts
     * each request from, and entry points other than index.php.
     */
    private function forRequest()
    {
        $request = self::requestId();
        if ( $this->request !== $request )
        {
            $this->request = $request;
            $this->resetLocalCache();
        }
    }

    public function isEnabled()
    {
        return $this->enabled;
    }

    /**
     * Fetch a cache entry.
     *
     * @param mixed $cacheKeys  A string or array that uniquely identifies the cache entry.
     * @param bool  $lock       If true a lock will be set while the entry is missing.
     * @param int   $tries      Internal retry counter.
     * @param int   $nodeExpiry Optional node id to prefetch related cache keys.
     * @param int   $subTreeExpiry Optional subtree id to prefetch related cache keys.
     *
     * @return mixed The cached content, or false if the entry is missing / locked.
     */
    public function get( $cacheKeys, $lock = true, $tries = 0, $nodeExpiry = 0, $subTreeExpiry = 0 )
    {
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $nodeExpiry = (int) $nodeExpiry;
        $subTreeExpiry = (int) $subTreeExpiry;

        if ( $nodeExpiry && !isset( $this->prefetchedNodes[$nodeExpiry] ) )
        {
            $this->prefetchByNode( $nodeExpiry );
        }
        if ( $subTreeExpiry && !isset( $this->prefetchedSubtrees[$subTreeExpiry] ) )
        {
            $this->prefetchBySubTree( $subTreeExpiry );
        }

        $key = $this->cacheKeysToKey( $cacheKeys );
        $lockKey = $this->lockKey( $key );

        if ( $this->useLocalCache && array_key_exists( $key, $this->localCache ) )
        {
            return $this->localCache[$key];
        }

        $content = $this->reader()->get( $key );

        if ( !$lock )
        {
            $result = ( $content === false ) ? false : $content;
            if ( $result !== false && $this->useLocalCache )
            {
                $this->localCache[$key] = $result;
            }
            return $result;
        }

        if ( $content === false )
        {
            // Try to take the generation lock.
            $lockValue = microtime( true );
            $gotLock = $this->redis->set( $lockKey, $lockValue, array( 'nx', 'ex' => $this->lockTtl ) );

            if ( $gotLock )
            {
                // Caller is responsible for generating and calling put().
                return false;
            }
            else
            {
                // Another process is generating the entry. Wait and retry.
                return $this->retryGet( $cacheKeys, $tries );
            }
        }

        if ( $this->useLocalCache )
        {
            $this->localCache[$key] = $content;
        }
        return $content;
    }

    /**
     * Store a cache entry.
     *
     * @param mixed $cacheKeys    Cache key identifier.
     * @param mixed $content      Content to store (string, array, object).
     * @param int|null $ttl       TTL in seconds, null uses DefaultTTL.
     * @param int   $subTreeExpiry Node id used as subtree expiry index.
     * @param int   $nodeExpiry    Node id used as node expiry index.
     */
    public function put( $cacheKeys, $content, $ttl = null, $subTreeExpiry = 0, $nodeExpiry = 0 )
    {
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $key = $this->cacheKeysToKey( $cacheKeys );
        $lockKey = $this->lockKey( $key );
        $metaKey = $this->metaKey( $key );

        if ( $ttl === null || $ttl <= 0 )
        {
            $ttl = $this->defaultTtl;
        }

        $subTreeExpiry = (int) $subTreeExpiry;
        $nodeExpiry = (int) $nodeExpiry;

        $pipe = $this->redis->multi( Redis::PIPELINE );

        if ( $subTreeExpiry || $nodeExpiry )
        {
            $pipe->hMSet( $metaKey, array(
                'subtree_id' => $subTreeExpiry,
                'node_id'    => $nodeExpiry,
            ) );
            $pipe->expire( $metaKey, $ttl );

            if ( $subTreeExpiry )
            {
                $pipe->sAdd( $this->subtreeIndexKey( $subTreeExpiry ), $key );
                $pipe->expire( $this->subtreeIndexKey( $subTreeExpiry ), $ttl );
            }
            if ( $nodeExpiry )
            {
                $pipe->sAdd( $this->nodeIndexKey( $nodeExpiry ), $key );
                $pipe->expire( $this->nodeIndexKey( $nodeExpiry ), $ttl );
            }
        }

        $pipe->setEx( $key, $ttl, $content );
        $pipe->del( $lockKey );
        $result = $pipe->exec();

        if ( $this->useLocalCache )
        {
            $this->localCache[$key] = $content;
        }

        return ( $result !== false );
    }

    /**
     * Purge a single cache entry by its key identifier.
     */
    public function purge( $cacheKeys )
    {
        if ( !$this->enabled )
            return false;

        $key = $this->cacheKeysToKey( $cacheKeys );
        return $this->purgeByKey( $key );
    }

    /**
     * Purge a single cache entry by its internal key.
     */
    public function purgeByKey( $key )
    {
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $this->redis->del( $key );
        $this->redis->del( $this->lockKey( $key ) );
        $this->redis->del( $this->metaKey( $key ) );

        unset( $this->localCache[$key] );
        return true;
    }

    /**
     * Purge all cache entries associated with a node id.
     */
    public function purgeByNode( $nodeID )
    {
        if ( !$this->enabled )
            return false;

        // 1.0.2.7: in the index of every siteaccess, not only the one the change was made in (the admin)
        foreach ( $this->installationPrefixes() as $prefix )
            $this->purgeIndex( $prefix . 'idx:node:' . (int) $nodeID );
        // 1.0.2.13: and every entry this process keeps in memory, also those an index no longer lists (an index
        // expires on its own) and those of the node's prefetch, which is done again on the next read
        $this->resetLocalCache();
        return true;
    }

    /**
     * Purge all cache entries associated with a subtree id.
     */
    public function purgeBySubTree( $subtreeID )
    {
        if ( !$this->enabled )
            return false;

        foreach ( $this->installationPrefixes() as $prefix )
            $this->purgeIndex( $prefix . 'idx:subtree:' . (int) $subtreeID );
        $this->resetLocalCache();
        return true;
    }

    /** Purges every entry an index set lists, then the set. */
    private function purgeIndex( $indexKey )
    {
        $keys = $this->redis->sMembers( $indexKey );
        if ( is_array( $keys ) )
        {
            foreach ( $keys as $key )
            {
                $this->purgeByKey( $key );
            }
        }
        $this->redis->del( $indexKey );
    }

    /**
     * Delete every key owned by this extension.
     */
    public function flush()
    {
        if ( !$this->enabled )
            return false;

        $this->resetLocalCache();

        foreach ( $this->installationPrefixes() as $prefix )
            self::deleteKeys( $this->redis, $prefix );

        return true;
    }

    public function clearAll()
    {
        return $this->flush();
    }

    /**
     * Deletes this installation's content view caches and {valkey-block} entries with their locks, metadata and node
     * and subtree indexes, and keeps the compiled INI arrays (the INI keys of sevenxValkeyINICache that share the key
     * prefix when InstallationHash is a fixed string). Called by sevenxValkeyCacheClearListener when the kernel clears
     * its content or template-block caches.
     *
     * 1.0.2.7: the entries of every siteaccess of the installation (installationPrefixes()). With InstallationHash=auto
     * each siteaccess has a key prefix of its own (its database and site name), so ezcache.php --clear-id=content
     * cleared only the siteaccess it ran for, and every other siteaccess went on serving its old views.
     *
     * @return bool
     */
    public function clearBlocks()
    {
        if ( !$this->enabled )
            return false;

        $this->resetLocalCache();
        foreach ( $this->installationPrefixes() as $prefix )
            self::deleteKeys( $this->redis, $prefix, array( 'ini', 'inikeys', 'inigen' ) );
        return true;
    }

    /**
     * The key prefixes of the view caches and cache-blocks of every siteaccess of this installation that keeps them in
     * the same Valkey database as this one: this siteaccess's own first, then those of site.ini [SiteAccessSettings]
     * AvailableSiteAccessList[] and RelatedSiteAccessList[], each from that siteaccess's own site.ini and
     * valkeycache.ini. A siteaccess whose settings cannot be read is left out with a warning.
     *
     * @return string[]
     */
    public function installationPrefixes()
    {
        if ( $this->installationPrefixes !== null )
            return $this->installationPrefixes;

        $others = array();
        if ( class_exists( 'eZSiteAccess' ) )
        {
            $site = eZINI::instance( 'site.ini' );
            $list = array();
            foreach ( array( 'AvailableSiteAccessList', 'RelatedSiteAccessList' ) as $name )
                if ( $site->hasVariable( 'SiteAccessSettings', $name ) && is_array( $site->variable( 'SiteAccessSettings', $name ) ) )
                    $list = array_merge( $list, $site->variable( 'SiteAccessSettings', $name ) );
            foreach ( array_unique( array_filter( array_map( 'strval', $list ) ) ) as $siteAccess )
            {
                try
                {
                    $valkeyIni = eZSiteAccess::getIni( $siteAccess, 'valkeycache.ini' );
                    $siteIni = eZSiteAccess::getIni( $siteAccess, 'site.ini' );
                    if ( !$valkeyIni || !$siteIni )
                        continue;
                    $others[] = array(
                        'server' => $this->iniString( $valkeyIni, 'ValkeyCacheSettings', 'Host', '127.0.0.1' ) . ':'
                                  . $this->iniInt( $valkeyIni, 'ValkeyCacheSettings', 'Port', 6379 ) . '/'
                                  . $this->iniInt( $valkeyIni, 'ValkeyCacheSettings', 'Database', 0 ),
                        // without a database and site name the hash is of the web host, unknown here, and without
                        // any hash the prefix is the bare KeyPrefix, under which the keys of every other installation
                        // on the server lie too: both are left out (null)
                        'prefix' => $this->prefixOfSettings( $valkeyIni, $siteIni, null, true ),
                        // 1.0.2.8: the content database it shows; node ids are only the same nodes in the same database
                        'database' => $this->databaseOf( $siteIni ),
                    );
                }
                catch ( Throwable $e )
                {
                    eZDebug::writeWarning( "The Valkey key prefix of siteaccess '$siteAccess' cannot be read: " . $e->getMessage(), __METHOD__ );
                }
            }
        }
        $this->installationPrefixes = self::prefixesOnServer( $this->prefix, $this->host . ':' . $this->port . '/' . $this->db, $others,
                                                              $this->databaseOf( eZINI::instance( 'site.ini' ) ) );
        return $this->installationPrefixes;
    }

    /**
     * The content database a siteaccess reads, as one string: site.ini [DatabaseSettings] DatabaseImplementation,
     * Server, Port and Database ('' when none is set).
     *
     * @param eZINI $siteIni
     * @return string
     */
    private function databaseOf( $siteIni )
    {
        $parts = array();
        foreach ( array( 'DatabaseImplementation', 'Server', 'Port', 'Database' ) as $name )
            $parts[] = strtolower( trim( (string) $this->iniValue( $siteIni, 'DatabaseSettings', $name, '' ) ) );
        return implode( '|', $parts );
    }

    /**
     * The distinct key prefixes of the siteaccesses that use server $server, $own first (pure). A siteaccess with
     * another server, or without a prefix (null), is left out, and (1.0.2.8) with $database given, a siteaccess that
     * reads another content database: its node ids are other nodes, and clearing them would only waste its cache.
     *
     * @param string $own the prefix of the siteaccess that runs, ending in ':'
     * @param string $server host:port/database of its connection
     * @param array $others list of array( 'server' => host:port/database, 'prefix' => string|null,
     *                      'database' => databaseOf() of its site.ini, optional )
     * @param string|null $database databaseOf() of the siteaccess that runs; null: not compared
     * @return string[]
     */
    public static function prefixesOnServer( $own, $server, array $others, $database = null )
    {
        $prefixes = array( $own );
        foreach ( $others as $other )
        {
            $prefix = isset( $other['prefix'] ) ? $other['prefix'] : null;
            if ( !is_string( $prefix ) || $prefix === '' || !isset( $other['server'] ) || $other['server'] !== $server )
                continue;
            if ( $database !== null && isset( $other['database'] ) && $other['database'] !== $database )
                continue;
            if ( !in_array( $prefix, $prefixes, true ) )
                $prefixes[] = $prefix;
        }
        return $prefixes;
    }

    /**
     * The key prefix of a siteaccess from its valkeycache.ini and site.ini: KeyPrefix, then the InstallationHash (with
     * auto, installationHash() of its database and site name), ending in ':'.
     *
     * @param eZINI $valkeyIni
     * @param eZINI $siteIni
     * @param string|null $fallbackSeed the seed without a database and site name; null: no prefix (null returned)
     * @param bool $requireHash true: null for a prefix without an installation hash (InstallationHash empty)
     * @return string|null
     */
    private function prefixOfSettings( $valkeyIni, $siteIni, $fallbackSeed, $requireHash = false )
    {
        $installationHash = $this->iniString( $valkeyIni, 'ValkeyCacheSettings', 'InstallationHash', 'auto' );
        if ( $installationHash === 'auto' )
        {
            $installationHash = self::installationHash( $this->iniValue( $siteIni, 'DatabaseSettings', 'Database', '' ),
                                                        $this->iniValue( $siteIni, 'SiteSettings', 'SiteName', '' ), $fallbackSeed );
            if ( $installationHash === null )
                return null;
        }
        if ( $requireHash && trim( (string) $installationHash ) === '' )
            return null;
        return self::keyPrefix( $this->iniString( $valkeyIni, 'ValkeyCacheSettings', 'KeyPrefix', 'sevenx_valkey_cache' ), $installationHash );
    }

    /**
     * KeyPrefix and the installation hash as one key prefix, ending in ':' (pure).
     *
     * @param string $keyPrefix
     * @param string $installationHash '' for none
     * @return string
     */
    public static function keyPrefix( $keyPrefix, $installationHash )
    {
        $prefix = rtrim( (string) $keyPrefix, ':' );
        if ( (string) $installationHash !== '' )
            $prefix .= ':' . $installationHash;
        return $prefix . ':';
    }

    /**
     * The installation hash of InstallationHash=auto (pure): the first 16 hex digits of the SHA-256 of
     * "<database>|<site name>", or of $fallbackSeed when both are empty (null: none).
     *
     * @param string $database
     * @param string $siteName
     * @param string|null $fallbackSeed
     * @return string|null
     */
    public static function installationHash( $database, $siteName, $fallbackSeed )
    {
        $seed = trim( (string) $database ) . '|' . trim( (string) $siteName );
        if ( $seed === '|' )
        {
            if ( $fallbackSeed === null )
                return null;
            $seed = (string) $fallbackSeed;
        }
        // SHA-256 (not bcrypt): a cache key must be deterministic and fast
        return substr( hash( 'sha256', $seed ), 0, 16 );
    }

    /**
     * Deletes every key under $prefix, but those whose remainder after the prefix is one of $keep or starts with one of
     * them followed by a colon. Walks the key space with SCAN (never KEYS, which blocks the server) and deletes in
     * batches. Public and static for the tests, which run it against a real Valkey under a key prefix of their own.
     *
     * @param Redis $redis
     * @param string $prefix the key prefix, ending in ':'
     * @param array $keep first parts of the remainder that stay (array( 'ini' ) keeps "<prefix>ini" and "<prefix>ini:...")
     * @return int the number of keys deleted
     */
    public static function deleteKeys( $redis, $prefix, array $keep = array() )
    {
        $deleted = 0;
        $iterator = null;
        $pattern = str_replace( array( '\\', '*', '?', '[' ), array( '\\\\', '\\*', '\\?', '\\[' ), $prefix ) . '*';
        do
        {
            $keys = $redis->scan( $iterator, $pattern, 1000 );
            if ( !is_array( $keys ) || empty( $keys ) )
                continue;
            $delete = array();
            foreach ( $keys as $key )
            {
                $first = explode( ':', (string) substr( $key, strlen( $prefix ) ), 2 );
                if ( !in_array( $first[0], $keep, true ) )
                    $delete[] = $key;
            }
            if ( !empty( $delete ) )
                $deleted += (int) $redis->del( $delete );
        } while ( $iterator > 0 );
        return $deleted;
    }

    /** Whether an index of this many entries is prefetched with one MGET (pure): 1 to $max entries, never 0 or more. */
    public static function shouldPrefetch( $count, $max )
    {
        $count = (int) $count;
        return $count > 0 && $count <= (int) $max;
    }

    /**
     * Prefetch every cache entry indexed by a node id using a single MGET call.
     * The results are stored in the request-scoped local cache.
     */
    public function prefetchByNode( $nodeID )
    {
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $nodeID = (int) $nodeID;
        if ( !$nodeID )
            return false;

        $this->prefetchedNodes[$nodeID] = true;
        $indexKey = $this->nodeIndexKey( $nodeID );
        // 1.0.2.4: only a small index is prefetched. An index lists every variant of every block of the node (one per
        // user, address, siteaccess), never cleaned of expired ones: on se7enx.com an MGET of 2 300 keys, some
        // megabytes, blocked Valkey for 20 ms and more to serve one block.
        if ( !$this->useLocalCache || !self::shouldPrefetch( $this->reader()->sCard( $indexKey ), $this->prefetchMaxKeys ) )
            return true;
        $keys = $this->reader()->sMembers( $indexKey );

        if ( !is_array( $keys ) || empty( $keys ) )
            return true;

        $values = $this->reader()->mGet( $keys );
        foreach ( $keys as $i => $key )
        {
            // 1.0.2.13: a key that has expired is not kept as false: get() then reads it and takes the lock
            if ( is_array( $values ) && isset( $values[$i] ) && $values[$i] !== false )
                $this->localCache[$key] = $values[$i];
        }
        return true;
    }

    /**
     * Prefetch every cache entry indexed by a subtree id using a single MGET call.
     */
    public function prefetchBySubTree( $subtreeID )
    {
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $subtreeID = (int) $subtreeID;
        if ( !$subtreeID )
            return false;

        $this->prefetchedSubtrees[$subtreeID] = true;
        $indexKey = $this->subtreeIndexKey( $subtreeID );
        // 1.0.2.4: only a small index is prefetched. An index lists every variant of every block of the node (one per
        // user, address, siteaccess), never cleaned of expired ones: on se7enx.com an MGET of 2 300 keys, some
        // megabytes, blocked Valkey for 20 ms and more to serve one block.
        if ( !$this->useLocalCache || !self::shouldPrefetch( $this->reader()->sCard( $indexKey ), $this->prefetchMaxKeys ) )
            return true;
        $keys = $this->reader()->sMembers( $indexKey );

        if ( !is_array( $keys ) || empty( $keys ) )
            return true;

        $values = $this->reader()->mGet( $keys );
        foreach ( $keys as $i => $key )
        {
            // 1.0.2.13: a key that has expired is not kept as false: get() then reads it and takes the lock
            if ( is_array( $values ) && isset( $values[$i] ) && $values[$i] !== false )
                $this->localCache[$key] = $values[$i];
        }
        return true;
    }

    /**
     * Convert a cache key identifier into a stable Redis key.
     */
    public function cacheKeysToKey( $cacheKeys )
    {
        if ( is_array( $cacheKeys ) )
        {
            ksort( $cacheKeys );
        }
        return $this->prefix . md5( serialize( $cacheKeys ) );
    }

    /**
     * Helpers for the patched content/view.php content view cache path.
     */
    public static function contentViewRetrieve( $cachePath, $timestamp )
    {
        $content = self::instance()->get( $cachePath, false );
        return ( $content === false ) ? null : $content;
    }

    public static function contentViewGenerate( $cachePath, $args )
    {
        $data = eZNodeviewfunctions::contentViewGenerate( false, $args );
        return $data['content'];
    }

    private function lockKey( $key )
    {
        return $key . ':lock';
    }

    private function metaKey( $key )
    {
        return $key . ':meta';
    }

    private function nodeIndexKey( $nodeID )
    {
        return $this->prefix . 'idx:node:' . $nodeID;
    }

    private function subtreeIndexKey( $subtreeID )
    {
        return $this->prefix . 'idx:subtree:' . $subtreeID;
    }

    /**
     * How long a request waits for a cache entry another request is generating (the lock of that key), as
     * array( number of retries, microseconds between them ). The wait used to be fixed at 100 x 100 ms = 10 s per
     * locked entry: a page with several entries locked by requests that were themselves waiting chained past the web
     * server's 60 s timeout, and no request ever finished and stored the entries. After the wait a request generates
     * the entry itself.
     *
     * @param int $waitMs total wait in milliseconds (LockWait, default 2000; 0 = do not wait)
     * @param int $delayMs pause between two looks in milliseconds (LockRetryDelay, default 100)
     * @return array
     */
    public static function lockWaitRetries( $waitMs, $delayMs )
    {
        $waitMs = max( 0, (int)$waitMs );
        $delayMs = max( 1, (int)$delayMs );
        return array( (int)ceil( $waitMs / $delayMs ), $delayMs * 1000 );
    }

    private function retryGet( $cacheKeys, $tries )
    {
        if ( $tries >= $this->maxRetries )
        {
            eZDebug::writeError( 'Valkey cache lock wait exceeded maximum retries for key ' . $this->cacheKeysToKey( $cacheKeys ), __METHOD__ );
            return false;
        }

        usleep( $this->retryDelay );
        return $this->get( $cacheKeys, true, $tries + 1 );
    }

    private function iniValue( $ini, $section, $variable, $default )
    {
        if ( $ini->hasVariable( $section, $variable ) )
        {
            $value = $ini->variable( $section, $variable );
            if ( is_array( $value ) )
                $value = reset( $value );
            if ( is_string( $value ) || is_numeric( $value ) )
                return $value;
        }
        return $default;
    }

    private function iniString( $ini, $section, $variable, $default )
    {
        if ( $ini->hasVariable( $section, $variable ) )
        {
            $value = $ini->variable( $section, $variable );
            if ( is_string( $value ) && $value !== '' )
            {
                return $value;
            }
        }
        return $default;
    }

    private function iniInt( $ini, $section, $variable, $default )
    {
        if ( $ini->hasVariable( $section, $variable ) )
        {
            $value = $ini->variable( $section, $variable );
            if ( is_array( $value ) )
                $value = reset( $value );
            if ( is_numeric( $value ) )
                return (int) $value;
        }
        return (int) $default;
    }

    private function __clone()
    {
        trigger_error( 'Cloning is not allowed.', E_USER_ERROR );
    }

    public function __wakeup()
    {
        trigger_error( 'Deserialization is not allowed.', E_USER_ERROR );
    }
}
