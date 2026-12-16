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
  \class sevenxValkeyINICache sevenxvalkeyinicache.php
  \brief Redis/Valkey backend for eZINI compiled cache files.

  eZINI normally writes compiled INI arrays to disk as PHP files and includes
  them on subsequent requests. This class stores the same array in Redis and
  returns it to eZINI::loadCache(), removing per-request disk touches and
  making INI caches cluster-safe.

  It reads valkeycache.ini directly (without going through eZINI) to avoid
  recursion while eZINI itself is still loading.

  NOTE: INI data is now stored in a single Redis hash keyed by the file MD5.
  This removes the expensive full-keyspace SCAN that was performed on every
  request to prefetch INI data.

  1.0.2.3: one Valkey round trip per request instead of one per INI file. Each
  compiled array is its own key, named by a generation number, with a TTL that
  has a random part (no hour where every array expires at once), and it is kept
  in APCu as well (IniLocalCache), under the same generation. A request reads
  the generation once (a GET) and every array it needs from APCu; a clear or a
  delete raises the generation, so every node and every PHP process drops its
  copies at once. IniSharedAcrossHosts=enabled keys the arrays by the
  installation alone, not by the web host name: a compiled INI file is the
  same for every host of a siteaccess (its name already says which files and
  siteaccess it was built from), so the hosts of an installation share one copy.
*/

class sevenxValkeyINICache
{
    private static $instance;

    private $redis;
    private $enabled = false;
    private $prefix = 'sevenx_valkey_cache:';
    /** KeyPrefix alone (with its colon), without the installation hash: the shared part of every installation's keys. */
    private $basePrefix = 'sevenx_valkey_cache:';
    private $ttl = 3600;
    /** Seconds an INI array is kept (IniTTL) and the largest random part added to it (IniTTLJitter) */
    private $iniTTL = 86400;
    private $iniJitter = 8640;
    /** Whether the arrays are also kept in APCu (IniLocalCache, and APCu usable in this process) */
    private $apcu = false;
    /** @var string|null the generation of this request, read once (generation()) */
    private $generation = null;
    /** @var string|null the request the generation and the local copies belong to (a persistent worker serves many) */
    private $request = null;
    /** 1.0.2.4: reads go to a local replica (ReadHost, ReadPort) when one is set and answers; writes to the primary */
    private $reader = null;
    private $readHost = '';
    private $readPort = 6379;
    private $connectArgs = array();
    private $connectTimeout = 1.0;
    private $readTimeout = 2.0;
    /** Redis::SERIALIZER_NONE (0), written as its value: a constant of Redis here is a fatal error where the PHP redis extension is missing */
    private $serializer = 0;

    /**
     * Request-scoped in-memory cache of all INI arrays, populated on demand.
     * @var array
     */
    private $localCache = array();

    /** 1.0.2.8: whether an INI array is keyed by the content of its settings files on this node (IniNodeFingerprint) */
    private $nodeFingerprint = true;
    /** @var array|null INI name => fingerprint of its settings files on this node (settingsFingerprints()) */
    private $fingerprints = null;
    /** @var string|null the generation $fingerprints was worked out in */
    private $fingerprintGeneration = null;

    /**
     * A connection of sevenx_valkey's connection layer for valkey.ini [ValkeySettings] given as environment variables
     * (EXP_INI__valkey__ValkeySettings__Host / Seeds / Mode ..., Exponential 6.0.15), or null: without them the INI
     * cache connects with valkeycache.ini as before. Every command of the INI cache touches one key, so it works in
     * cluster mode as it is.
     *
     * @param array|null $environment name => value instead of the process environment (tests)
     * @return Redis|RedisCluster|object|null
     */
    public static function environmentConnection( ?array $environment = null )
    {
        if ( !class_exists( 'sevenxValkeyConnection' ) || !method_exists( 'sevenxValkeyConnection', 'openWith' )
             || !method_exists( 'eZINI', 'environmentSettings' ) )
            return null;
        $environment = $environment === null ? eZINI::environmentSettings() : eZINI::environmentSettings( $environment );
        $values = isset( $environment['valkey.ini']['ValkeySettings'] ) ? $environment['valkey.ini']['ValkeySettings'] : array();
        if ( !isset( $values['Host'] ) && !isset( $values['Seeds'] ) && !isset( $values['Mode'] ) )
            return null;
        $reader = function ( $section, $name, $default ) use ( $values ) {
            return $section === 'ValkeySettings' && array_key_exists( $name, $values ) ? $values[$name] : $default;
        };
        $settings = sevenxValkeyConnection::parse( $reader, function ( $section, $name, $default ) { return $default; } );
        $redis = sevenxValkeyConnection::openWith( $settings, 'write' );
        if ( $redis === null )
            throw new RuntimeException( 'cannot connect to ' . sevenxValkeyConnection::address( $settings ) );
        return $redis;
    }

    public static function instance()
    {
        if ( !isset( self::$instance ) )
        {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        if ( !class_exists( 'Redis' ) )
        {
            return;
        }
        if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
            require_once __DIR__ . '/sevenxvalkeycacheblock.php';

        $settings = $this->rawSettings();
        if ( $settings['IniCache'] !== 'enabled' )
        {
            return;
        }

        $this->enabled = true;

        $prefix = rtrim( $settings['KeyPrefix'], ':' );
        $this->basePrefix = $prefix . ':';
        $installationHash = $settings['InstallationHash'];
        if ( $installationHash === 'auto' )
            $installationHash = $this->computeInstallationHash( $settings['IniSharedAcrossHosts'] === 'enabled' );
        if ( $installationHash !== '' )
            $prefix .= ':' . $installationHash;

        $this->prefix  = $prefix . ':';
        $this->ttl     = (int) $settings['DefaultTTL'];
        if ( $this->ttl <= 0 )
            $this->ttl = 3600;
        $this->iniTTL = max( 60, (int) $settings['IniTTL'] );
        $this->iniJitter = max( 0, (int) $settings['IniTTLJitter'] );
        $this->apcu = $settings['IniLocalCache'] === 'enabled' && function_exists( 'apcu_enabled' ) && apcu_enabled();
        $this->nodeFingerprint = $settings['IniNodeFingerprint'] !== 'disabled';

        $host = $settings['Host'];
        $port = (int) $settings['Port'];
        $db   = (int) $settings['Database'];
        $this->readHost = trim( (string) $settings['ReadHost'] );
        $this->readPort = (int) $settings['ReadPort'];
        $this->connectArgs = array( $host, $port, $db, $settings['Persistent'] === 'enabled' );
        $this->connectTimeout = sevenxValkeyCacheBlock::timeoutSetting( $settings['ConnectTimeout'], 1.0 );
        $this->readTimeout = sevenxValkeyCacheBlock::timeoutSetting( $settings['ReadTimeout'], 2.0 );

        try
        {
            // #16915: the connection layer from EXP_INI__valkey__ValkeySettings__... environment variables (cluster
            // mode, TLS, ACL user); eZINI cannot be asked here, settings are being loaded
            $this->redis = self::environmentConnection();
            if ( $this->redis === null )
            {
            $this->redis = new Redis();
            sevenxValkeyCacheBlock::connectTo( $this->redis, $host, $port, $settings['Persistent'] === 'enabled',
                sevenxValkeyCacheBlock::timeoutSetting( $settings['ConnectTimeout'], 1.0 ),
                sevenxValkeyCacheBlock::timeoutSetting( $settings['ReadTimeout'], 2.0 ) );
            $this->redis->select( $db );
            }

            if ( defined( 'Redis::SERIALIZER_IGBINARY' ) && function_exists( 'igbinary_serialize' ) )
            {
                $this->serializer = Redis::SERIALIZER_IGBINARY;
                $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_IGBINARY );
            }
            else if ( defined( 'Redis::SERIALIZER_PHP' ) )
            {
                $this->serializer = Redis::SERIALIZER_PHP;
                $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP );
            }
        }
        catch ( Exception $e )
        {
            $this->enabled = false;
            $this->redis = null;
        }
    }

    /**
     * Read valkeycache.ini directly to avoid recursion through eZINI: the extension's file, then the global override.
     */
    private function rawSettings()
    {
        $defaults = array(
            'Host'             => '127.0.0.1',
            'Port'             => 6379,
            'Database'         => 0,
            'KeyPrefix'        => 'sevenx_valkey_cache:',
            'InstallationHash' => 'auto',
            'IniCache'         => 'enabled',
            'DefaultTTL'       => 3600,
            'Persistent'       => 'disabled',
            'IniLocalCache'    => 'enabled',
            'IniSharedAcrossHosts' => 'disabled',
            'IniNodeFingerprint' => 'enabled',
            'IniTTL'           => 86400,
            'IniTTLJitter'     => 8640,
            'ReadHost'         => '',
            'ReadPort'         => 6379,
            'ConnectTimeout'   => 1.0,
            'ReadTimeout'      => 2.0,
        );

        if ( !class_exists( 'sevenxValkeyCacheSettingsFile' ) )
            require_once __DIR__ . '/sevenxvalkeycachesettingsfile.php';

        return sevenxValkeyCacheSettingsFile::read( $defaults, self::installationRoot() );
    }

    /**
     * Build a short, deterministic hash that uniquely identifies this installation: of its root and the database of
     * its global settings override (databaseOfSettings()), so two installations in the same folder on other database
     * servers (staging and production on one Valkey) keep apart; per host unless shared across hosts.
     *
     * @param bool $sharedAcrossHosts
     * @param string|null $database databaseOfSettings(); null: read it
     */
    private function computeInstallationHash( $sharedAcrossHosts = false, $database = null )
    {
        if ( $database === null )
            $database = self::databaseOfSettings( self::installationRoot() );
        $host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : php_uname( 'n' );
        return self::installationHashOf( self::installationRoot(), $host, $database, $sharedAcrossHosts );
    }

    /**
     * The InstallationHash=auto of the INI cache (pure): 16 hex digits of the SHA-256 of "<root>|ini|<database>" when
     * shared across hosts, else of "<root>|<host>|<database>".
     *
     * @param string $root
     * @param string $host
     * @param string $database databaseOfSettings()
     * @param bool $sharedAcrossHosts
     * @return string
     */
    public static function installationHashOf( $root, $host, $database, $sharedAcrossHosts )
    {
        $middle = $sharedAcrossHosts ? 'ini' : trim( (string) $host );
        return substr( hash( 'sha256', trim( (string) $root ) . '|' . $middle . '|' . $database ), 0, 16 );
    }

    /**
     * The part of the generation key and the index set key that names the installation (pure): 16 hex digits of the
     * SHA-256 of its root.
     *
     * @param string $root
     * @return string
     */
    public static function rootKeyOf( $root )
    {
        return substr( hash( 'sha256', trim( (string) $root ) ), 0, 16 );
    }

    /**
     * Server, Port and Database of [DatabaseSettings] in settings/override/site.ini.append.php below $root, as
     * "<server>|<port>|<database>" ('' for each one not set). Read from the file: this runs before eZINI, and a
     * siteaccess is not known yet, so the database of a siteaccess's own settings is not seen here.
     *
     * @param string $root the installation root
     * @return string
     */
    public static function databaseOfSettings( $root )
    {
        $values = array( 'Server' => '', 'Port' => '', 'Database' => '' );
        $content = @file_get_contents( rtrim( (string) $root, '/' ) . '/settings/override/site.ini.append.php' );
        $section = '';
        foreach ( is_string( $content ) ? preg_split( '/\r?\n/', $content ) : array() as $line )
        {
            $line = trim( $line );
            if ( preg_match( '/^\[([^\]]+)\]$/', $line, $m ) )
                $section = trim( $m[1] );
            else if ( $section === 'DatabaseSettings' && preg_match( '/^(Server|Port|Database)\s*=(.*)$/', $line, $m ) )
                $values[$m[1]] = trim( $m[2] );
        }
        return implode( '|', $values );
    }

    /**
     * The installation's root folder (the same for every web host and the CLI).
     */
    public static function installationRoot()
    {
        $root = @realpath( dirname( __DIR__, 3 ) );
        return $root === false ? dirname( __DIR__, 3 ) : $root;
    }

    /**
     * Redis hash key where all compiled INI arrays for this installation live.
     */
    private function iniHashKey()
    {
        return $this->prefix . 'ini';
    }

    /**
     * Field name inside the INI hash for a given compiled cache file.
     *
     * 1.0.2.8: with IniNodeFingerprint (the default) the field also carries the fingerprint of the settings files of
     * that INI on this node (settingsFingerprints()). The nodes of a cluster share the compiled array of an INI whose
     * files are the same on all of them, and each node keeps its own of an INI whose files differ there (a per-node
     * override such as katalyst.ini Transport). Before, the node that compiled last decided for every node: with
     * IniSharedAcrossHosts=enabled one node read the other node's per-node values.
     */
    private function iniField( $cachedFile )
    {
        $field = md5( $cachedFile );
        if ( !$this->nodeFingerprint )
            return $field;
        $fingerprints = $this->settingsFingerprints();
        $name = self::iniNameOfCacheFile( $cachedFile );
        return $field . ':' . ( isset( $fingerprints[$name] ) ? $fingerprints[$name] : '0' );
    }

    /**
     * The INI name a compiled cache file belongs to (pure): eZINI names it "<name before the first dot>-<md5>.php",
     * so "katalyst" for katalyst.ini.
     *
     * @param string $cachedFile
     * @return string
     */
    public static function iniNameOfCacheFile( $cachedFile )
    {
        return preg_replace( '/-[0-9a-f]{32}\.php$/', '', basename( (string) $cachedFile ) );
    }

    /**
     * The fingerprint of every INI's settings files on this node, worked out once per generation of the INI arrays
     * (kept in this process and in APCu): a settings change takes effect with the INI cache clear that follows it,
     * which raises the generation.
     *
     * @return array INI name => fingerprint
     */
    private function settingsFingerprints()
    {
        $generation = $this->generation();
        if ( $this->fingerprints !== null && $this->fingerprintGeneration === $generation )
            return $this->fingerprints;
        $apcuKey = 'svc-inifp:' . substr( hash( 'sha256', self::installationRoot() ), 0, 16 ) . ':g' . $generation;
        $value = null;
        $keep = $this->apcu && !self::isRequestOnlyGeneration( $generation );
        if ( $keep )
        {
            $value = apcu_fetch( $apcuKey, $found );
            if ( !$found || !is_array( $value ) )
                $value = null;
        }
        if ( $value === null )
        {
            $value = self::computeSettingsFingerprints( self::installationRoot() );
            if ( $keep )
                @apcu_store( $apcuKey, $value, $this->iniTTL );
        }
        $this->fingerprintGeneration = $generation;
        return $this->fingerprints = $value;
    }

    /**
     * Per INI name, a short hash of the path and content of every settings file of that name below the installation's
     * settings/ folder and every extension/<name>/settings/ folder, links followed (each real folder once). A file
     * counts for the INI "x" when its name is x.ini, x.ini.append or x.ini.append.php; backups (x.ini.append.php.bak)
     * do not. Pure but for reading the files.
     *
     * @param string $root the installation root
     * @return array INI name => 12 hex digits
     */
    public static function computeSettingsFingerprints( $root )
    {
        $root = rtrim( (string) $root, '/' );
        $todo = array_merge( is_dir( "$root/settings" ) ? array( "$root/settings" ) : array(),
                             glob( "$root/extension/*/settings", GLOB_ONLYDIR ) ?: array() );
        $seen = array();
        $byName = array();
        while ( $todo )
        {
            $dir = array_pop( $todo );
            $real = realpath( $dir );
            if ( $real === false || isset( $seen[$real] ) )
                continue;
            $seen[$real] = true;
            $entries = @scandir( $dir );
            if ( !$entries )
                continue;
            foreach ( $entries as $entry )
            {
                if ( $entry === '.' || $entry === '..' )
                    continue;
                $path = $dir . '/' . $entry;
                if ( is_dir( $path ) )
                    $todo[] = $path;
                else if ( preg_match( '/^([^.]+)\.ini(?:\.append)?(?:\.php)?$/', $entry, $m ) )
                    $byName[$m[1]][] = substr( $path, strlen( $root ) ) . '=' . md5_file( $path );
            }
        }
        foreach ( $byName as $name => $list )
        {
            sort( $list );
            $byName[$name] = substr( sha1( implode( "\n", $list ) ), 0, 12 );
        }
        return $byName;
    }

    public function isEnabled()
    {
        return $this->enabled && $this->redis !== null;
    }

    /** The connection reads go to: the local replica when ReadHost is set and answers, else the primary. */
    private function reader()
    {
        if ( $this->reader !== null )
            return $this->reader;
        $this->reader = $this->redis;
        list( $host, $port, $db, $persistent ) = $this->connectArgs + array( '', 0, 0, false );
        if ( $this->readHost === '' || ( $this->readHost === $host && $this->readPort === (int) $port ) || !class_exists( 'Redis' ) )
            return $this->reader;
        try
        {
            $r = new Redis();
            sevenxValkeyCacheBlock::connectTo( $r, $this->readHost, $this->readPort, $persistent, $this->connectTimeout, $this->readTimeout );
            $r->select( (int) $db );
            $r->setOption( Redis::OPT_SERIALIZER, $this->serializer );
            $this->reader = $r;
        }
        catch ( Exception $e )
        {
        }
        return $this->reader;
    }

    /**
     * The key of the generation number of this installation's INI arrays: one for the installation (by its root, like
     * the index set), whatever the host, so a clear from the command line reaches the arrays of every web host.
     */
    private function generationKey()
    {
        return $this->basePrefix . 'inigen:' . self::rootKeyOf( self::installationRoot() );
    }

    /** The key of one INI array in one generation */
    private function entryKey( $generation, $field )
    {
        // 1.0.2.10: entries written through igbinary are kept apart from those written through the PHP serializer: a
        // process of the other kind cannot read them and would write its own over them on every request
        return $this->prefix . 'ini:g' . $generation . ':' . ( $this->serializer === 2 ? 'i:' : '' ) . $field;
    }

    /** The APCu key of one INI array in one generation */
    private function apcuKey( $generation, $field )
    {
        return 'svc-ini:' . $this->prefix . 'g' . $generation . ':' . $field;
    }

    /**
     * Seconds to keep an entry: IniTTL plus a random part up to IniTTLJitter (pure but for the random number), so the
     * entries written together do not expire together.
     */
    public static function ttlWithJitter( $ttl, $jitter, $random = null )
    {
        $ttl = max( 1, (int) $ttl );
        $jitter = max( 0, (int) $jitter );
        if ( $jitter === 0 )
            return $ttl;
        $r = $random === null ? mt_rand( 0, $jitter ) : max( 0, min( $jitter, (int) $random ) );
        return $ttl + $r;
    }

    /** Starts the request's state again when a new request is served (PHP-FPM: always; a persistent worker: per request). */
    private function forRequest()
    {
        $request = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (string) $_SERVER['REQUEST_TIME_FLOAT'] : '';
        if ( $this->request !== $request )
        {
            $this->request = $request;
            $this->generation = null;
            $this->localCache = array();
        }
    }

    /** The generation of this installation's INI arrays, read once per request (the one round trip of a request). */
    public function generation()
    {
        $this->forRequest();
        if ( $this->generation === null )
        {
            try
            {
                $g = self::generationOf( $this->rawGet( $this->reader(), $this->generationKey() ) );
                if ( !self::validGeneration( $g ) )
                {
                    // 1.0.2.5: no generation (never set, or deleted by a flush of the key prefix): a new one, never 0 or
                    // an old number, so arrays kept under an earlier generation are never taken as current again
                    $new = self::newGeneration();
                    $this->rawSet( $this->generationKey(), $new, array( 'nx' ) );
                    $g = self::generationOf( $this->rawGet( $this->redis, $this->generationKey() ) );
                }
            }
            catch ( Exception $e )
            {
                $g = false;
            }
            // without Valkey nothing is read from it anyway; a generation of this request alone keeps APCu out of it
            $this->generation = self::validGeneration( $g ) ? (string) $g : 'x' . self::newGeneration();
        }
        return $this->generation;
    }

    /**
     * 1.0.2.10: the generation is stored as a plain string, without the connection's serializer, so processes with
     * igbinary and without it (a CLI PHP and a web PHP of the same installation) read the same generation. Before, a
     * clear from a PHP with igbinary wrote a value the others could not read: they worked with a generation of their
     * own request, so they never kept a compiled INI array, and a clear from them never reached the first.
     */
    private function rawGet( $conn, $key )
    {
        $old = $conn->getOption( Redis::OPT_SERIALIZER );
        $conn->setOption( Redis::OPT_SERIALIZER, 0 );
        try
        {
            return $conn->get( $key );
        }
        finally
        {
            $conn->setOption( Redis::OPT_SERIALIZER, $old );
        }
    }

    /** Writes the generation as a plain string (rawGet()) */
    private function rawSet( $key, $value, $options = null )
    {
        $old = $this->redis->getOption( Redis::OPT_SERIALIZER );
        $this->redis->setOption( Redis::OPT_SERIALIZER, 0 );
        try
        {
            return $options === null ? $this->redis->set( $key, $value ) : $this->redis->set( $key, $value, $options );
        }
        finally
        {
            $this->redis->setOption( Redis::OPT_SERIALIZER, $old );
        }
    }

    /**
     * The generation in a value read without a serializer (pure): the plain token, or the token inside a value that
     * a version before 1.0.2.10 wrote through the PHP serializer (s:18:"...";) or igbinary (a binary header, then the
     * string). Anything else is no generation (false).
     */
    public static function generationOf( $raw )
    {
        if ( !is_string( $raw ) )
            return false;
        if ( self::validGeneration( $raw ) )
            return $raw;
        if ( preg_match( '/^s:\d+:"([a-z0-9]{13,32})";$/', $raw, $m ) && self::validGeneration( $m[1] ) )
            return $m[1];
        if ( strncmp( $raw, "\x00\x00\x00\x02", 4 ) === 0 && preg_match( '/([a-z0-9]{13,32})$/', $raw, $m ) && self::validGeneration( $m[1] ) )
            return $m[1];
        return false;
    }

    /** A new generation: unique, never a number used before (pure but for the random part). */
    public static function newGeneration()
    {
        return base_convert( (string) time(), 10, 36 ) . bin2hex( random_bytes( 6 ) );
    }

    /** Whether a value read for the generation is one (pure): 1.0.2.5 tokens, never empty, never a bare counter. */
    public static function validGeneration( $g )
    {
        return is_string( $g ) && preg_match( '/^[a-z0-9]{13,32}$/', $g ) === 1 && !ctype_digit( $g );
    }

    /**
     * Whether a generation belongs to this request alone (pure): generation() makes one up ("x" and a new token) when
     * the installation's generation cannot be read or written. No other request ever uses it, so nothing is read or
     * kept under it in Valkey or APCu: 1.0.2.15. Before, every such request wrote each INI array it compiled (a full
     * set, about 50 arrays of up to 200 KB) with IniTTL, never to be read again: one installation filled 10 GB of the
     * shared cache in 90 minutes and pushed every other key out.
     */
    public static function isRequestOnlyGeneration( $generation )
    {
        return is_string( $generation ) && $generation !== '' && $generation[0] === 'x';
    }

    /** Raises the generation: every node and process drops the copies it has (APCu, entries of the old generation). */
    private function bumpGeneration()
    {
        $this->localCache = array();
        $this->generation = null;
        try
        {
            // 1.0.2.5: a new random generation, not a counter: a deleted key that starts again at 1 met old entries
            // false is an error reply of the server (an exception is thrown for a connection that fails)
            return $this->rawSet( $this->generationKey(), self::newGeneration() ) !== false;
        }
        catch ( Exception $e )
        {
            return false;
        }
    }

    /**
     * Load a compiled INI cache array: this request's copy, APCu, then the entry of the current generation.
     *
     * @param string $cachedFile The full cache file path that eZINI would use.
     * @return array|false The cached data array, or false if not available.
     */
    public function load( $cachedFile )
    {
        if ( !$this->isEnabled() )
            return false;

        $field = $this->iniField( $cachedFile );
        $generation = $this->generation();
        if ( array_key_exists( $field, $this->localCache ) )
            return $this->localCache[$field];
        // nothing is ever kept under a generation of this request alone: no round trip for it
        if ( self::isRequestOnlyGeneration( $generation ) )
            return false;

        if ( $this->apcu )
        {
            $value = apcu_fetch( $this->apcuKey( $generation, $field ), $found );
            if ( $found && is_array( $value ) )
                return $this->localCache[$field] = $value;
        }

        try
        {
            // 1.0.2.5: never from the hash of the versions before 1.0.2.3: it holds arrays of before the last clear
            $value = $this->reader()->get( $this->entryKey( $generation, $field ) );
            if ( !is_array( $value ) )
                return false;
        }
        catch ( Exception $e )
        {
            return false;
        }

        if ( $this->apcu )
            @apcu_store( $this->apcuKey( $generation, $field ), $value, self::ttlWithJitter( $this->iniTTL, $this->iniJitter ) );
        return $this->localCache[$field] = $value;
    }

    /**
     * Save a compiled INI cache array as the entry of the current generation (and in APCu).
     *
     * @param string $cachedFile The full cache file path that eZINI would use.
     * @param array  $data       The cache data array (with 'rev', 'created', etc.).
     * @return bool
     */
    public function save( $cachedFile, array $data )
    {
        if ( !$this->isEnabled() )
            return false;

        try
        {
            $field = $this->iniField( $cachedFile );
            $generation = $this->generation();
            $this->localCache[$field] = $data;
            // 1.0.2.15: kept for this request only; false lets eZINI write its cache file, which the next request can
            // read while the generation stays unreadable, instead of compiling every INI file again
            if ( self::isRequestOnlyGeneration( $generation ) )
                return false;
            $result = $this->redis->set( $this->entryKey( $generation, $field ), $data, array( 'ex' => self::ttlWithJitter( $this->iniTTL, $this->iniJitter ) ) );
            if ( $this->apcu )
                @apcu_store( $this->apcuKey( $generation, $field ), $data, self::ttlWithJitter( $this->iniTTL, $this->iniJitter ) );
            return $result !== false;
        }
        catch ( Exception $e )
        {
            return false;
        }
    }

    /**
     * Delete a single compiled INI cache entry. The generation goes up as well, so no node keeps a copy in APCu.
     *
     * @param string $cachedFile
     * @return bool
     */
    public function delete( $cachedFile )
    {
        if ( !$this->isEnabled() )
            return false;

        $field = $this->iniField( $cachedFile );
        try
        {
            $this->redis->del( $this->entryKey( $this->generation(), $field ) );
            $this->redis->hDel( $this->iniHashKey(), $field );
        }
        catch ( Exception $e )
        {
        }
        return $this->bumpGeneration();
    }

    /**
     * Drops every compiled INI array of THIS installation by raising the generation: no node and no process reads an
     * array of an earlier generation again, and those arrays expire on their own (IniTTL). Also deletes the hash key of
     * this host that versions before 1.0.2.3 wrote. Called by eZCache when the INI caches are cleared (ezcache --clear-tag=ini,
     * --clear-id=ini/global_ini, --clear-all). Best effort: if the server does not accept the new generation, nothing
     * is dropped and the arrays are kept until their TTL; the result then is false. Hash keys of other hosts that old versions wrote are never read and
     * not removed by a clear.
     *
     * @return bool
     */
    public function clear()
    {
        if ( !$this->isEnabled() )
            return false;

        $raised = $this->bumpGeneration();
        try
        {
            $this->redis->del( $this->iniHashKey() );
        }
        catch ( Exception $e )
        {
        }
        return $raised;
    }

    private function __clone() {}
    public function __wakeup() { trigger_error( "Deserialization is not allowed.", E_USER_ERROR ); }
}
