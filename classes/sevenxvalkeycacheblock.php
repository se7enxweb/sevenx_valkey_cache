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

    /** The state `enabled` returns to at the start of every request: true once the connection was made. */
    private $configuredEnabled = false;

    /** Identifier of the request served last (requestId(): process and REQUEST_TIME_FLOAT), see forRequest() */
    private $request = '';

    /** Whether the settings were read, so that forRequest() may connect again */
    private $canConnect = false;

    /** @var callable|null replaces openConnection(); only forTests() sets it */
    private $connector = null;

    private $host;
    private $port;
    private $db;
    private $prefix;
    /** @var string[]|null the key prefixes of every siteaccess (installationPrefixes()), null until asked for */
    private $installationPrefixes = null;
    /** the serializer marker of this process's prefix (serializerMarker()): 'i' or 'p' */
    private $serializerMarker = 'p';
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
    /** @var callable|null receives the error messages instead of eZDebug (tests) */
    private $logger = null;
    /** @var callable|null returns the current time in seconds (tests); null: microtime() */
    private $clock = null;
    /** Whether EXPIRE ... GT can be sent (server 7.0 or later, phpredis 6.0 or later); null until asked, once per request */
    private $expireGt = null;
    /** @var string|false|null the phpredis version (tests); null: phpversion( 'redis' ) */
    private $phpredisVersion = null;

    /**
     * Raises the TTL of KEYS[1] to ARGV[1] seconds unless it already lives longer: EXPIRE ... GT where that cannot be
     * sent. Compares milliseconds: TTL rounds to whole seconds and could leave the index short of its newest entry. A key
     * without a TTL (-1, a freshly created index) gets one.
     */
    const SCRIPT_EXPIRE_GT = "local t = redis.call('pttl', KEYS[1]) if t < tonumber(ARGV[1]) * 1000 then return redis.call('expire', KEYS[1], ARGV[1]) end return 0";

    /**
     * Seconds an index member is kept past the expiry of its entry. The score comes from this host's clock, the entry
     * expires by the cache server's: the grace keeps a member listed while a server clock a few seconds behind still
     * holds the entry. Must stay well below the interval between two writes for a node to keep its index small.
     */
    const INDEX_PRUNE_GRACE = 5;

    /** Index members whose entries one UNLINK call removes when an index is purged. */
    const PURGE_BATCH = 500;

    /** Deletes the lock KEYS[1] only while it still holds the token ARGV[1]: a lock is released by its holder alone. */
    const SCRIPT_COMPARE_AND_DELETE = "if redis.call('get',KEYS[1])==ARGV[1] then return redis.call('del',KEYS[1]) end return 0";

    /**
     * The generation locks this request took and has not released yet: lock key => token as stored (serialized).
     * @var array
     */
    private $heldLocks = array();

    /** True for the instance of instance(): it releases its held locks at shutdown. Never for forTests(). */
    private $releaseAtShutdown = false;

    /** Whether the shutdown release is registered in this process. */
    private static $shutdownRegistered = false;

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
    /** seconds to wait for a connection to be made */
    private $connectTimeout = 1.0;
    /** seconds to wait for a reply once connected */
    private $readTimeout = 2.0;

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

        $this->prefix = $this->prefixOfSettings( $ini, eZINI::instance( 'site.ini' ), false );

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
        $this->connectTimeout = self::timeoutSetting( $this->iniString( $ini, 'ValkeyCacheSettings', 'ConnectTimeout', '' ), 1.0 );
        $this->readTimeout = self::timeoutSetting( $this->iniString( $ini, 'ValkeyCacheSettings', 'ReadTimeout', '' ), 2.0 );

        if ( $this->defaultTtl <= 0 )
            $this->defaultTtl = 3600;
        if ( $this->lockTtl <= 0 )
            $this->lockTtl = 30;

        $this->canConnect = true;
        $this->connect();
        $this->request = self::currentRequest();
    }

    /**
     * Connects to the server and switches the cache on, or logs the failure and leaves it off. Called by the
     * constructor and, while there is no connection, by forRequest(): a worker that outlives requests would otherwise
     * stay without a cache for its lifetime after one failed connect.
     */
    private function connect()
    {
        try
        {
            $this->redis = $this->connector !== null ? call_user_func( $this->connector ) : $this->openConnection();
            $this->enabled = true;
            $this->configuredEnabled = true;
            $this->releaseAtShutdown = $this->connector === null;
        }
        catch ( Exception $e )
        {
            $this->logError( 'Could not connect to Redis/Valkey at ' . $this->host . ':' . $this->port . ': ' . $e->getMessage() );
            $this->redis = null;
            $this->enabled = false;
        }
    }

    /**
     * Opens the primary connection, selects the database and sets the serializer. The key prefix gets the serializer
     * marker only once everything succeeded, so a failed attempt can be repeated.
     *
     * @return Redis
     * @throws Exception when the server cannot be reached or refuses a command
     */
    private function openConnection()
    {
        $redis = self::layerConnection();
        if ( $redis === null )
        {
            $redis = new Redis();
            self::connectTo( $redis, $this->host, $this->port, $this->persistent, $this->connectTimeout, $this->readTimeout );
            $redis->select( $this->db );
        }

        $serializer = Redis::SERIALIZER_NONE;
        if ( defined( 'Redis::SERIALIZER_IGBINARY' ) && function_exists( 'igbinary_serialize' ) )
        {
            $serializer = Redis::SERIALIZER_IGBINARY;
        }
        elseif ( defined( 'Redis::SERIALIZER_PHP' ) )
        {
            $serializer = Redis::SERIALIZER_PHP;
        }
        $redis->setOption( Redis::OPT_SERIALIZER, $serializer );
        // entries are kept apart by serializer: a process with the other one cannot read them
        $this->serializerMarker = self::serializerMarker( $serializer );
        // cluster mode: every key of the installation carries one hash tag, so the multi-key commands (lock and entry,
        // index RENAME, batched UNLINK, the scripts) stay in one slot
        if ( self::isCluster( $redis ) )
            $this->prefix = self::clusterPrefix( $this->prefix );
        $this->prefix .= $this->serializerMarker . ':';
        return $redis;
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
        // the connection layer's read replica (valkey.ini [ValkeySettings] ReadHost)
        if ( class_exists( 'sevenxValkey' ) && method_exists( 'sevenxValkey', 'usesConnectionLayer' ) && sevenxValkey::usesConnectionLayer() )
        {
            $settings = sevenxValkeyConnection::settings();
            if ( $settings['read_host'] !== '' && $this->redis !== null )
            {
                $r = sevenxValkeyConnection::open( 'read' );
                if ( $r !== null )
                {
                    $r->setOption( Redis::OPT_SERIALIZER, $this->redis->getOption( Redis::OPT_SERIALIZER ) );
                    $this->reader = $r;
                }
            }
            return $this->reader;
        }
        if ( $this->readHost === '' || ( $this->readHost === $this->host && $this->readPort === $this->port ) )
            return $this->reader;
        try
        {
            $r = new Redis();
            self::connectTo( $r, $this->readHost, $this->readPort, $this->persistent, $this->connectTimeout, $this->readTimeout );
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

    /**
     * Builds an enabled instance around an existing connection object, without reading any INI file and without
     * touching the singleton. For tests, which run without the Exponential kernel and hand in a fake connection.
     *
     * @param object|null $redis the connection (primary and reader); null starts without one, as after a failed
     *                           connect, and then 'connector' is needed to connect later
     * @param array $settings optional: 'prefix' (ending in ':'), 'ttl', 'lockTtl', 'localCache' (bool),
     *                        'prefetchMaxKeys', 'maxRetries', 'retryDelay' (microseconds), 'prefixes' (what
     *                        installationPrefixes() returns; default: the own prefix only), 'logger' (callable
     *                        taking the message of each logged error; default: eZDebug), 'clock' (callable returning
     *                        the current time in seconds; default: microtime()), 'phpredisVersion' (default: that
     *                        of the loaded redis extension, or '6.0.0' without one: the stand-in has no such limit),
     *                        'connector' (callable returning a connection or throwing; used by forRequest() to
     *                        connect while there is none)
     * @return sevenxValkeyCacheBlock
     */
    public static function forTests( $redis, array $settings = array() )
    {
        $block = ( new ReflectionClass( __CLASS__ ) )->newInstanceWithoutConstructor();
        $block->redis = $redis;
        $block->enabled = $redis !== null;
        $block->configuredEnabled = $redis !== null;
        $block->connector = isset( $settings['connector'] ) ? $settings['connector'] : null;
        $block->canConnect = $block->connector !== null;
        $block->request = self::currentRequest();
        $block->prefix = isset( $settings['prefix'] ) ? $settings['prefix'] : 'test:';
        $block->defaultTtl = isset( $settings['ttl'] ) ? (int) $settings['ttl'] : 3600;
        $block->lockTtl = isset( $settings['lockTtl'] ) ? (int) $settings['lockTtl'] : 30;
        $block->useLocalCache = isset( $settings['localCache'] ) ? (bool) $settings['localCache'] : true;
        if ( isset( $settings['prefetchMaxKeys'] ) )
            $block->prefetchMaxKeys = (int) $settings['prefetchMaxKeys'];
        if ( isset( $settings['maxRetries'] ) )
            $block->maxRetries = (int) $settings['maxRetries'];
        if ( isset( $settings['retryDelay'] ) )
            $block->retryDelay = (int) $settings['retryDelay'];
        $block->logger = isset( $settings['logger'] ) ? $settings['logger'] : null;
        $block->clock = isset( $settings['clock'] ) ? $settings['clock'] : null;
        $block->phpredisVersion = array_key_exists( 'phpredisVersion', $settings ) ? $settings['phpredisVersion']
                                : ( phpversion( 'redis' ) ?: '6.0.0' );
        $block->installationPrefixes = isset( $settings['prefixes'] ) ? $settings['prefixes'] : array( $block->prefix );
        return $block;
    }

    public static function instance()
    {
        if ( !isset( self::$instance ) )
        {
            self::$instance = new self();
        }
        self::$instance->forRequest();
        return self::$instance;
    }

    /**
     * The request being served: the process and the time the request started ($_SERVER['REQUEST_TIME_FLOAT'], set
     * for every request by PHP-FPM, Apache, the CLI and Velocity's workers). Two requests never share it, also not in
     * two workers forked from one parent that copied its object.
     *
     * @return string
     */
    public static function requestId()
    {
        return getmypid() . ':' . ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (string) $_SERVER['REQUEST_TIME_FLOAT'] : '' );
    }

    private static function currentRequest()
    {
        return self::requestId();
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
            self::$instance->forRequest();
            self::$instance->resetLocalCache();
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
     * Starts the per-request state again when a new request is served. A worker that outlives requests (FrankenPHP,
     * RoadRunner, Swoole) keeps this object, so what was read in an earlier request must not be served in a later
     * one: another process may have changed the entry in between. Drops the in-memory copy and the prefetch state
     * and puts the enabled flag back to its configured value, so a server failure in one request does not switch the
     * cache off for the worker for good. Locks the last request still held (it ended without writing, and a worker
     * may never run the shutdown release) are released, best effort through the guarded call path, once the enabled
     * flag is back: a server that failed in the last request may answer again. If it does not, they are dropped and
     * expire with their TTL. Does nothing while the request identifier is unchanged.
     */
    public function forRequest()
    {
        $request = self::currentRequest();
        if ( $this->request === $request )
            return;
        $this->request = $request;
        $this->resetLocalCache();
        if ( $this->redis === null && $this->canConnect )
            $this->connect();
        $this->enabled = $this->configuredEnabled;
        $this->expireGt = null;
        $this->releaseHeldLocks();
    }

    /**
     * Releases every generation lock this request still holds, each only while it still holds this request's token,
     * in one round-trip. Called at shutdown, so a request that ends without writing (generation failed, exit after a
     * redirect, a fatal error) does not keep others waiting for the lock. Never throws; with the cache switched off it
     * makes no server call and only forgets the locks, which then expire with their TTL.
     *
     * @return bool true when nothing was held or everything was released
     */
    public function releaseHeldLocks()
    {
        $locks = $this->heldLocks;
        $this->heldLocks = array();
        if ( empty( $locks ) )
            return true;
        return (bool) $this->call( 'unlock', function () use ( $locks ) {
            $this->releaseLocks( $locks );
            return true;
        }, false );
    }

    /**
     * Deletes the given locks (lock key => token) with the compare-and-delete script, in one pipeline: a lock that
     * expired and was taken by another request in the meantime stays. Unguarded: call() wraps it.
     *
     * @param array $locks lock key => token
     */
    private function releaseLocks( array $locks )
    {
        if ( empty( $locks ) )
            return;
        $pipe = $this->redis->multi( $this->batchMode() );
        foreach ( $locks as $lockKey => $token )
            $pipe->eval( self::SCRIPT_COMPARE_AND_DELETE, array( $lockKey, $token ), 1 );
        $results = $pipe->exec();
        // a script error comes back as false in its slot (the text in getLastError()); 0 means "not ours any more"
        if ( !is_array( $results ) || count( $results ) !== count( $locks ) || in_array( false, $results, true ) )
        {
            $error = (string) $this->redis->getLastError();
            $this->redis->clearLastError();
            throw new RedisException( 'The lock could not be released: ' . $error );
        }
    }

    /** The held locks among the given entry keys (lock key => token), forgotten as held. */
    private function takeHeldLocksOf( array $keys )
    {
        $locks = array();
        foreach ( $keys as $key )
        {
            $lockKey = $this->lockKey( $key );
            if ( isset( $this->heldLocks[$lockKey] ) )
            {
                $locks[$lockKey] = $this->heldLocks[$lockKey];
                unset( $this->heldLocks[$lockKey] );
            }
        }
        return $locks;
    }

    /** Registers releaseHeldLocks() of this instance as a shutdown function, once per process. */
    private function registerShutdownRelease()
    {
        if ( !$this->releaseAtShutdown || self::$shutdownRegistered )
            return;
        self::$shutdownRegistered = true;
        register_shutdown_function( array( $this, 'releaseHeldLocks' ) );
    }

    /** The current time in seconds, as a float. */
    private function now()
    {
        return $this->clock !== null ? (float) call_user_func( $this->clock ) : microtime( true );
    }

    /**
     * Whether EXPIRE ... GT can be sent: the redis_version of INFO server (Valkey reports a compatible one) and the
     * phpredis version, asked once per request. Anything unknown means no, and the Lua fallback, which works
     * everywhere, is used. A failing INFO does not switch the cache off: a server may have the command disabled, and a
     * connection that is really gone fails on the next command anyway.
     *
     * @return bool
     */
    private function supportsExpireGt()
    {
        if ( $this->expireGt === null )
        {
            $version = '';
            try
            {
                // a cluster answers INFO per node: ask the node of the installation's slot (any key of the prefix)
                $info = self::isCluster( $this->redis ) ? $this->redis->info( $this->prefix . 'probe', 'server' ) : $this->redis->info( 'server' );
                if ( is_array( $info ) && isset( $info['redis_version'] ) )
                    $version = (string) $info['redis_version'];
            }
            catch ( \Throwable $e )
            {
                $version = '';
            }
            $phpredis = $this->phpredisVersion !== null ? $this->phpredisVersion : phpversion( 'redis' );
            $this->expireGt = self::versionSupportsExpireGt( $version, $phpredis );
        }
        return $this->expireGt;
    }

    /**
     * Whether EXPIRE ... GT can be sent (pure): the server knows it from 7.0, and phpredis takes the mode argument
     * of expire() from 6.0 (an older one throws ArgumentCountError). False when either version is unreadable.
     *
     * @param string $serverVersion redis_version of INFO server
     * @param string|false $phpredisVersion phpversion( 'redis' )
     * @return bool
     */
    public static function versionSupportsExpireGt( $serverVersion, $phpredisVersion )
    {
        foreach ( array( array( $serverVersion, '7.0.0' ), array( $phpredisVersion, '6.0.0' ) ) as $check )
        {
            $version = trim( (string) $check[0] );
            if ( !preg_match( '/^\d+\.\d+/', $version ) || version_compare( $version, $check[1], '<' ) )
                return false;
        }
        return true;
    }

    public function isEnabled()
    {
        return $this->enabled;
    }

    private function logError( $message )
    {
        if ( $this->logger !== null )
            call_user_func( $this->logger, $message );
        else
            eZDebug::writeError( $message, __CLASS__ );
    }

    /**
     * Runs one server operation. A server that fails, restarts or times out must not abort the page: on any
     * Throwable the failure is logged (the operation and the key prefix, never a value), the cache is switched off
     * for the rest of the request, and $fallback is returned. Once switched off, no further server call is made and
     * there is no reconnect within the request (a second connect attempt against a dead server only doubles the wait).
     * The next request starts with the configured state again.
     *
     * @param string $op short name of the operation, for the log
     * @param callable $fn the server calls
     * @param mixed $fallback returned when the operation did not run or failed
     * @return mixed
     */
    private function call( $op, $fn, $fallback )
    {
        if ( !$this->enabled )
            return $fallback;
        try
        {
            return call_user_func( $fn );
        }
        catch ( \Throwable $e )
        {
            $this->enabled = false;
            $this->logError( "Valkey cache: operation '$op' failed (key prefix '" . $this->prefix . "'), the cache is switched off for this request: "
                             . get_class( $e ) . ': ' . $e->getMessage() );
            return $fallback;
        }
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
        // an object kept from an earlier request (a persistent worker's copy of its warm-up) starts this one afresh
        $this->forRequest();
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

        $content = $this->call( 'get', function () use ( $key ) { return $this->reader()->get( $key ); }, false );
        if ( !$this->enabled )
            return false;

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
            // Try to take the generation lock. Its value is a token of this request: only the holder releases it.
            $token = bin2hex( random_bytes( 16 ) );
            $gotLock = $this->call( 'lock', function () use ( $lockKey, $token ) {
                return $this->redis->set( $lockKey, $token, array( 'nx', 'ex' => $this->lockTtl ) );
            }, false );
            if ( !$this->enabled )
                return false;

            if ( $gotLock )
            {
                // Kept as stored: SET applies the serializer option, the arguments of a script are sent as they are.
                $this->heldLocks[$lockKey] = $this->redis->_serialize( $token );
                $this->registerShutdownRelease();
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
        // an object kept from an earlier request (a persistent worker's copy of its warm-up) starts this one afresh
        $this->forRequest();
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $key = $this->cacheKeysToKey( $cacheKeys );

        if ( $ttl === null || $ttl <= 0 )
        {
            $ttl = $this->defaultTtl;
        }

        $subTreeExpiry = (int) $subTreeExpiry;
        $nodeExpiry = (int) $nodeExpiry;

        $result = $this->call( 'put', function () use ( $key, $content, $ttl, $subTreeExpiry, $nodeExpiry ) {
            $indexes = array();
            if ( $subTreeExpiry )
                $indexes[] = $this->subtreeIndexKey( $subTreeExpiry );
            if ( $nodeExpiry )
                $indexes[] = $this->nodeIndexKey( $nodeExpiry );
            $expireGt = $indexes ? $this->supportsExpireGt() : false;
            $now = $this->now();

            $pipe = $this->redis->multi( $this->batchMode() );

            // positions in the results of the commands whose false means an error reply
            $checked = array();
            $slot = 0;
            foreach ( $indexes as $indexKey )
            {
                // Scored by the moment the entry expires: members past it (and the grace) are dropped here.
                $pipe->zAdd( $indexKey, $now + $ttl, $key );
                $checked[] = $slot++;
                $pipe->zRemRangeByScore( $indexKey, '-inf', (string) ( $now - self::INDEX_PRUNE_GRACE ) );
                $checked[] = $slot++;
                // The index lives as long as its longest-lived entry: a shorter TTL written later must not cut it.
                if ( $expireGt )
                {
                    // GT never sets a TTL on a key without one (that counts as infinite), so NX gives a new index its
                    // first. Their false also means "not changed", so it cannot be told from an error and is not checked.
                    $pipe->expire( $indexKey, $ttl, 'NX' );
                    $pipe->expire( $indexKey, $ttl, 'GT' );
                    $slot += 2;
                }
                else
                {
                    $pipe->eval( self::SCRIPT_EXPIRE_GT, array( $indexKey, $ttl ), 1 );
                    $checked[] = $slot++;
                }
            }

            $pipe->setEx( $key, $ttl, $content );
            $checked[] = $slot++;
            $results = $pipe->exec();
            // exec() returns false, or one reply per command with false in the slot of one that got an error reply
            if ( !is_array( $results ) || count( $results ) !== $slot )
                throw new RedisException( 'The pipeline did not complete' );
            foreach ( $checked as $i )
                if ( !array_key_exists( $i, $results ) || $results[$i] === false )
                    throw new RedisException( 'The pipeline did not complete' );
            return true;
        }, false );

        if ( !$result )
            return false;

        // A writer that does not hold the lock (it gave up waiting) leaves the lock of the generating request alone.
        $locks = $this->takeHeldLocksOf( array( $key ) );
        if ( $locks )
        {
            // The entry is written: a lock that cannot be released (it expires with its TTL) must not switch the cache
            // off for the rest of the request, so this is logged and not run through call().
            try
            {
                $this->releaseLocks( $locks );
            }
            catch ( \Throwable $e )
            {
                $this->logError( "Valkey cache: the generation lock could not be released after a write (key prefix '" . $this->prefix
                                 . "'), it expires with its TTL: " . get_class( $e ) . ': ' . $e->getMessage() );
            }
        }

        if ( $this->useLocalCache )
        {
            $this->localCache[$key] = $content;
        }

        return true;
    }

    /**
     * Stores the output of a {valkey-block}, unless the kernel's cache guard refuses it: a block rendered while the
     * database failed the request may miss parts (a fetch that failed returns an empty list), and stored it would be
     * served for its whole lifetime after the database is healthy again. A refused block is shown once and not kept;
     * the generation lock this request holds for it is released, so other requests do not wait for its TTL.
     *
     * The guard is expCacheStoreGuard::allowStore() (Exponential 6.0.15, site.ini [DegradedRenderSettings]
     * StoreOnDatabaseError and RefuseEmptyCacheBlock). On a kernel without it, the block is always stored.
     *
     * @param mixed $cacheKeys    Cache key identifier.
     * @param string $content     The rendered block.
     * @param int|null $ttl       TTL in seconds, null uses DefaultTTL.
     * @param int   $subTreeExpiry Node id used as subtree expiry index.
     * @param int   $nodeExpiry    Node id used as node expiry index.
     * @return bool whether the block was stored
     */
    public function putBlock( $cacheKeys, $content, $ttl = null, $subTreeExpiry = 0, $nodeExpiry = 0 )
    {
        $this->forRequest();
        if ( !$this->enabled )
            return false;

        $key = $this->cacheKeysToKey( $cacheKeys );
        if ( self::storeAllowed( 'valkey-block ' . $key, 'template-block', $content ) )
            return $this->put( $cacheKeys, $content, $ttl, $subTreeExpiry, $nodeExpiry );

        $locks = $this->takeHeldLocksOf( array( $key ) );
        if ( $locks )
        {
            $this->call( 'unlock', function () use ( $locks ) {
                $this->releaseLocks( $locks );
                return true;
            }, false );
        }
        return false;
    }

    /**
     * Whether the kernel's cache guard lets $data be stored under $name (expCacheStoreGuard::allowStore()); true on a
     * kernel without the guard.
     *
     * @param string $name what is stored, for the warning the guard writes
     * @param string|false $scope the scope of the data ('template-block', ...)
     * @param mixed $data
     * @return bool
     */
    public static function storeAllowed( $name, $scope, $data )
    {
        if ( !class_exists( 'expCacheStoreGuard' ) )
            return true;
        return (bool) expCacheStoreGuard::allowStore( $name, $scope, $data );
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
        // an object kept from an earlier request (a persistent worker's copy of its warm-up) starts this one afresh
        $this->forRequest();
        if ( !$this->enabled )
            return false;

        $done = $this->call( 'purge', function () use ( $key ) {
            $this->deleteEntry( $key );
            return true;
        }, false );
        if ( !$done )
            $this->logError( "Valkey cache: not purged: key $key" );
        return $done;
    }

    /**
     * Deletes an entry, releases its lock when this request holds it (the lock of another request stays: that
     * request is still generating), and drops it from the local cache. Unguarded: call() wraps it.
     */
    private function deleteEntry( $key )
    {
        $this->redis->del( $key );
        $this->releaseLocks( $this->takeHeldLocksOf( array( $key ) ) );

        unset( $this->localCache[$key] );
    }

    /**
     * Purge all cache entries associated with a node id.
     */
    public function purgeByNode( $nodeID )
    {
        return $this->purgeIndexes( 'node', (int) $nodeID );
    }

    /**
     * Purge all cache entries associated with a subtree id.
     */
    public function purgeBySubTree( $subtreeID )
    {
        return $this->purgeIndexes( 'subtree', (int) $subtreeID );
    }

    /**
     * Purges the subtree indexes of $subTreeIDs and the node indexes of $nodeIDs, in every siteaccess of the
     * installation, in three pipelined round trips (take every index with RENAME, read the taken ones, unlink their
     * members and them) instead of three round trips per index. A forum post clears some hundred nodes and their
     * paths; one round trip per index and siteaccess made its publish wait more than two minutes. An index that
     * cannot be taken (missing: nothing to purge; in a pipeline phpredis answers an error reply with false) is
     * skipped. Same semantics as purgeIndex() otherwise. A purge that cannot be carried out is logged by every subtree
     * and node it would have purged, and returns false.
     */
    public function purgeIndexList( array $subTreeIDs, array $nodeIDs )
    {
        $this->resetLocalCache();
        $done = false;
        if ( $this->enabled )
        {
            $done = $this->call( 'purge list', function () use ( $subTreeIDs, $nodeIDs ) {
                $indexKeys = array();
                foreach ( $this->installationPrefixes() as $prefix )
                {
                    foreach ( $subTreeIDs as $id )
                        $indexKeys[] = $prefix . 'zidx:subtree:' . (int) $id;
                    foreach ( $nodeIDs as $id )
                        $indexKeys[] = $prefix . 'zidx:node:' . (int) $id;
                }
                $indexKeys = array_values( array_unique( $indexKeys ) );
                if ( !$indexKeys )
                    return true;
                $mode = $this->batchMode();
                $suffix = ':purge:' . bin2hex( random_bytes( 8 ) );

                $pipe = $this->redis->multi( $mode );
                foreach ( $indexKeys as $key )
                    $pipe->rename( $key, $key . $suffix );
                $renamed = $pipe->exec();
                if ( !is_array( $renamed ) || count( $renamed ) !== count( $indexKeys ) )
                    throw new RedisException( 'The pipeline did not complete' );
                $taken = array();
                foreach ( $indexKeys as $i => $key )
                    if ( $renamed[$i] === true )
                        $taken[] = $key . $suffix;
                // a missing index answers "no such key": nothing to purge; any other error reply (a read-only
                // replica, for one) is a failure, as in purgeIndex()
                if ( count( $taken ) !== count( $indexKeys ) )
                {
                    $error = (string) $this->redis->getLastError();
                    $this->redis->clearLastError();
                    if ( $error !== '' && stripos( $error, 'no such key' ) === false )
                        throw new RedisException( 'The indexes could not be taken: ' . $error );
                }
                if ( !$taken )
                    return true;

                $pipe = $this->redis->multi( $mode );
                foreach ( $taken as $key )
                    $pipe->zRangeByScore( $key, '-inf', '+inf' );
                $lists = $pipe->exec();
                $members = array();
                foreach ( (array) $lists as $list )
                    if ( is_array( $list ) )
                        foreach ( $list as $member )
                            $members[$member] = true;
                $members = array_keys( $members );

                $pipe = $this->redis->multi( $mode );
                $commands = 0;
                foreach ( array_chunk( $members, self::PURGE_BATCH ) as $batch )
                {
                    if ( $this->useLocalCache )
                        foreach ( $batch as $key )
                            unset( $this->localCache[$key] );
                    $pipe->unlink( $batch );
                    $commands++;
                }
                foreach ( array_chunk( $taken, self::PURGE_BATCH ) as $batch )
                {
                    $pipe->unlink( $batch );
                    $commands++;
                }
                $results = $pipe->exec();
                if ( !is_array( $results ) || count( $results ) !== $commands || in_array( false, $results, true ) )
                    throw new RedisException( 'The pipeline did not complete' );

                $this->releaseLocks( $this->takeHeldLocksOf( $members ) );
                return true;
            }, false );
        }
        if ( !$done )
        {
            $what = array();
            foreach ( $subTreeIDs as $id )
                $what[] = 'subtree ' . (int) $id;
            foreach ( $nodeIDs as $id )
                $what[] = 'node ' . (int) $id;
            $this->logError( 'Valkey cache: not purged: ' . implode( ', ', $what ) );
        }
        return $done;
    }

    /**
     * Purges the entries an index lists, in the index of every siteaccess of the installation (1.0.2.7), and the
     * indexes. A purge that cannot be carried out, because the cache is off or the server fails, is logged by what
     * was not purged, and returns false.
     */
    private function purgeIndexes( $kind, $id )
    {
        // 1.0.2.13: and every entry this process keeps in memory, also those an index no longer lists and those of a
        // prefetch, which is done again on the next read
        $this->resetLocalCache();
        $done = false;
        if ( $this->enabled )
        {
            $done = $this->call( "purge $kind", function () use ( $kind, $id ) {
                foreach ( $this->installationPrefixes() as $prefix )
                    $this->purgeIndex( $prefix . 'zidx:' . $kind . ':' . $id );
                return true;
            }, false );
        }
        if ( !$done )
            $this->logError( "Valkey cache: not purged: $kind $id" );
        return $done;
    }

    /**
     * Purges every entry an index lists, then the index. The index is taken first with RENAME, so an entry that a
     * concurrent request indexes while this runs lands in a fresh index and is purged by the next purge, instead of
     * being deleted unseen with the old one. Every member goes, also those the score calls expired: this host's clock
     * may run ahead of the server's, and deleting an expired key costs nothing. The keys are removed with UNLINK, a
     * batch of members per call, in one pipeline; generation locks of other requests are not touched. A purge that
     * fails after the take leaves the members only in the taken key, which expires with the entries; a later purge
     * does not see them (known limit, README). Unguarded: call() wraps it.
     */
    private function purgeIndex( $indexKey )
    {
        $taken = $indexKey . ':purge:' . bin2hex( random_bytes( 8 ) );
        // phpredis reports an error reply as false with the text in getLastError(), and only a lost connection as an
        // exception; RENAME of a missing key is an error reply too: no index, nothing to purge. Any other reply is a failure.
        try
        {
            $renamed = $this->redis->rename( $indexKey, $taken );
        }
        catch ( \Throwable $e )
        {
            if ( stripos( $e->getMessage(), 'no such key' ) !== false )
                return;
            throw $e;
        }
        if ( !$renamed )
        {
            $error = (string) $this->redis->getLastError();
            $this->redis->clearLastError();
            if ( stripos( $error, 'no such key' ) !== false )
                return;
            throw new RedisException( 'The index could not be taken: ' . $error );
        }

        $members = $this->redis->zRangeByScore( $taken, '-inf', '+inf' );
        if ( !is_array( $members ) )
            $members = array();

        $pipe = $this->redis->multi( $this->batchMode() );
        $commands = 0;
        foreach ( array_chunk( $members, self::PURGE_BATCH ) as $batch )
        {
            if ( $this->useLocalCache )
                foreach ( $batch as $key )
                    unset( $this->localCache[$key] );
            $pipe->unlink( $batch );
            $commands++;
        }
        $pipe->unlink( $taken );
        $commands++;

        $results = $pipe->exec();
        if ( !is_array( $results ) || count( $results ) !== $commands || in_array( false, $results, true ) )
            throw new RedisException( 'The pipeline did not complete' );

        // Locks stay with the requests generating those entries; only the locks this request holds are released.
        $this->releaseLocks( $this->takeHeldLocksOf( $members ) );
    }

    /**
     * Delete every key owned by this extension.
     */
    public function flush()
    {
        if ( !$this->enabled )
            return false;

        $this->resetLocalCache();

        return $this->call( 'flush', function () {
            foreach ( $this->installationPrefixes() as $prefix )
                self::deleteKeys( $this->redis, $prefix );
            return true;
        }, false );
    }

    public function clearAll()
    {
        return $this->flush();
    }

    /**
     * Deletes this installation's content view caches and {valkey-block} entries with their locks and node and
     * subtree indexes, and keeps the compiled INI arrays (the INI keys of sevenxValkeyINICache that share the key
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
        return $this->call( 'clear', function () {
            foreach ( $this->installationPrefixes() as $prefix )
                self::deleteKeys( $this->redis, $prefix, array( 'ini', 'inigen' ) );
            return true;
        }, false );
    }

    /**
     * The key prefixes of the view caches and cache-blocks of every siteaccess of this installation that keeps them in
     * the same Valkey database as this one: this siteaccess's own first, then those of site.ini [SiteAccessSettings]
     * AvailableSiteAccessList[] and RelatedSiteAccessList[], each from that siteaccess's own site.ini and
     * valkeycache.ini. A siteaccess whose settings cannot be read is left out with a warning. Each with both serializer
     * markers (markedPrefixes()): a clear or purge from a process without igbinary must reach the entries of one with it.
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
                        // without a database and site name, or without any hash (the bare KeyPrefix, under which the
                        // keys of every other installation on the server lie too), it is left out (null)
                        'prefix' => $this->prefixOfSettings( $valkeyIni, $siteIni, true ),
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
        $own = substr( $this->prefix, 0, -strlen( $this->serializerMarker . ':' ) );
        $this->installationPrefixes = self::markedPrefixes(
            self::prefixesOnServer( $own, $this->host . ':' . $this->port . '/' . $this->db, $others,
                                    $this->databaseOf( eZINI::instance( 'site.ini' ) ) ),
            $this->serializerMarker );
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
     * The key prefix of a siteaccess from its valkeycache.ini and site.ini, without the serializer marker: KeyPrefix,
     * then the InstallationHash (with auto, installationHash() of its database server, port and name, its site name and
     * the installation root), ending in ':'.
     *
     * @param eZINI $valkeyIni
     * @param eZINI $siteIni
     * @param bool $requireName true: null for a siteaccess without a database and site name, and for a prefix without
     *                          an installation hash (InstallationHash empty)
     * @return string|null
     */
    private function prefixOfSettings( $valkeyIni, $siteIni, $requireName = false )
    {
        $installationHash = $this->iniString( $valkeyIni, 'ValkeyCacheSettings', 'InstallationHash', 'auto' );
        if ( $installationHash === 'auto' )
        {
            $database = trim( (string) $this->iniValue( $siteIni, 'DatabaseSettings', 'Database', '' ) );
            $siteName = trim( (string) $this->iniValue( $siteIni, 'SiteSettings', 'SiteName', '' ) );
            if ( $requireName && $database === '' && $siteName === '' )
                return null;
            $installationHash = self::installationHash( $this->iniValue( $siteIni, 'DatabaseSettings', 'Server', '' ),
                                                        $this->iniValue( $siteIni, 'DatabaseSettings', 'Port', '' ),
                                                        $database, $siteName, eZSys::rootDir() );
        }
        if ( $requireName && trim( (string) $installationHash ) === '' )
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
     * The installation hash of InstallationHash=auto (pure): the first 12 hex digits of the SHA-256 of
     * "<database server>|<port>|<database>|<site name>|<installation root>". Not the host name: every web host and the
     * CLI of one installation share the keys, and two installations differ unless all five are equal.
     *
     * @param string $server
     * @param string $port
     * @param string $database
     * @param string $siteName
     * @param string $root
     * @return string
     */
    public static function installationHash( $server, $port, $database, $siteName, $root )
    {
        $seed = implode( '|', array_map( function ( $part ) { return trim( (string) $part ); },
                                         array( $server, $port, $database, $siteName, $root ) ) );
        // SHA-256 (not bcrypt): a cache key must be deterministic and fast
        return substr( hash( 'sha256', $seed ), 0, 12 );
    }

    /**
     * The serializer marker of the key prefix (pure): 'i' for igbinary (Redis::SERIALIZER_IGBINARY, 2), 'p' for any
     * other. Written as values: a constant of Redis is a fatal error where the PHP redis extension is missing.
     *
     * @param int $serializer
     * @return string
     */
    public static function serializerMarker( $serializer )
    {
        return (int) $serializer === 2 ? 'i' : 'p';
    }

    /**
     * Key prefixes without a marker, each with both serializer markers (pure): the first with $own first, then the
     * other, then those of the others, each once.
     *
     * @param string[] $prefixes ending in ':', the own first
     * @param string $own the marker of this process
     * @return string[]
     */
    public static function markedPrefixes( array $prefixes, $own )
    {
        $marked = array();
        foreach ( array_values( $prefixes ) as $i => $prefix )
        {
            $markers = $i === 0 ? array( $own, $own === 'i' ? 'p' : 'i' ) : array( 'i', 'p' );
            foreach ( $markers as $marker )
                $marked[$prefix . $marker . ':'] = true;
        }
        return array_keys( $marked );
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
        if ( self::isCluster( $redis ) )
        {
            // the installation's keys share one slot: scan the primaries for the tagged prefix
            $prefix = self::clusterPrefix( $prefix );
            foreach ( $redis->_masters() as $node )
                $deleted += self::deleteKeysOn( $redis, $prefix, $keep, $node );
            return $deleted;
        }
        return self::deleteKeysOn( $redis, $prefix, $keep, null );
    }

    /** deleteKeys() on one server, or on one node of a cluster */
    private static function deleteKeysOn( $redis, $prefix, array $keep, $node )
    {
        $deleted = 0;
        $iterator = null;
        $pattern = str_replace( array( '\\', '*', '?', '[', '{', '}' ), array( '\\\\', '\\*', '\\?', '\\[', '{', '}' ), $prefix ) . '*';
        do
        {
            $keys = $node === null ? $redis->scan( $iterator, $pattern, 1000 ) : $redis->scan( $iterator, $node, $pattern, 1000 );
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
        // an object kept from an earlier request (a persistent worker's copy of its warm-up) starts this one afresh
        $this->forRequest();
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $nodeID = (int) $nodeID;
        if ( !$nodeID )
            return false;

        $this->prefetchedNodes[$nodeID] = true;
        $indexKey = $this->nodeIndexKey( $nodeID );
        // 1.0.2.4: only a small index is prefetched. An index lists every variant of every block of the node (one per
        // user, address, siteaccess) that has not expired: on se7enx.com an MGET of 2 300 keys, some
        // megabytes, blocked Valkey for 20 ms and more to serve one block.
        return $this->prefetchIndex( $indexKey );
    }

    /** Reads a small index and its entries into the local cache; false when the server failed. */
    private function prefetchIndex( $indexKey )
    {
        if ( !$this->useLocalCache )
            return true;
        return $this->call( 'prefetch', function () use ( $indexKey ) {
            $reader = $this->reader();
            // One member more than allowed is enough to tell that the index is too large
            $keys = $reader->zRangeByScore( $indexKey, (string) $this->now(), '+inf',
                                            array( 'limit' => array( 0, max( 0, (int) $this->prefetchMaxKeys ) + 1 ) ) );
            if ( !is_array( $keys ) || !self::shouldPrefetch( count( $keys ), $this->prefetchMaxKeys ) )
                return true;

            $values = $reader->mGet( $keys );
            foreach ( $keys as $i => $key )
            {
                // 1.0.2.13: a key that has expired is not kept as false: get() then reads it and takes the lock
                if ( is_array( $values ) && isset( $values[$i] ) && $values[$i] !== false )
                    $this->localCache[$key] = $values[$i];
            }
            return true;
        }, false );
    }

    /**
     * Prefetch every cache entry indexed by a subtree id using a single MGET call.
     */
    public function prefetchBySubTree( $subtreeID )
    {
        // an object kept from an earlier request (a persistent worker's copy of its warm-up) starts this one afresh
        $this->forRequest();
        if ( !$this->enabled )
            return false;

        $this->forRequest();
        $subtreeID = (int) $subtreeID;
        if ( !$subtreeID )
            return false;

        $this->prefetchedSubtrees[$subtreeID] = true;
        $indexKey = $this->subtreeIndexKey( $subtreeID );
        // 1.0.2.4: only a small index is prefetched. An index lists every variant of every block of the node (one per
        // user, address, siteaccess) that has not expired: on se7enx.com an MGET of 2 300 keys, some
        // megabytes, blocked Valkey for 20 ms and more to serve one block.
        return $this->prefetchIndex( $indexKey );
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

    private function lockKey( $key )
    {
        return $key . ':lock';
    }

    // Sorted sets; the plain sets of earlier versions (idx:node:, idx:subtree:) are no longer read and expire on their own
    private function nodeIndexKey( $nodeID )
    {
        return $this->prefix . 'zidx:node:' . $nodeID;
    }

    private function subtreeIndexKey( $subtreeID )
    {
        return $this->prefix . 'zidx:subtree:' . $subtreeID;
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

    /** @return bool whether a connection is a cluster connection (RedisCluster) */
    public static function isCluster( $redis )
    {
        return class_exists( 'RedisCluster', false ) && $redis instanceof RedisCluster;
    }

    /**
     * The key prefix of cluster mode (pure): the installation part as one hash tag, "sevenx_valkey_cache:abc:" becomes
     * "{sevenx_valkey_cache:abc}:". A prefix that already starts with a tag is kept.
     *
     * @param string $prefix
     * @return string
     */
    public static function clusterPrefix( $prefix )
    {
        $prefix = (string) $prefix;
        if ( $prefix === '' || $prefix[0] === '{' )
            return $prefix;
        return '{' . rtrim( $prefix, ':' ) . '}:';
    }

    /**
     * How several commands go out together: a pipeline on one server; on a cluster a MULTI transaction, which php-redis
     * sends to the node of the (single) slot of the installation's keys.
     *
     * @return int
     */
    private function batchMode()
    {
        // the values of Redis::MULTI (1) and Redis::PIPELINE (2), written as literals: naming a constant of Redis is an
        // Error where the redis extension is absent (the kernel-free tests)
        return self::isCluster( $this->redis ) ? 1 : 2;
    }

    /**
     * A connection from sevenx_valkey's connection layer (TLS, ACL user, password from the environment) when
     * valkey.ini [ValkeySettings] configures it (Host, Seeds or Mode), else null and the caller connects as before with
     * the keys of valkeycache.ini. Cluster mode gives null too: the block and INI caches use multi-key commands and
     * pipelines that one slot cannot hold; in cluster mode the caches go through sevenxValkeyClusterFileHandler, which
     * keeps every command on one key. Redmine #16915.
     *
     * @return Redis|object|null
     * @throws RuntimeException when the layer is configured but cannot connect
     */
    public static function layerConnection()
    {
        // the layer reads valkey.ini through eZINI: never while settings are being loaded (the INI cache keeps its
        // own valkeycache.ini connection for that reason)
        static $resolving = false;
        if ( $resolving )
            return null;
        $resolving = true;
        try
        {
            return self::openLayerConnection();
        }
        finally
        {
            $resolving = false;
        }
    }

    /** @see layerConnection() */
    private static function openLayerConnection()
    {
        if ( !class_exists( 'sevenxValkeyConnection' ) || !class_exists( 'sevenxValkey' ) || !method_exists( 'sevenxValkey', 'usesConnectionLayer' )
             || !sevenxValkey::usesConnectionLayer() )
            return null;
        $settings = sevenxValkeyConnection::settings();
        $redis = sevenxValkeyConnection::open( 'write' );
        if ( $redis === null )
            throw new RuntimeException( 'cannot connect to ' . sevenxValkeyConnection::address( $settings ) );
        return $redis;
    }

    /**
     * Opens a connection with a bounded connect time and read time, so a server that accepts no packets costs a
     * request at most the connect timeout (the caller then continues without the cache) and a stalled reply at most
     * the read timeout.
     *
     * @param object $redis a Redis connection (or a stand-in)
     * @param string $host
     * @param int $port
     * @param bool $persistent use pconnect()
     * @param float $connectTimeout seconds
     * @param float $readTimeout seconds
     * @throws Exception whatever the connection throws
     */
    public static function connectTo( $redis, $host, $port, $persistent, $connectTimeout, $readTimeout )
    {
        if ( $persistent )
            $redis->pconnect( $host, $port, (float)$connectTimeout );
        else
            $redis->connect( $host, $port, (float)$connectTimeout );
        // Redis::OPT_READ_TIMEOUT is 3 in phpredis; written as a value where the class constant may not exist
        $option = defined( 'Redis::OPT_READ_TIMEOUT' ) ? constant( 'Redis::OPT_READ_TIMEOUT' ) : 3;
        $redis->setOption( $option, (float)$readTimeout );
    }

    /**
     * A timeout setting in seconds: a positive number as a float, anything else (empty, text, zero, negative) the default.
     *
     * @param mixed $value
     * @param float $default
     * @return float
     */
    public static function timeoutSetting( $value, $default )
    {
        if ( is_array( $value ) )
            $value = reset( $value );
        if ( is_numeric( $value ) && (float)$value > 0 )
            return (float)$value;
        return (float)$default;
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
