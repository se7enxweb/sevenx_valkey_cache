#!/usr/bin/env php
<?php
/**
 * Clear all eZ/Exponential caches and flush Redis/Valkey-backed cache keys.
 *
 * Run from the Exponential docroot:
 *   php extension/sevenx_valkey_cache/bin/php/ezvalkeycacheclear.php
 *
 * This is useful after disabling or removing an extension (e.g. AdminAid)
 * from settings/override/site.ini.append.php. The admin GUI "Clear all caches"
 * does not regenerate the extension autoload map and cannot flush a cache
 * backend whose extension is no longer active, so stale entries can remain.
 * This script fills those gaps from the command line.
 *
 * Only the keys of this installation are flushed; --all-installations flushes
 * every key under KeyPrefix, also those of other installations on the server.
 */

require_once 'autoload.php';

$cli = eZCLI::instance();
$script = eZScript::instance(
    array(
        'description' => "Exponential Valkey + eZ cache clear\n" .
                         "Clears all eZ caches, flushes Redis/Valkey cache keys, and regenerates extension autoloads.\n",
        'use-session' => false,
        'use-modules' => false,
        'use-extensions' => true
    )
);

$script->startup();

$options = $script->getOptions(
    "[skip-ezcache][skip-valkey][skip-autoload][all-installations][purge-old][dry-run]",
    "",
    array(
        'skip-ezcache' => 'Do not clear eZ file/content/view/template/INI caches',
        'skip-valkey'  => 'Do not flush Redis/Valkey keys',
        'skip-autoload' => 'Do not regenerate extension autoloads',
        'all-installations' => 'Flush every key under KeyPrefix, also those of other installations on the same server',
        'purge-old'    => 'Only remove the entries of earlier cache generations of the cluster file handler (sevenxValkeyClusterFileHandler) and stop',
        'dry-run'      => 'Show what would be done without deleting anything'
    )
);

$dryRun = (bool)$options['dry-run'];
$script->initialize();

// Required directly: this script runs while the extension is disabled, so no autoload knows the class.
require_once __DIR__ . '/../../classes/sevenxvalkeycacheclear.php';
$siteAccessInfo = sevenxValkeyCacheClear::collectSiteAccesses(
    eZINI::instance( 'site.ini' ),
    isset( $GLOBALS['eZCurrentAccess']['name'] ) ? (string) $GLOBALS['eZCurrentAccess']['name'] : '',
    function ( $siteAccess ) { return eZSiteAccess::getIni( $siteAccess, 'site.ini' ); },
    function ( $message ) use ( $cli ) { $cli->warning( $message ); }
);

if ( $dryRun )
{
    $cli->output( "*** DRY RUN: no changes will be made ***" );
}

// --purge-old: only the unreachable entries of earlier generations of the cache cluster file handler
if ( $options['purge-old'] )
{
    if ( !class_exists( 'sevenxValkeyClusterFileHandler' ) )
        require_once __DIR__ . '/../../classes/sevenxvalkeyclusterfilehandler.php';
    $removed = sevenxValkeyClusterFileHandler::purgeOldGenerations( $dryRun );
    if ( $removed === false )
    {
        $cli->error( 'Valkey cannot be reached; nothing removed.' );
        $script->shutdown( 1 );
    }
    $cli->output( ( $dryRun ? 'Would remove ' : 'Removed ' ) . $removed . ' key(s) of earlier cache generations.' );
    $script->shutdown( 0 );
}

// 1. Clear all eZ file/content/view/template/INI caches.
if ( !$options['skip-ezcache'] )
{
    $cacheList = eZCache::fetchList();

    if ( $dryRun )
    {
        $ids = array();
        foreach ( $cacheList as $cacheEntry )
        {
            $ids[] = $cacheEntry['id'];
        }
        $cli->output( "Would clear eZ caches: " . implode( ', ', $ids ) );
    }
    else
    {
        $helper = new eZCacheHelper( $cli, $script );
        $helper->clearItems( $cacheList, false );
        $cli->output( "eZ caches cleared." );
    }
}

// 2. Flush Redis/Valkey keys created by sevenx_valkey_cache.
if ( !$options['skip-valkey'] )
{
    flushValkeyCache( $cli, $siteAccessInfo['siteAccesses'], (bool)$options['all-installations'], $dryRun );
}

// 3. Regenerate extension autoloads so removed or disabled extensions disappear
//    from var/autoload/ezp_extension.php. We pass --exclude for every
//    extension directory that is active nowhere: neither in ActiveExtensions[]
//    nor in any siteaccess's ActiveAccessExtensions[].
if ( !$options['skip-autoload'] )
{
    $autoloadScript = __DIR__ . '/../../../../bin/php/ezpgenerateautoloads.php';
    if ( file_exists( $autoloadScript ) )
    {
        $excludeList = sevenxValkeyCacheClear::excludeList( extensionDirectories(), $siteAccessInfo['activeExtensions'],
                                                            $siteAccessInfo['complete'] );
        if ( !$siteAccessInfo['complete'] )
            $cli->warning( "Not every siteaccess could be read; no extension is excluded from the autoloads." );
        $excludeArg = $excludeList !== '' ? ' --exclude ' . escapeshellarg( $excludeList ) : '';

        if ( $dryRun )
        {
            $cli->output( "Would regenerate extension autoloads with: $autoloadScript -e$excludeArg" );
        }
        else
        {
            $cli->output( "Regenerating extension autoloads..." );
            $phpBinary = defined( 'PHP_BINARY' ) && PHP_BINARY ? PHP_BINARY : ( PHP_BINDIR . '/php' );
            $command = escapeshellarg( $phpBinary ) . ' ' . escapeshellarg( $autoloadScript ) . ' -e' . $excludeArg;
            passthru( $command, $returnCode );
            if ( $returnCode !== 0 )
            {
                $cli->error( "Autoload regeneration failed with exit code $returnCode." );
                $script->shutdown( $returnCode );
            }
            $cli->output( "Extension autoloads regenerated." );
        }
    }
    else
    {
        $cli->error( "Could not find $autoloadScript; autoloads not regenerated." );
    }
}

$script->shutdown( 0 );


/**
 * The names of the folders below extension/.
 */
function extensionDirectories()
{
    $directories = array();
    $extensionDir = eZSys::rootDir() . '/extension';
    foreach ( is_dir( $extensionDir ) ? scandir( $extensionDir ) : array() as $entry )
    {
        if ( $entry[0] !== '.' && is_dir( $extensionDir . '/' . $entry ) )
            $directories[] = $entry;
    }
    return $directories;
}


/**
 * Flush the keys of this installation in Redis/Valkey (sevenxValkeyCacheClear::plan()): the view caches and
 * cache-blocks of every siteaccess and the compiled INI arrays, even if the sevenx_valkey_cache extension is
 * disabled. With --all-installations every key under KeyPrefix, of every installation on the server.
 */
function flushValkeyCache( eZCLI $cli, array $siteAccesses, $allInstallations = false, $dryRun = false )
{
    $settings = valkeyCacheSettings();
    $host = $settings['Host'];
    $port = (int)$settings['Port'];
    $db   = (int)$settings['Database'];
    $iniRoot = sevenxValkeyINICache::installationRoot();
    $plan = sevenxValkeyCacheClear::plan( $settings, $siteAccesses, eZSys::rootDir(), $iniRoot,
                                          sevenxValkeyINICache::databaseOfSettings( $iniRoot ), php_uname( 'n' ),
                                          $allInstallations );
    $patterns = implode( ', ', sevenxValkeyCacheClear::patterns( $plan ) );

    if ( $allInstallations )
    {
        $cli->warning( "--all-installations: every key under {$plan['basePrefix']} is flushed, also the cache entries " .
                       "of every other installation that uses this Valkey server and key prefix." );
    }

    if ( $dryRun )
    {
        $cli->output( "Would connect to Redis/Valkey at $host:$port db $db and flush keys matching: $patterns" );
        return;
    }

    if ( !class_exists( 'Redis' ) )
    {
        $cli->warning( "PHP redis extension is not available; skipping Valkey flush." );
        return;
    }

    try
    {
        $redis = new Redis();
        $redis->connect( $host, $port );
        $redis->select( $db );
        $deleted = sevenxValkeyCacheClear::flush( $redis, $plan );
        $redis->close();

        $cli->output( "Flushed $deleted Redis/Valkey key(s) matching $patterns" );
    }
    catch ( Exception $e )
    {
        $cli->error( "Could not flush Redis/Valkey cache: " . $e->getMessage() );
    }
}


/**
 * Read the extension's valkeycache.ini.append.php and the global override directly so this script works
 * even when the sevenx_valkey_cache extension is disabled and its settings are
 * not loaded through eZINI.
 */
function valkeyCacheSettings()
{
    $defaults = array(
        'Host'      => '127.0.0.1',
        'Port'      => 6379,
        'Database'  => 0,
        'KeyPrefix' => 'sevenx_valkey_cache:',
        'InstallationHash' => 'auto',
    );

    // Required directly: this script runs while the extension is disabled, so no autoload knows the class.
    if ( !class_exists( 'sevenxValkeyCacheSettingsFile' ) )
        require_once __DIR__ . '/../../classes/sevenxvalkeycachesettingsfile.php';

    return sevenxValkeyCacheSettingsFile::read( $defaults, eZSys::rootDir() );
}
