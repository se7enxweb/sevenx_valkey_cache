<?php
/**
 * File containing the sevenxValkeyClusterFileHandler class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package sevenx_valkey_cache
 */

/**
 * A cluster file handler for cache paths that keeps every cache entry in Valkey, shared by every server or function
 * instance, with a local copy on each instance for the callers that include or read a file path. Meant as the
 * CacheHandler of the kernel's expDispatchClusterFileHandler (stored files stay with the StorageHandler):
 *
 *   file.ini
 *   [ClusteringSettings]
 *   FileHandler=expDispatchClusterFileHandler
 *   [DispatchClusteringSettings]
 *   CacheHandler=sevenxValkeyClusterFileHandler
 *   StorageHandler=eZDFSFileHandler
 *
 * How it works (OpenSpec add-valkey-cache-serverless, D3 and D5):
 *
 * - Entry: a hash with data, mtime, size and datatype under <prefix><generation>:f:{<path>}, with the lifetime
 *   valkeycache.ini [ValkeyCacheSettings] FileTTL (default 7 days), renewed on every write.
 * - Local copy: the file at its own path below the (writable) var directory. Before the local file is used it is
 *   compared with the entry (HMGET mtime size): a missing entry removes the copy, another mtime replaces it. A copy
 *   is written under a temporary name and renamed, with the entry's mtime.
 * - Directory index: a set per directory with the file names, so a node's view cache clear (fileDeleteByDirList) and
 *   a wildcard in the last segment delete exactly their entries; any other pattern switches the generation.
 * - Locks: SET NX PX with a token, released by compare-and-delete. While one instance regenerates an expired entry,
 *   the others serve the expired one (hasStaleCacheSupport() is true); without one they follow
 *   [ClusteringSettings] NonExistantStaleCacheHandling.
 * - Clear all: the generation number <prefix>gen is raised; old entries become unreachable at once and run out by
 *   their lifetime. No key is scanned.
 * - Valkey down: the handler works on the local files only (as eZFSFileHandler) and logs once per request.
 *
 * Redmine #16915.
 *
 * @since 1.0.2.16
 * @package sevenx_valkey_cache
 */
class sevenxValkeyClusterFileHandler extends eZFSFileHandler
{
    /** Default lifetime of an entry: 7 days */
    const DEFAULT_TTL = 604800;

    /** @var Redis|RedisCluster|object|null|false the connection of the request; false: down */
    protected static $redis = null;

    /** @var array|null prefix, generation, ttl, lockTtl of the request */
    protected static $state = null;

    /** @var string|null the request the state belongs to */
    protected static $stateRequest = null;

    /**
     * Test seam: a connection object to use instead of sevenxValkeyConnection.
     * @var object|null
     */
    public static $connection = null;

    /** @var string|null the token of the lock this instance holds */
    protected $lockToken = null;

    /** Forgets the connection and the state (tests, a persistent worker between requests) */
    public static function resetState()
    {
        self::$redis = null;
        self::$state = null;
        self::$stateRequest = null;
    }

    /**
     * Closes the connection, for a process that is about to fork (eZClusterFileHandler::preFork(), the Velocity
     * warm-up): each forked process opens its own on its next use.
     */
    public function disconnect()
    {
        if ( is_object( self::$redis ) && method_exists( self::$redis, 'close' ) )
        {
            try
            {
                self::$redis->close();
            }
            catch ( Throwable $e )
            {
                // the server had already closed it
            }
        }
        self::resetState();
    }

    /** @return object|null the connection, null when Valkey cannot be reached in this request */
    public static function redis()
    {
        self::state();
        return self::$redis ?: null;
    }

    /**
     * The prefix, generation and lifetimes of this request (the generation is read once per request).
     *
     * @return array
     */
    public static function state()
    {
        $request = class_exists( 'eZExecution' ) && method_exists( 'eZExecution', 'requestKey' ) ? (string)eZExecution::requestKey() : 'cli';
        if ( self::$state !== null && self::$stateRequest === $request )
            return self::$state;
        self::$stateRequest = $request;
        $ini = eZINI::instance( 'valkeycache.ini' );
        $get = function ( $name, $default ) use ( $ini ) {
            return $ini->hasVariable( 'ValkeyCacheSettings', $name ) ? $ini->variable( 'ValkeyCacheSettings', $name ) : $default;
        };
        $site = eZINI::instance();
        $hash = self::fileHandlerHash(
            (string)$get( 'FileHandlerHash', 'auto' ),
            (string)$get( 'InstallationHash', 'auto' ),
            $site->hasVariable( 'DatabaseSettings', 'Database' ) ? (string)$site->variable( 'DatabaseSettings', 'Database' ) : '',
            $site->hasVariable( 'FileSettings', 'VarDir' ) ? (string)$site->variable( 'FileSettings', 'VarDir' ) : ''
        );
        $prefix = sevenxValkeyCacheBlock::keyPrefix( (string)$get( 'KeyPrefix', 'sevenx_valkey_cache:' ), $hash ) . 'fh:';
        $state = array(
            'prefix' => $prefix,
            'generation' => 0,
            'ttl' => max( 60, (int)$get( 'FileTTL', self::DEFAULT_TTL ) ),
            'lockTtl' => max( 1, (int)$get( 'LockTTL', 30 ) ),
        );
        if ( self::$redis === null || self::$redis === false )
        {
            if ( self::$connection !== null )
                self::$redis = self::$connection;
            elseif ( class_exists( 'sevenxValkeyConnection' ) )
                self::$redis = sevenxValkeyConnection::open( 'write' ) ?: false;
            else
                self::$redis = false;
        }
        if ( self::$redis )
        {
            try
            {
                $state['generation'] = (int)self::$redis->get( $prefix . 'gen' );
            }
            catch ( Exception $e )
            {
                self::down( $e );
            }
        }
        self::$state = $state;
        return $state;
    }

    /**
     * The hash of the file handler's keys and of the expiry store (pure). The caches and expiry timestamps of a cluster
     * file handler belong to the installation, as its var directory does: every siteaccess, every host and every node
     * must read and invalidate the same entries. InstallationHash=auto takes the site name (one per siteaccess), the
     * installation root (one per document root) and the database host (one per node when nodes reach the database
     * through different addresses), so it cannot be used here. In order: FileHandlerHash when set, a fixed
     * InstallationHash, else the hash of the database name and the var directory.
     *
     * @param string $fileHandlerHash valkeycache.ini [ValkeyCacheSettings] FileHandlerHash ('auto' or empty: derived)
     * @param string $installationHash valkeycache.ini [ValkeyCacheSettings] InstallationHash
     * @param string $database site.ini [DatabaseSettings] Database
     * @param string $varDir site.ini [FileSettings] VarDir
     * @return string
     */
    public static function fileHandlerHash( $fileHandlerHash, $installationHash, $database, $varDir )
    {
        $fileHandlerHash = trim( (string)$fileHandlerHash );
        if ( $fileHandlerHash !== '' && $fileHandlerHash !== 'auto' )
            return $fileHandlerHash;
        $installationHash = trim( (string)$installationHash );
        if ( $installationHash !== '' && $installationHash !== 'auto' )
            return $installationHash;
        return sevenxValkeyCacheBlock::installationHash( '', '', $database, '', trim( (string)$varDir, '/' ) );
    }

    /** Marks Valkey down for the request and logs once */
    protected static function down( $e )
    {
        if ( self::$redis !== false && class_exists( 'eZDebug' ) )
            eZDebug::writeError( 'Valkey cache store unavailable, working on local files only: ' . get_class( $e ) . ' ' . $e->getMessage(), __CLASS__ );
        self::$redis = false;
        if ( class_exists( 'sevenxValkeyConnection' ) )
            sevenxValkeyConnection::markDown( 'write' );
    }

    /** @return string the path as a key part: without "./" and leading slashes */
    protected static function normalize( $path )
    {
        $path = str_replace( '\\', '/', (string)$path );
        while ( strpos( $path, './' ) === 0 )
            $path = substr( $path, 2 );
        return ltrim( $path, '/' );
    }

    /** @return string the key of an entry; the hash tag keeps entry and lock in one cluster slot */
    public static function entryKey( $path )
    {
        $s = self::state();
        return $s['prefix'] . $s['generation'] . ':f:{' . self::normalize( $path ) . '}';
    }

    /** @return string the lock key of an entry, in the entry's slot */
    public static function lockKey( $path )
    {
        $s = self::state();
        return $s['prefix'] . $s['generation'] . ':l:{' . self::normalize( $path ) . '}';
    }

    /** @return string the index key of a directory */
    public static function dirKey( $dir )
    {
        $s = self::state();
        return $s['prefix'] . $s['generation'] . ':d:{' . trim( self::normalize( $dir ), '/' ) . '}';
    }

    /**
     * Raises the generation: every entry written before becomes unreachable at once, on every instance.
     *
     * @return int|false the new generation
     */
    public static function clearAll()
    {
        $s = self::state();
        $redis = self::redis();
        if ( !$redis )
            return false;
        try
        {
            $generation = (int)$redis->incr( $s['prefix'] . 'gen' );
            self::$state['generation'] = $generation;
            return $generation;
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return false;
        }
    }

    /**
     * Removes the entries, indexes and locks of every generation before the current one (they are unreachable since
     * the clear that raised the generation and would otherwise run out by their lifetime). Scans the key space, so it
     * runs from the command line (ezvalkeycacheclear.php --purge-old), on every primary in cluster mode.
     *
     * @param bool $dryRun count only
     * @return int|false the number of keys removed (or found), false without Valkey
     */
    public static function purgeOldGenerations( $dryRun = false )
    {
        $redis = self::redis();
        if ( !$redis )
            return false;
        $s = self::state();
        $current = (int)$s['generation'];
        $pattern = $s['prefix'] . '*';
        $count = 0;
        $nodes = $redis instanceof RedisCluster ? $redis->_masters() : array( null );
        try
        {
            foreach ( $nodes as $node )
            {
                $cursor = null;
                do
                {
                    $keys = $node === null ? $redis->scan( $cursor, $pattern, 1000 ) : $redis->scan( $cursor, $node, $pattern, 1000 );
                    $old = array();
                    foreach ( (array)$keys as $key )
                    {
                        $rest = substr( $key, strlen( $s['prefix'] ) );
                        if ( preg_match( '/^(\d+):[fld]:/', $rest, $m ) && (int)$m[1] < $current )
                            $old[] = $key;
                    }
                    $count += count( $old );
                    if ( !$dryRun )
                    {
                        foreach ( $old as $key )
                            $redis->unlink( $key );
                    }
                }
                while ( $cursor );
            }
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return false;
        }
        return $count;
    }

    // ---- the store ----

    /**
     * Stores the local file $path in Valkey (data, mtime, size, datatype) and adds it to its directory index.
     */
    protected static function push( $path, $datatype = false )
    {
        $redis = self::redis();
        if ( !$redis )
            return false;
        clearstatcache( true, $path );
        $data = @file_get_contents( $path );
        if ( $data === false )
            return false;
        $mtime = filemtime( $path );
        $s = self::state();
        try
        {
            $key = self::entryKey( $path );
            $redis->hMSet( $key, array( 'data' => $data, 'mtime' => (string)$mtime, 'size' => (string)strlen( $data ),
                                        'datatype' => (string)( $datatype ?: '' ) ) );
            $redis->expire( $key, $s['ttl'] );
            $norm = self::normalize( $path );
            $dirKey = self::dirKey( dirname( $norm ) );
            $redis->sAdd( $dirKey, basename( $norm ) );
            $redis->expire( $dirKey, $s['ttl'] );
            return true;
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return false;
        }
    }

    /**
     * Makes the local copy of $path match the entry: removes it when there is no entry, (re)writes it when the entry's
     * mtime differs. Without Valkey the local file is left as it is.
     *
     * @return array|null the entry's mtime and size, null without an entry (or without Valkey)
     */
    protected static function pull( $path )
    {
        $redis = self::redis();
        if ( !$redis )
            return file_exists( $path ) ? array( 'mtime' => filemtime( $path ), 'size' => filesize( $path ) ) : null;
        try
        {
            $key = self::entryKey( $path );
            $meta = $redis->hMGet( $key, array( 'mtime', 'size' ) );
            if ( !is_array( $meta ) || $meta['mtime'] === false || $meta['mtime'] === null )
            {
                if ( file_exists( $path ) )
                    @unlink( $path );
                return null;
            }
            $mtime = (int)$meta['mtime'];
            clearstatcache( true, $path );
            if ( !file_exists( $path ) || filemtime( $path ) !== $mtime || filesize( $path ) !== (int)$meta['size'] )
            {
                $data = $redis->hGet( $key, 'data' );
                if ( $data === false )
                    return null;
                self::writeLocal( $path, $data, $mtime );
            }
            return array( 'mtime' => $mtime, 'size' => (int)$meta['size'] );
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return file_exists( $path ) ? array( 'mtime' => filemtime( $path ), 'size' => filesize( $path ) ) : null;
        }
    }

    /** Writes a local copy under a temporary name, renames it into place and gives it $mtime */
    protected static function writeLocal( $path, $data, $mtime )
    {
        $dir = dirname( $path );
        if ( !is_dir( $dir ) )
            eZDir::mkdir( $dir, false, true );
        $tmp = $dir . '/.' . basename( $path ) . '.vk' . getmypid() . bin2hex( random_bytes( 3 ) );
        if ( file_put_contents( $tmp, $data ) === false )
            return false;
        @touch( $tmp, $mtime );
        if ( !@rename( $tmp, $path ) )
        {
            @unlink( $tmp );
            return false;
        }
        if ( function_exists( 'opcache_invalidate' ) )
            @opcache_invalidate( $path, true );
        return true;
    }

    /** Removes entries (and their index members) of the given paths */
    protected static function forget( array $paths )
    {
        $redis = self::redis();
        if ( !$redis || !$paths )
            return;
        try
        {
            foreach ( $paths as $path )
            {
                $norm = self::normalize( $path );
                $redis->del( self::entryKey( $norm ) );
                $redis->sRem( self::dirKey( dirname( $norm ) ), basename( $norm ) );
            }
        }
        catch ( Exception $e )
        {
            self::down( $e );
        }
    }

    // ---- reads ----

    function loadMetaData( $force = false )
    {
        self::pull( $this->filePath );
        return parent::loadMetaData( $force );
    }

    function fileFetch( $filePath )
    {
        self::pull( $filePath );
        return parent::fileFetch( $filePath );
    }

    function fetch( $noLocalCache = false )
    {
        self::pull( $this->filePath );
        return parent::fetch( $noLocalCache );
    }

    function fetchUnique()
    {
        self::pull( $this->filePath );
        return parent::fetchUnique();
    }

    function fileFetchContents( $filePath )
    {
        self::pull( $filePath );
        return parent::fileFetchContents( $filePath );
    }

    function fetchContents()
    {
        self::pull( $this->filePath );
        return parent::fetchContents();
    }

    function processFile( $callback, $expiry = false, $extraData = null )
    {
        self::pull( $this->filePath );
        return parent::processFile( $callback, $expiry, $extraData );
    }

    function fileExists( $path )
    {
        return self::pull( $path ) !== null;
    }

    function exists()
    {
        return self::pull( $this->filePath ) !== null;
    }

    public function isExpired( $expiry, $curtime, $ttl )
    {
        self::pull( $this->filePath );
        return parent::isExpired( $expiry, $curtime, $ttl );
    }

    // ---- writes ----

    function fileStore( $filePath, $scope = false, $delete = false, $datatype = false )
    {
        self::push( $filePath, $datatype );
        return parent::fileStore( $filePath, $scope, $delete, $datatype );
    }

    function fileStoreContents( $filePath, $contents, $scope = false, $datatype = false )
    {
        $result = parent::fileStoreContents( $filePath, $contents, $scope, $datatype );
        self::push( $filePath, $datatype );
        return $result;
    }

    function storeContents( $contents, $scope = false, $datatype = false, $storeLocally = false )
    {
        $result = parent::storeContents( $contents, $scope, $datatype, $storeLocally );
        self::push( $this->filePath, $datatype );
        return $result;
    }

    function storeCache( $fileData, $storeCache = true )
    {
        $result = parent::storeCache( $fileData, $storeCache );
        $store = $storeCache && !( is_array( $fileData ) && isset( $fileData['store'] ) && !$fileData['store'] );
        // What the kernel refused to store (rendered while the database failed the request, or a blank cache-block,
        // expCacheStoreGuard) is not pushed either: the local file is then the previous copy, not this output.
        if ( $store && !self::storeAllowedFor( $this->filePath, $fileData ) )
            $store = false;
        if ( $store && file_exists( $this->filePath ) )
            self::push( $this->filePath, is_array( $fileData ) && isset( $fileData['datatype'] ) ? $fileData['datatype'] : false );
        $this->releaseLock();
        return $result;
    }

    /**
     * Whether the kernel's cache guard lets the data a storeCache() callback returned be stored for $path
     * (expCacheStoreGuard::allowStore(), asked with what the kernel's own handler asks it); true on a kernel without
     * the guard, and when there is no data.
     *
     * @param string $path
     * @param mixed $fileData what the write callback returned
     * @return bool
     */
    public static function storeAllowedFor( $path, $fileData )
    {
        if ( !is_array( $fileData ) || !class_exists( 'expCacheStoreGuard' ) )
            return true;
        $data = isset( $fileData['binarydata'] ) ? $fileData['binarydata'] : ( isset( $fileData['content'] ) ? $fileData['content'] : null );
        if ( $data === null )
            return true;
        $scope = isset( $fileData['scope'] ) ? $fileData['scope'] : false;
        return (bool) expCacheStoreGuard::allowStore( $path, $scope, $data );
    }

    function fileCopy( $srcPath, $dstPath )
    {
        self::pull( $srcPath );
        $result = parent::fileCopy( $srcPath, $dstPath );
        self::push( $dstPath );
        return $result;
    }

    function fileLinkCopy( $srcPath, $dstPath, $symLink )
    {
        return $this->fileCopy( $srcPath, $dstPath );
    }

    function fileMove( $srcPath, $dstPath )
    {
        self::pull( $srcPath );
        $result = parent::fileMove( $srcPath, $dstPath );
        self::push( $dstPath );
        self::forget( array( $srcPath ) );
        return $result;
    }

    function move( $dstPath )
    {
        $src = $this->filePath;
        self::pull( $src );
        $result = parent::move( $dstPath );
        self::push( $dstPath );
        self::forget( array( $src ) );
        return $result;
    }

    // ---- deletes ----

    function delete()
    {
        self::forget( array( $this->filePath ) );
        return parent::delete();
    }

    function fileDelete( $path, $fnamePart = false )
    {
        if ( $fnamePart === false )
        {
            // a file: its entry; a directory (no entry of its own): the generation, which may clear more, never less
            $redis = self::redis();
            try
            {
                if ( $redis && !$redis->exists( self::entryKey( $path ) ) )
                    self::clearAll();
                else
                    self::forget( array( $path ) );
            }
            catch ( Exception $e )
            {
                self::down( $e );
            }
        }
        else
        {
            $this->forgetByIndex( $path, function ( $name ) use ( $fnamePart ) {
                return strpos( $name, $fnamePart ) === 0;
            }, true );
        }
        return parent::fileDelete( $path, $fnamePart );
    }

    /**
     * A wildcard only in the last segment deletes the matching names of the directory index; any other pattern
     * raises the generation (it may clear more than asked, never less).
     */
    function fileDeleteByWildcard( $wildcard )
    {
        $norm = self::normalize( $wildcard );
        $dir = dirname( $norm );
        if ( strcspn( $dir, '*?[{' ) === strlen( $dir ) )
        {
            $pattern = basename( $norm );
            $this->forgetByIndex( $dir, function ( $name ) use ( $pattern ) {
                return fnmatch( $pattern, $name );
            } );
        }
        else
        {
            self::clearAll();
        }
        return parent::fileDeleteByWildcard( $wildcard );
    }

    /**
     * The node view cache clear: names in <commonPath>/<dir>/ that start with $commonSuffix.
     */
    function fileDeleteByDirList( $dirList, $commonPath, $commonSuffix )
    {
        foreach ( (array)$dirList as $dir )
        {
            $this->forgetByIndex( $commonPath . '/' . $dir, function ( $name ) use ( $commonSuffix ) {
                return $commonSuffix === '' || strpos( $name, $commonSuffix ) === 0;
            } );
        }
        return parent::fileDeleteByDirList( $dirList, $commonPath, $commonSuffix );
    }

    /**
     * Deletes the entries of a directory index whose names $match accepts.
     *
     * @param string $dir
     * @param callable $match function( $name ): bool
     * @param bool $orPrefix also when the directory is a prefix of a file name (fileDelete with $fnamePart)
     */
    protected function forgetByIndex( $dir, $match, $orPrefix = false )
    {
        $redis = self::redis();
        if ( !$redis )
            return;
        try
        {
            $dir = trim( self::normalize( $dir ), '/' );
            $names = $redis->sMembers( self::dirKey( $dir ) );
            $paths = array();
            foreach ( (array)$names as $name )
            {
                if ( call_user_func( $match, $name ) )
                    $paths[] = $dir . '/' . $name;
            }
            self::forget( $paths );
        }
        catch ( Exception $e )
        {
            self::down( $e );
        }
    }

    // ---- locks and stale entries ----

    /**
     * Takes the generation lock in Valkey (SET NX PX with a token). While another instance holds it, waits up to the
     * lock lifetime; the lock ends by itself when its holder died.
     */
    function _exclusiveLock( $fname = false )
    {
        $redis = self::redis();
        if ( !$redis )
            return parent::_exclusiveLock( $fname );
        $s = self::state();
        $token = bin2hex( random_bytes( 8 ) );
        $deadline = microtime( true ) + $s['lockTtl'];
        try
        {
            while ( true )
            {
                if ( $redis->set( self::lockKey( $this->filePath ), $token, array( 'nx', 'px' => $s['lockTtl'] * 1000 ) ) )
                {
                    $this->lockToken = $token;
                    return true;
                }
                if ( microtime( true ) >= $deadline )
                    return false;
                usleep( 100000 );
            }
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return parent::_exclusiveLock( $fname );
        }
    }

    function _freeExclusiveLock( $fname = false )
    {
        if ( $this->lockToken === null )
            return parent::_freeExclusiveLock( $fname );
        $this->releaseLock();
        return true;
    }

    /** Releases the lock this instance holds, only if it is still its own (compare and delete) */
    protected function releaseLock()
    {
        if ( $this->lockToken === null )
            return;
        $redis = self::redis();
        $token = $this->lockToken;
        $this->lockToken = null;
        if ( !$redis )
            return;
        try
        {
            $redis->eval( "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                          array( self::lockKey( $this->filePath ), $token ), 1 );
        }
        catch ( Exception $e )
        {
            self::down( $e );
        }
    }

    /** @return bool whether another instance holds the generation lock of $path */
    public static function isLocked( $path )
    {
        $redis = self::redis();
        if ( !$redis )
            return false;
        try
        {
            return (bool)$redis->exists( self::lockKey( $path ) );
        }
        catch ( Exception $e )
        {
            self::down( $e );
            return false;
        }
    }

    /**
     * As eZFSFileHandler::processCache(), and while another instance regenerates an expired entry, the expired local
     * copy is served instead of waiting.
     */
    function processCache( $retrieveCallback, $generateCallback = null, $ttl = null, $expiry = null, $extraData = null )
    {
        $local = self::pull( $this->filePath );
        if ( $local !== null && $retrieveCallback !== null && self::isLocked( $this->filePath )
             && $this->isExpired( $expiry === null || $expiry < 0 ? null : $expiry, time(), $ttl === null || $ttl < 0 ? null : $ttl ) )
        {
            $args = array( $this->filePath, $local['mtime'] );
            if ( $extraData !== null )
                $args[] = $extraData;
            $stale = call_user_func_array( $retrieveCallback, $args );
            if ( !( $stale instanceof eZClusterFileFailure ) )
                return $stale;
        }
        try
        {
            return parent::processCache( $retrieveCallback, $generateCallback, $ttl, $expiry, $extraData );
        }
        finally
        {
            $this->releaseLock();
        }
    }

    public function startCacheGeneration()
    {
        return $this->_exclusiveLock( $this->filePath ) ? true : time() + self::state()['lockTtl'];
    }

    public function endCacheGeneration( $rename = true )
    {
        if ( file_exists( $this->filePath ) )
            self::push( $this->filePath );
        $this->releaseLock();
        return true;
    }

    public function abortCacheGeneration()
    {
        $this->releaseLock();
    }

    public function hasStaleCacheSupport()
    {
        return self::redis() !== null;
    }

    public function requiresPurge()
    {
        return false;
    }
}
