<?php
/**
 * The clear script's logic (sevenxValkeyCacheClear): it deletes only the keys of its own installation (two
 * installations on one Valkey with the default key prefix, only one is cleared), and the autoload exclude list keeps
 * every extension that some siteaccess activates through ActiveAccessExtensions[]. Kernel-less and Valkey-less: INI
 * objects and the connection are stand-ins.
 *   phpunit tests/sevenxValkeyCacheClearTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

require_once __DIR__ . '/../classes/sevenxvalkeycacheclear.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

/** hasVariable()/variable() of eZINI over a nested array. */
class sevenxValkeyCacheClearTestIni
{
    private $values;

    public function __construct( array $values )
    {
        $this->values = $values;
    }

    public function hasVariable( $section, $name )
    {
        return isset( $this->values[$section] ) && array_key_exists( $name, $this->values[$section] );
    }

    public function variable( $section, $name )
    {
        return $this->hasVariable( $section, $name ) ? $this->values[$section][$name] : false;
    }
}

class sevenxValkeyCacheClearTest extends PHPUnit\Framework\TestCase
{
    const ROOT = '/var/www/site';

    private function settings( $installationHash = 'auto', $shared = 'disabled' )
    {
        return array( 'KeyPrefix' => 'sevenx_valkey_cache:', 'InstallationHash' => $installationHash,
                      'IniSharedAcrossHosts' => $shared );
    }

    private function siteAccess( $database, $siteName, $server = 'db1', $port = '3306' )
    {
        return array( 'server' => $server, 'port' => $port, 'database' => $database, 'siteName' => $siteName );
    }

    private function plan( $root, array $siteAccesses, $settings = null, $all = false )
    {
        return sevenxValkeyCacheClear::plan( $settings ?: $this->settings(), $siteAccesses, $root, $root, 'db1||' . basename( $root ),
                                             'cli-host', $all );
    }

    // ---- exclude list -----------------------------------------------------------------------------------------

    public function testOnlyExtensionsActiveNowhereAreExcluded()
    {
        $this->assertSame( 'extension/old,extension/unused',
            sevenxValkeyCacheClear::excludeList( array( 'base', 'old', 'adminonly', 'unused' ),
                                                 array( 'base', 'adminonly' ) ) );
        $this->assertSame( '', sevenxValkeyCacheClear::excludeList( array( 'base' ), array( 'base' ) ) );
    }

    public function testAnExtensionActiveForOneSiteaccessStaysAutoloadable()
    {
        $site = new sevenxValkeyCacheClearTestIni( array(
            'ExtensionSettings' => array( 'ActiveExtensions' => array( 'base' ) ),
            'SiteAccessSettings' => array( 'AvailableSiteAccessList' => array( 'front', 'admin' ),
                                           'RelatedSiteAccessList' => array( 'front', 'related' ) ),
        ) );
        $inis = array(
            'front' => new sevenxValkeyCacheClearTestIni( array(
                'DatabaseSettings' => array( 'Server' => 'db1', 'Port' => '3306', 'Database' => 'site' ),
                'SiteSettings' => array( 'SiteName' => 'Site' ) ) ),
            'admin' => new sevenxValkeyCacheClearTestIni( array(
                'ExtensionSettings' => array( 'ActiveAccessExtensions' => array( 'adminonly' ) ),
                'DatabaseSettings' => array( 'Server' => 'db1', 'Port' => '3306', 'Database' => 'site' ),
                'SiteSettings' => array( 'SiteName' => 'Site Admin' ) ) ),
            'related' => new sevenxValkeyCacheClearTestIni( array(
                'ExtensionSettings' => array( 'ActiveAccessExtensions' => 'relatedonly' ) ) ),
        );
        $asked = array();
        $found = sevenxValkeyCacheClear::collectSiteAccesses( $site, 'front',
            function ( $name ) use ( $inis, &$asked ) { $asked[] = $name; return $inis[$name]; },
            function ( $message ) { $this->fail( "unexpected warning: $message" ); } );

        $this->assertSame( array( 'front', 'admin', 'related' ), $asked, 'each siteaccess once, the running one first' );
        $this->assertTrue( $found['complete'] );
        $this->assertSame( array( 'base', 'adminonly', 'relatedonly' ), $found['activeExtensions'] );
        $this->assertSame( array( $this->siteAccess( 'site', 'Site' ), $this->siteAccess( 'site', 'Site Admin' ),
                                  $this->siteAccess( '', '', '', '' ) ), $found['siteAccesses'] );
        $this->assertSame( 'extension/unused',
            sevenxValkeyCacheClear::excludeList( array( 'base', 'adminonly', 'relatedonly', 'unused' ), $found['activeExtensions'],
                                                 $found['complete'] ) );
    }

    public function testAnUnreadableSiteaccessExcludesNothing()
    {
        $site = new sevenxValkeyCacheClearTestIni( array(
            'ExtensionSettings' => array( 'ActiveExtensions' => array( 'base' ) ),
            'SiteAccessSettings' => array( 'AvailableSiteAccessList' => array( 'front', 'broken', 'missing' ) ),
        ) );
        $warnings = array();
        $found = sevenxValkeyCacheClear::collectSiteAccesses( $site, '',
            function ( $name ) {
                if ( $name === 'broken' )
                    throw new RuntimeException( 'no such folder' );
                return $name === 'missing' ? null : new sevenxValkeyCacheClearTestIni( array() );
            },
            function ( $message ) use ( &$warnings ) { $warnings[] = $message; } );

        $this->assertFalse( $found['complete'] );
        $this->assertCount( 2, $warnings );
        $this->assertStringContainsString( "'broken'", $warnings[0] );
        $this->assertStringContainsString( "'missing'", $warnings[1] );
        $this->assertSame( '', sevenxValkeyCacheClear::excludeList( array( 'base', 'unknown' ), $found['activeExtensions'], false ),
                           'what the unreadable siteaccess activates is unknown: better one extension too many in the map' );
    }

    // ---- key prefixes -----------------------------------------------------------------------------------------

    public function testBlockPrefixesAreThoseOfEverySiteaccessWithBothSerializers()
    {
        $front = sevenxValkeyCacheBlock::installationHash( 'db1', '3306', 'site', 'Site', self::ROOT );
        $admin = sevenxValkeyCacheBlock::installationHash( 'db1', '3306', 'site', 'Site Admin', self::ROOT );
        $this->assertSame(
            array( "kp:$front:i:", "kp:$front:p:", "kp:$admin:i:", "kp:$admin:p:" ),
            sevenxValkeyCacheClear::blockPrefixes( 'kp:', 'auto', array( $this->siteAccess( 'site', 'Site' ),
                $this->siteAccess( 'site', 'Site Admin' ), $this->siteAccess( 'site', 'Site' ) ), self::ROOT ) );
        $this->assertSame( array( 'kp:fixed:i:', 'kp:fixed:p:' ),
            sevenxValkeyCacheClear::blockPrefixes( 'kp', 'fixed', array( $this->siteAccess( 'a', 'A' ), $this->siteAccess( 'b', 'B' ) ), self::ROOT ) );
    }

    public function testIniPrefixesAreTheSharedOneAndThisHostsOne()
    {
        $database = 'db1||site';
        $this->assertSame(
            array( 'kp:' . sevenxValkeyINICache::installationHashOf( self::ROOT, '', $database, true ) . ':',
                   'kp:' . sevenxValkeyINICache::installationHashOf( self::ROOT, 'cli-host', $database, false ) . ':' ),
            sevenxValkeyCacheClear::iniPrefixes( 'kp:', 'auto', self::ROOT, $database, 'cli-host' ) );
        $this->assertSame( array( 'kp:fixed:' ), sevenxValkeyCacheClear::iniPrefixes( 'kp:', 'fixed', self::ROOT, $database, 'h' ) );
    }

    public function testAnEmptyInstallationHashNeverGivesTheBareKeyPrefix()
    {
        $plan = $this->plan( self::ROOT, array( $this->siteAccess( 'site', 'Site' ) ), $this->settings( '' ) );
        $this->assertSame( array( 'sevenx_valkey_cache:i:', 'sevenx_valkey_cache:p:', 'sevenx_valkey_cache:ini:' ), $plan['prefixes'] );
        $this->assertNotContains( 'sevenx_valkey_cache:', $plan['prefixes'] );
        foreach ( sevenxValkeyCacheClear::patterns( $plan ) as $pattern )
            $this->assertNotSame( 'sevenx_valkey_cache:*', $pattern );
    }

    public function testTheDryRunNamesEveryPattern()
    {
        $plan = $this->plan( self::ROOT, array( $this->siteAccess( 'site', 'Site' ) ), $this->settings( 'fixed' ) );
        $rootKey = sevenxValkeyINICache::rootKeyOf( self::ROOT );
        $this->assertSame( array(
            'sevenx_valkey_cache:fixed:i:*', 'sevenx_valkey_cache:fixed:p:*', 'sevenx_valkey_cache:fixed:ini:*',
            'sevenx_valkey_cache:fixed:ini',
            "sevenx_valkey_cache:inigen:$rootKey", "sevenx_valkey_cache:inikeys:$rootKey",
        ), sevenxValkeyCacheClear::patterns( $plan ) );
        $this->assertSame( array( 'sevenx_valkey_cache:*' ), sevenxValkeyCacheClear::patterns( $this->plan( self::ROOT, array(), null, true ) ) );
    }

    // ---- the clear itself -------------------------------------------------------------------------------------

    /** The keys one installation writes: blocks of two siteaccesses with both serializers and the INI cache's. */
    private function writeInstallation( InMemoryRedis $redis, $root )
    {
        $siteAccesses = array( $this->siteAccess( basename( $root ), 'Site' ), $this->siteAccess( basename( $root ), 'Site Admin' ) );
        $plan = $this->plan( $root, $siteAccesses );
        foreach ( $plan['prefixes'] as $prefix )
            $redis->set( $prefix . 'entry', 'value' );
        foreach ( $plan['keys'] as $key )
        {
            if ( $key === $plan['indexKey'] )
                $redis->sAdd( $key, 'member' );
            else
                $redis->set( $key, 'value' );
        }
        return $plan;
    }

    public function testOnlyThisInstallationIsClearedOnASharedServer()
    {
        $redis = new InMemoryRedis();
        $this->writeInstallation( $redis, '/var/www/other' );
        $redis->set( 'unrelated', 'value' );
        $others = $redis->keys();
        $mine = $this->writeInstallation( $redis, '/var/www/mine' );
        $ownKeys = count( $redis->keys() ) - count( $others );
        $this->assertSame( 10, $ownKeys, 'four block prefixes, two INI prefixes, two INI hash keys, generation, index set' );

        $this->assertSame( $ownKeys, sevenxValkeyCacheClear::flush( $redis, $mine ) );

        $this->assertSame( $others, $redis->keys(), "the other installation's keys remain, and only they" );
    }

    public function testTheIndexSetOfOlderVersionsIsFollowedWithinTheKeyPrefixOnly()
    {
        $redis = new InMemoryRedis();
        $plan = $this->plan( self::ROOT, array( $this->siteAccess( 'site', 'Site' ) ) );
        $redis->sAdd( $plan['indexKey'], 'sevenx_valkey_cache:webhost:ini' );
        $redis->sAdd( $plan['indexKey'], 'foreign:webhost:ini' );
        $redis->sAdd( $plan['indexKey'], 'sevenx_valkey_cache:webhost:not-ini' );
        foreach ( array( 'sevenx_valkey_cache:webhost:ini', 'foreign:webhost:ini', 'sevenx_valkey_cache:webhost:not-ini' ) as $key )
            $redis->set( $key, 'value' );

        sevenxValkeyCacheClear::flush( $redis, $plan );

        $this->assertSame( array( 'foreign:webhost:ini', 'sevenx_valkey_cache:webhost:not-ini' ), $redis->keys() );
    }

    public function testAllInstallationsClearsTheWholeKeyPrefix()
    {
        $redis = new InMemoryRedis();
        $this->writeInstallation( $redis, '/var/www/mine' );
        $this->writeInstallation( $redis, '/var/www/other' );
        $redis->set( 'unrelated', 'value' );

        sevenxValkeyCacheClear::flush( $redis, $this->plan( '/var/www/mine', array(), null, true ) );

        $this->assertSame( array( 'unrelated' ), $redis->keys() );
    }
}
