<?php
/**
 * The key prefixes a clear of the view caches and cache-blocks covers (sevenxValkeyCacheBlock::installationPrefixes()):
 * every siteaccess of the installation, not only the one ezcache.php runs for. With InstallationHash=auto each
 * siteaccess has a prefix of its own (its database server, port, name and site name), and --clear-id=content used to clear only that of
 * the siteaccess it ran for. DB-less and Valkey-less: only the static parts are tested.
 *   phpunit tests/sevenxValkeyCacheBlockInstallationPrefixesTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockInstallationPrefixesTest extends PHPUnit\Framework\TestCase
{
    const SERVER = '127.0.0.1:6379/0';

    public function testTheAutoHashIsOfDatabaseServerPortNameSiteNameAndRoot()
    {
        $this->assertSame( substr( hash( 'sha256', 'db1.example.com|5432|xa_alpha|Site|/var/www/site' ), 0, 12 ),
                           sevenxValkeyCacheBlock::installationHash( 'db1.example.com', '5432', 'xa_alpha', 'Site', '/var/www/site' ) );
        $this->assertSame( substr( hash( 'sha256', '||||/var/www/site' ), 0, 12 ),
                           sevenxValkeyCacheBlock::installationHash( '', '', ' ', '', '/var/www/site' ),
                           'no database and no site name: still a hash, of the root, the same for every web host' );
        $this->assertSame( 'sevenx_valkey_cache:abc:', sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache:', 'abc' ) );
        $this->assertSame( 'sevenx_valkey_cache:', sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', '' ) );
    }

    public function testInstallationsDifferUnlessDatabaseServerNameSiteNameAndRootAreAllEqual()
    {
        // staging and production: same database name and site name, other database hosts, one Valkey, default prefix
        $production = sevenxValkeyCacheBlock::installationHash( 'db-prod', '3306', 'site', 'Site', '/var/www/site' );
        $staging = sevenxValkeyCacheBlock::installationHash( 'db-staging', '3306', 'site', 'Site', '/var/www/site' );
        $this->assertNotSame( $production, $staging );
        $this->assertNotSame( $production, sevenxValkeyCacheBlock::installationHash( 'db-prod', '3307', 'site', 'Site', '/var/www/site' ) );
        $this->assertNotSame( $production, sevenxValkeyCacheBlock::installationHash( 'db-prod', '3306', 'site2', 'Site', '/var/www/site' ) );
        $this->assertNotSame( $production, sevenxValkeyCacheBlock::installationHash( 'db-prod', '3306', 'site', 'Site 2', '/var/www/site' ) );
        $this->assertNotSame( $production, sevenxValkeyCacheBlock::installationHash( 'db-prod', '3306', 'site', 'Site', '/var/www/other' ) );
        $this->assertSame( $production, sevenxValkeyCacheBlock::installationHash( ' db-prod ', '3306', 'site', 'Site ', '/var/www/site' ),
                           'equal settings, equal hash: every web host and the CLI of one installation share the keys' );

        // and neither serves nor purges the other's entries
        $redis = new InMemoryRedis();
        $p = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', $production ) . 'i:';
        $s = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', $staging ) . 'i:';
        $prodBlock = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => $p, 'localCache' => false ) );
        $stagingBlock = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => $s, 'localCache' => false ) );
        $prodBlock->put( 'view', 'production', 120, 0, 9 );
        $this->assertFalse( $stagingBlock->get( 'view', false ) );
        $stagingBlock->purgeByNode( 9 );
        $stagingBlock->clearBlocks();
        $this->assertSame( 'production', $prodBlock->get( 'view', false ) );
    }

    public function testTheSerializerMarker()
    {
        $this->assertSame( 'i', sevenxValkeyCacheBlock::serializerMarker( 2 ), 'igbinary' );
        $this->assertSame( 'p', sevenxValkeyCacheBlock::serializerMarker( 1 ), 'the PHP serializer' );
    }

    public function testProcessesWithAnotherSerializerDoNotReadEachOthersEntries()
    {
        $redis = new InMemoryRedis();
        $base = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', 'expfixed' );
        $web = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => $base . sevenxValkeyCacheBlock::serializerMarker( 2 ) . ':', 'localCache' => false ) );
        $cli = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => $base . sevenxValkeyCacheBlock::serializerMarker( 1 ) . ':', 'localCache' => false ) );
        $web->put( 'view', 'from igbinary' );
        $this->assertFalse( $cli->get( 'view', false ), 'a fixed InstallationHash gets the marker too' );
        $cli->put( 'view', 'from serialize' );
        $this->assertSame( 'from igbinary', $web->get( 'view', false ) );
        $this->assertSame( 'from serialize', $cli->get( 'view', false ) );
    }

    public function testMarkedPrefixesCoverBothSerializersOfEverySiteaccessOwnFirst()
    {
        $this->assertSame( array( 'kp:a:p:', 'kp:a:i:', 'kp:b:i:', 'kp:b:p:' ),
                           sevenxValkeyCacheBlock::markedPrefixes( array( 'kp:a:', 'kp:b:', 'kp:a:' ), 'p' ) );
        $this->assertSame( array( 'kp:a:i:', 'kp:a:p:' ), sevenxValkeyCacheBlock::markedPrefixes( array( 'kp:a:' ), 'i' ) );
    }

    public function testAClearOrPurgeFromEitherSerializerReachesTheEntriesOfBoth()
    {
        $redis = new InMemoryRedis();
        $prefixes = sevenxValkeyCacheBlock::markedPrefixes( array( 'kp:a:', 'kp:b:' ), 'p' );
        $web = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => 'kp:a:i:', 'localCache' => false ) );
        $front = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => 'kp:b:i:', 'localCache' => false ) );
        $cli = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => 'kp:a:p:', 'prefixes' => $prefixes, 'localCache' => false ) );

        $web->put( 'admin', 'A', 120, 0, 9 );
        $front->put( 'front', 'F', 120, 0, 9 );
        $this->assertTrue( $cli->purgeByNode( 9 ) );
        $this->assertFalse( $web->get( 'admin', false ) );
        $this->assertFalse( $front->get( 'front', false ) );

        $web->put( 'admin', 'A' );
        $front->put( 'front', 'F' );
        $redis->set( 'kp:a:ini', 'compiled INI arrays of a fixed InstallationHash' );
        $this->assertTrue( $cli->clearBlocks() );
        $this->assertSame( array( 'kp:a:ini' ), $redis->keys() );
    }

    public function testSiteaccessesWithTheirOwnSiteNameEachHaveAPrefixAndAllAreCleared()
    {
        $front = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( 'h', '', 'db', 'Front', '/r' ) );
        $admin = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( 'h', '', 'db', 'Admin', '/r' ) );
        $this->assertNotSame( $front, $admin, 'two site names, two prefixes: the reason a clear of one missed the other' );

        $prefixes = sevenxValkeyCacheBlock::prefixesOnServer( $admin, self::SERVER, array(
            array( 'server' => self::SERVER, 'prefix' => $admin ),
            array( 'server' => self::SERVER, 'prefix' => $front ),
            array( 'server' => self::SERVER, 'prefix' => $front ),
        ) );
        $this->assertSame( array( $admin, $front ), $prefixes, 'its own first, each once' );
    }

    public function testASharedFixedHashIsOnePrefix()
    {
        $p = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', 'expearth6015' );
        $this->assertSame( array( $p ), sevenxValkeyCacheBlock::prefixesOnServer( $p, self::SERVER, array(
            array( 'server' => self::SERVER, 'prefix' => $p ), array( 'server' => self::SERVER, 'prefix' => $p ) ) ) );
    }

    public function testAPublishInTheAdminPurgesTheFrontSiteaccessesOfTheSameDatabaseOnly()
    {
        // se7enx.com, 2026-11-29: an editor published in admin7x ("7x Admin!"), and network.se7enx.com (sevenx_xne,
        // "Exponential Network") and se7enx.com (se7enx, "7x") kept serving the old page from their own prefixes
        $db = 'pgsql|10.77.0.2|5432|exp_com';
        $admin = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( '10.77.0.2', '5432', 'exp_com', '7x Admin!', '/r' ) );
        $network = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( '10.77.0.2', '5432', 'exp_com', 'Exponential Network', '/r' ) );
        $site = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( '10.77.0.2', '5432', 'exp_com', '7x', '/r' ) );
        $otherSite = sevenxValkeyCacheBlock::keyPrefix( 'sevenx_valkey_cache', sevenxValkeyCacheBlock::installationHash( '10.77.0.2', '5432', 'other_db', 'Other', '/r' ) );
        $prefixes = sevenxValkeyCacheBlock::prefixesOnServer( $admin, self::SERVER, array(
            array( 'server' => self::SERVER, 'prefix' => $network, 'database' => $db ),
            array( 'server' => self::SERVER, 'prefix' => $site, 'database' => $db ),
            array( 'server' => self::SERVER, 'prefix' => $otherSite, 'database' => 'pgsql|10.77.0.2|5432|other_db' ),
        ), $db );
        $this->assertSame( array( $admin, $network, $site ), $prefixes, 'both front siteaccesses, not the one of another database' );
        $this->assertCount( 4, sevenxValkeyCacheBlock::prefixesOnServer( $admin, self::SERVER, array(
            array( 'server' => self::SERVER, 'prefix' => $network, 'database' => $db ),
            array( 'server' => self::SERVER, 'prefix' => $site, 'database' => $db ),
            array( 'server' => self::SERVER, 'prefix' => $otherSite, 'database' => 'pgsql|10.77.0.2|5432|other_db' ),
        ) ), 'without the database to compare, as 1.0.2.7 did' );
    }

    public function testAnotherServerOrNoPrefixIsLeftOut()
    {
        $own = 'sevenx_valkey_cache:aaaa:';
        $this->assertSame( array( $own ), sevenxValkeyCacheBlock::prefixesOnServer( $own, self::SERVER, array(
            array( 'server' => '10.0.0.9:6379/0', 'prefix' => 'sevenx_valkey_cache:bbbb:' ),
            array( 'server' => '127.0.0.1:6379/1', 'prefix' => 'sevenx_valkey_cache:cccc:' ),
            array( 'server' => self::SERVER, 'prefix' => null ),
            array( 'server' => self::SERVER, 'prefix' => '' ),
            array( 'prefix' => 'sevenx_valkey_cache:dddd:' ),
        ) ) );
    }
}
