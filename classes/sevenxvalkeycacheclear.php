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

// Required directly: the clear script runs while the extension is disabled, so no autoload knows these classes.
if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/sevenxvalkeycacheblock.php';
if ( !class_exists( 'sevenxValkeyINICache' ) )
    require_once __DIR__ . '/sevenxvalkeyinicache.php';

/**
 * The logic of bin/php/ezvalkeycacheclear.php: which keys belong to this installation, and which extension folders
 * the autoload map leaves out. Everything but collectSiteAccesses() and flush() is pure.
 */
class sevenxValkeyCacheClear
{
    /**
     * The --exclude argument of ezpgenerateautoloads.php (pure): every folder below extension/ that is active nowhere,
     * neither in ActiveExtensions[] nor in any siteaccess's ActiveAccessExtensions[].
     *
     * @param string[] $directories names of the folders below extension/
     * @param string[] $activeExtensions every extension active anywhere (collectSiteAccesses())
     * @param bool $complete false when a siteaccess could not be read: then nothing is excluded, since what it
     *                       activates is unknown
     * @return string comma-separated "extension/<name>" entries, '' for none
     */
    public static function excludeList( array $directories, array $activeExtensions, $complete = true )
    {
        if ( !$complete )
            return '';
        $excluded = array();
        foreach ( $directories as $directory )
        {
            if ( !in_array( (string) $directory, $activeExtensions, true ) )
                $excluded[] = 'extension/' . $directory;
        }
        return implode( ',', $excluded );
    }

    /**
     * Reads every siteaccess of the installation: the running one, then site.ini [SiteAccessSettings]
     * AvailableSiteAccessList[] and RelatedSiteAccessList[], each once.
     *
     * @param object $siteIni the global site.ini (hasVariable(), variable())
     * @param string $current the running siteaccess, '' for none
     * @param callable $getIni function ( $siteAccess ) returning its site.ini (eZSiteAccess::getIni()), or null
     * @param callable $warn function ( $message )
     * @return array 'activeExtensions' => ActiveExtensions[] plus every ActiveAccessExtensions[];
     *               'siteAccesses' => list of array( 'server', 'port', 'database', 'siteName' ) of [DatabaseSettings]
     *               and [SiteSettings]; 'complete' => false when a siteaccess could not be read
     */
    public static function collectSiteAccesses( $siteIni, $current, $getIni, $warn )
    {
        $active = self::listOf( $siteIni, 'ExtensionSettings', 'ActiveExtensions' );
        $names = array_merge( array( (string) $current ),
                              self::listOf( $siteIni, 'SiteAccessSettings', 'AvailableSiteAccessList' ),
                              self::listOf( $siteIni, 'SiteAccessSettings', 'RelatedSiteAccessList' ) );
        $siteAccesses = array();
        $complete = true;
        foreach ( array_values( array_unique( array_filter( $names, 'strlen' ) ) ) as $name )
        {
            try
            {
                $ini = $getIni( $name );
            }
            catch ( Throwable $e )
            {
                $warn( "The settings of siteaccess '$name' cannot be read: " . $e->getMessage() );
                $complete = false;
                continue;
            }
            if ( !is_object( $ini ) )
            {
                $warn( "The settings of siteaccess '$name' cannot be read." );
                $complete = false;
                continue;
            }
            $active = array_merge( $active, self::listOf( $ini, 'ExtensionSettings', 'ActiveAccessExtensions' ) );
            $siteAccesses[] = array(
                'server' => self::valueOf( $ini, 'DatabaseSettings', 'Server' ),
                'port' => self::valueOf( $ini, 'DatabaseSettings', 'Port' ),
                'database' => self::valueOf( $ini, 'DatabaseSettings', 'Database' ),
                'siteName' => self::valueOf( $ini, 'SiteSettings', 'SiteName' ),
            );
        }
        return array( 'activeExtensions' => array_values( array_unique( $active ) ), 'siteAccesses' => $siteAccesses,
                      'complete' => $complete );
    }

    /**
     * The key prefixes of the view caches and cache-blocks of the given siteaccesses (pure), each with both
     * serializer markers. With InstallationHash=auto one per distinct database and site name, else the one of the
     * fixed hash.
     *
     * @param string $keyPrefix KeyPrefix
     * @param string $installationHash InstallationHash: 'auto', a fixed string or ''
     * @param array $siteAccesses collectSiteAccesses()['siteAccesses']
     * @param string $root the installation root, as the block cache sees it (eZSys::rootDir())
     * @return string[]
     */
    public static function blockPrefixes( $keyPrefix, $installationHash, array $siteAccesses, $root )
    {
        $prefixes = array();
        if ( $installationHash !== 'auto' )
            $prefixes[] = sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, $installationHash );
        else
        {
            foreach ( $siteAccesses as $sa )
                $prefixes[] = sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, sevenxValkeyCacheBlock::installationHash(
                    $sa['server'], $sa['port'], $sa['database'], $sa['siteName'], $root ) );
        }
        if ( empty( $prefixes ) )
            return array();
        return sevenxValkeyCacheBlock::markedPrefixes( array_values( array_unique( $prefixes ) ), 'i' );
    }

    /**
     * The key prefixes of the INI cache of this installation that can be worked out here (pure): with
     * InstallationHash=auto the one shared by every host and the one of this host. Another web host's own prefix is
     * not known here; its entries are left to expire, and the new generation (flush()) keeps them from being read.
     *
     * @param string $keyPrefix
     * @param string $installationHash
     * @param string $root the installation root, as the INI cache sees it (sevenxValkeyINICache::installationRoot())
     * @param string $database sevenxValkeyINICache::databaseOfSettings()
     * @param string $host the host name of this process
     * @return string[]
     */
    public static function iniPrefixes( $keyPrefix, $installationHash, $root, $database, $host )
    {
        if ( $installationHash !== 'auto' )
            return array( sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, $installationHash ) );
        return array_values( array_unique( array(
            sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, sevenxValkeyINICache::installationHashOf( $root, '', $database, true ) ),
            sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, sevenxValkeyINICache::installationHashOf( $root, $host, $database, false ) ),
        ) ) );
    }

    /**
     * What a clear deletes (pure).
     *
     * @param array $settings KeyPrefix and InstallationHash of valkeycache.ini
     * @param array $siteAccesses collectSiteAccesses()['siteAccesses']
     * @param string $root the installation root of the block cache
     * @param string $iniRoot the installation root of the INI cache
     * @param string $iniDatabase sevenxValkeyINICache::databaseOfSettings()
     * @param string $host the host name of this process
     * @param bool $allInstallations true: everything under KeyPrefix, of every installation on the server
     * @return array 'prefixes' => key prefixes, every key below them goes; 'keys' => single keys; 'indexKey' => the
     *               INI index set of older versions, whose members go too (null for none); 'basePrefix' => KeyPrefix
     */
    public static function plan( array $settings, array $siteAccesses, $root, $iniRoot, $iniDatabase, $host, $allInstallations = false )
    {
        $keyPrefix = isset( $settings['KeyPrefix'] ) ? (string) $settings['KeyPrefix'] : 'sevenx_valkey_cache:';
        $installationHash = isset( $settings['InstallationHash'] ) ? trim( (string) $settings['InstallationHash'] ) : 'auto';
        $base = sevenxValkeyCacheBlock::keyPrefix( $keyPrefix, '' );
        if ( $allInstallations )
            return array( 'prefixes' => array( $base ), 'keys' => array(), 'indexKey' => null, 'basePrefix' => $base );

        $prefixes = self::blockPrefixes( $keyPrefix, $installationHash, $siteAccesses, $root );
        $keys = array();
        foreach ( self::iniPrefixes( $keyPrefix, $installationHash, $iniRoot, $iniDatabase, $host ) as $prefix )
        {
            $prefixes[] = $prefix . 'ini:';
            // the single hash of the versions before the generations
            $keys[] = $prefix . 'ini';
        }
        $rootKey = sevenxValkeyINICache::rootKeyOf( $iniRoot );
        // deleting the generation makes every host start a new one, so no host reads its old INI arrays again
        $keys[] = $base . 'inigen:' . $rootKey;
        $indexKey = $base . 'inikeys:' . $rootKey;
        $keys[] = $indexKey;

        // The bare KeyPrefix would reach every installation on the server: never without --all-installations.
        $prefixes = array_values( array_filter( array_unique( $prefixes ), function ( $prefix ) use ( $base ) {
            return strlen( $prefix ) > strlen( $base ) && strpos( $prefix, $base ) === 0;
        } ) );
        return array( 'prefixes' => $prefixes, 'keys' => $keys, 'indexKey' => $indexKey, 'basePrefix' => $base );
    }

    /**
     * The key patterns of a plan, as the dry run names them (pure): "<prefix>*" for each prefix, then each single key.
     *
     * @param array $plan plan()
     * @return string[]
     */
    public static function patterns( array $plan )
    {
        $patterns = array();
        foreach ( $plan['prefixes'] as $prefix )
            $patterns[] = $prefix . '*';
        return array_merge( $patterns, $plan['keys'] );
    }

    /**
     * Deletes the keys of a plan: every key below its prefixes (SCAN, never KEYS), the INI hash keys listed in the
     * index set of older versions (only those under KeyPrefix ending in ':ini'), and its single keys.
     *
     * @param Redis $redis
     * @param array $plan plan()
     * @return int the number of keys deleted
     */
    public static function flush( $redis, array $plan )
    {
        $deleted = 0;
        foreach ( $plan['prefixes'] as $prefix )
            $deleted += sevenxValkeyCacheBlock::deleteKeys( $redis, $prefix );
        $keys = array();
        if ( $plan['indexKey'] !== null )
        {
            $members = $redis->sMembers( $plan['indexKey'] );
            foreach ( is_array( $members ) ? $members : array() as $member )
            {
                if ( is_string( $member ) && strpos( $member, $plan['basePrefix'] ) === 0 && substr( $member, -4 ) === ':ini' )
                    $keys[] = $member;
            }
        }
        foreach ( array_unique( array_merge( $keys, $plan['keys'] ) ) as $key )
            $deleted += (int) $redis->del( $key );
        return $deleted;
    }

    /** A list setting as strings; a single value becomes a list of one, a missing one an empty list. */
    private static function listOf( $ini, $section, $name )
    {
        if ( !$ini->hasVariable( $section, $name ) )
            return array();
        $value = $ini->variable( $section, $name );
        $list = is_array( $value ) ? $value : array( $value );
        return array_values( array_filter( array_map( function ( $v ) { return trim( (string) $v ); }, $list ), 'strlen' ) );
    }

    private static function valueOf( $ini, $section, $name )
    {
        return $ini->hasVariable( $section, $name ) ? trim( (string) $ini->variable( $section, $name ) ) : '';
    }
}
