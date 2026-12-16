<?php
/**
 * sevenxValkeyClusterFileHandler and sevenxValkeyExpiryStorage inside an Exponential 6.0.15 installation, against a
 * real Valkey server: entries shared by two "instances" (an empty local disk on the second), local copies refreshed
 * when the entry changes, node view cache clears by directory index, clear-all by generation, the stale entry while
 * another instance regenerates, a lock that ends with its holder, and expiry timestamps that never go down.
 *
 * Runs with the kernel's PHPUnit, the extension in extension/sevenx_valkey_cache (and sevenx_valkey), and a server:
 *   VALKEY_TEST_HOST=127.0.0.1 [VALKEY_TEST_PORT=6379 VALKEY_TEST_USER=... VALKEY_TEST_PASSWORD=...] \
 *   php vendor/bin/phpunit extension/sevenx_valkey_cache/tests/kernel/sevenxValkeyClusterFileHandlerKernelTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package sevenx_valkey_cache
 */

class sevenxValkeyClusterFileHandlerKernelTest extends ezpTestCase
{
    private $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $seeds = getenv( 'VALKEY_TEST_CLUSTER_SEEDS' );
        if ( ( !getenv( 'VALKEY_TEST_HOST' ) && !$seeds ) || !extension_loaded( 'redis' ) || !class_exists( 'sevenxValkeyConnection' ) )
            $this->markTestSkipped( 'Needs VALKEY_TEST_HOST (or VALKEY_TEST_CLUSTER_SEEDS), the redis extension and sevenx_valkey 1.0.7' );
        if ( $seeds )
        {
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Mode', 'cluster' );
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Seeds', explode( ',', $seeds ) );
        }
        else
        {
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Host', getenv( 'VALKEY_TEST_HOST' ) );
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Port', getenv( 'VALKEY_TEST_PORT' ) ?: '6379' );
        }
        if ( getenv( 'VALKEY_TEST_USER' ) )
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Username', getenv( 'VALKEY_TEST_USER' ) );
        if ( getenv( 'VALKEY_TEST_PASSWORD' ) )
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'PasswordEnvVar', 'VALKEY_TEST_PASSWORD' );
        ezpINIHelper::setINISetting( 'valkeycache.ini', 'ValkeyCacheSettings', 'KeyPrefix', 'exptest-' . bin2hex( random_bytes( 4 ) ) . ':' );
        ezpINIHelper::setINISetting( 'valkeycache.ini', 'ValkeyCacheSettings', 'InstallationHash', '' );
        ezpINIHelper::setINISetting( 'valkeycache.ini', 'ValkeyCacheSettings', 'LockTTL', '2' );
        sevenxValkeyConnection::reset();
        sevenxValkeyClusterFileHandler::resetState();
        $this->dir = 'var/tmp/vkfh-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) ) . '/cache';
    }

    protected function tearDown(): void
    {
        if ( class_exists( 'sevenxValkeyClusterFileHandler', false ) && sevenxValkeyClusterFileHandler::redis() )
            sevenxValkeyClusterFileHandler::clearAll();
        ezpINIHelper::restoreINISettings();
        if ( $this->dir && is_dir( dirname( $this->dir ) ) )
            eZDir::recursiveDelete( dirname( $this->dir ) );
        if ( class_exists( 'sevenxValkeyConnection', false ) )
            sevenxValkeyConnection::reset();
        parent::tearDown();
    }

    /** Another instance: its local files are gone */
    private function emptyLocalDisk()
    {
        eZDir::recursiveDelete( $this->dir );
        clearstatcache();
    }

    public function testEntryIsSharedAndTheLocalCopyFollowsIt()
    {
        $path = $this->dir . '/content/site/full/2-abc.cache';
        $a = new sevenxValkeyClusterFileHandler();
        $a->fileStoreContents( $path, 'first' );
        $this->assertNotNull( sevenxValkeyClusterFileHandler::redis() );

        $this->emptyLocalDisk();
        $b = new sevenxValkeyClusterFileHandler( $path );
        $this->assertTrue( $b->exists(), 'a second instance finds the entry' );
        $this->assertSame( 'first', $b->fetchContents() );
        $this->assertFileExists( $path, 'a local copy is made for callers that need a file' );

        // the entry changes on another instance; this instance's copy is replaced
        $redis = sevenxValkeyClusterFileHandler::redis();
        $redis->hMSet( sevenxValkeyClusterFileHandler::entryKey( $path ), array( 'data' => 'second', 'mtime' => (string)( time() + 5 ), 'size' => '6' ) );
        $this->assertSame( 'second', ( new sevenxValkeyClusterFileHandler( $path ) )->fetchContents() );
    }

    public function testCompiledPhpEntryIsIncludedFromTheLocalCopy()
    {
        $path = $this->dir . '/compiled/x.php';
        ( new sevenxValkeyClusterFileHandler() )->fileStoreContents( $path, '<?php return 42;' );
        $this->emptyLocalDisk();
        $value = ( new sevenxValkeyClusterFileHandler( $path ) )->processFile( function ( $file ) {
            return include $file;
        } );
        $this->assertSame( 42, $value );
    }

    public function testNodeViewCacheClearDeletesExactlyItsEntries()
    {
        $handler = new sevenxValkeyClusterFileHandler();
        $handler->fileStoreContents( $this->dir . '/content/site/full/2-a.cache', 'node 2' );
        $handler->fileStoreContents( $this->dir . '/content/site/full/3-a.cache', 'node 3' );
        $handler->fileDeleteByDirList( array( 'full' ), $this->dir . '/content/site', '2-' );
        $this->emptyLocalDisk();
        $this->assertFalse( ( new sevenxValkeyClusterFileHandler( $this->dir . '/content/site/full/2-a.cache' ) )->exists() );
        $this->assertTrue( ( new sevenxValkeyClusterFileHandler( $this->dir . '/content/site/full/3-a.cache' ) )->exists() );
    }

    public function testClearAllSwitchesTheGenerationAtOnce()
    {
        $handler = new sevenxValkeyClusterFileHandler();
        for ( $i = 0; $i < 50; $i++ )
            $handler->fileStoreContents( $this->dir . "/template-block/$i.cache", "b$i" );
        $start = microtime( true );
        $this->assertNotFalse( sevenxValkeyClusterFileHandler::clearAll() );
        $this->assertLessThan( 1.0, microtime( true ) - $start );
        $this->emptyLocalDisk();
        $this->assertFalse( ( new sevenxValkeyClusterFileHandler( $this->dir . '/template-block/7.cache' ) )->exists() );
    }

    public function testADirectoryDeleteClearsWhatIsBelowIt()
    {
        $handler = new sevenxValkeyClusterFileHandler();
        $handler->fileStoreContents( $this->dir . '/user-info-cache/1/2.php', 'x' );
        $handler->fileDelete( $this->dir . '/user-info-cache' );
        $this->emptyLocalDisk();
        $this->assertFalse( ( new sevenxValkeyClusterFileHandler( $this->dir . '/user-info-cache/1/2.php' ) )->exists() );
    }

    public function testStaleEntryIsServedWhileAnotherInstanceRegenerates()
    {
        $path = $this->dir . '/content/site/full/9-a.cache';
        ( new sevenxValkeyClusterFileHandler() )->fileStoreContents( $path, 'old page' );
        $other = new sevenxValkeyClusterFileHandler( $path );
        $this->assertTrue( $other->_exclusiveLock( $path ), 'another instance starts regenerating' );

        $generated = false;
        $result = ( new sevenxValkeyClusterFileHandler( $path ) )->processCache(
            function ( $file, $mtime ) { return file_get_contents( $file ); },
            function ( $file ) use ( &$generated ) { $generated = true; return array( 'content' => 'new', 'binarydata' => 'new' ); },
            null, time() + 100 // everything before now+100 counts as expired
        );
        $this->assertSame( 'old page', $result, 'the expired entry is served' );
        $this->assertFalse( $generated );
        $other->_freeExclusiveLock( 'test' );
    }

    public function testALockEndsWithItsLifetime()
    {
        $path = $this->dir . '/content/site/full/10-a.cache';
        $holder = new sevenxValkeyClusterFileHandler( $path );
        $this->assertTrue( $holder->_exclusiveLock( $path ) );
        $start = microtime( true );
        $this->assertTrue( ( new sevenxValkeyClusterFileHandler( $path ) )->_exclusiveLock( $path ), 'taken after LockTTL' );
        $this->assertGreaterThan( 1.5, microtime( true ) - $start );
    }

    public function testExpiryStorageRaisesAndCounts()
    {
        $scope = $this->dir . '/expiry.php';
        $a = new sevenxValkeyExpiryStorage( $scope );
        $b = new sevenxValkeyExpiryStorage( $scope );
        $a->raise( array( 'content-view-cache' => 200 ) );
        $b->raise( array( 'content-view-cache' => 100, 'template-block-cache' => 300 ) );
        $this->assertSame( array( 'content-view-cache' => 200, 'template-block-cache' => 300 ), $a->load() );
        $this->assertSame( 1, $a->increment( 'n' ) );
        $this->assertSame( 2, $b->increment( 'n' ) );
        $this->assertSame( array( 'n' => 2, 'x' => null ), $a->values( array( 'n', 'x' ) ) );
        sevenxValkeyClusterFileHandler::clearAll();
        $this->assertSame( 200, ( new sevenxValkeyExpiryStorage( $scope ) )->load()['content-view-cache'], 'outside the generation' );
        sevenxValkeyClusterFileHandler::redis()->del( $a->key() );
    }

    public function testValkeyDownFallsBackToLocalFiles()
    {
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Host', '127.0.0.1' );
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Port', '1' );
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Mode', 'single' );
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Seeds', array() );
        sevenxValkeyConnection::reset();
        sevenxValkeyClusterFileHandler::resetState();
        $previous = eZDebug::instance()->setHandleType( eZDebug::HANDLE_NONE );
        try
        {
            $path = $this->dir . '/content/x.cache';
            ( new sevenxValkeyClusterFileHandler() )->fileStoreContents( $path, 'local' );
            $this->assertNull( sevenxValkeyClusterFileHandler::redis() );
            $this->assertSame( 'local', ( new sevenxValkeyClusterFileHandler( $path ) )->fetchContents() );
            $this->assertSame( array(), ( new sevenxValkeyExpiryStorage( 'x' ) )->load() );
        }
        finally
        {
            eZDebug::instance()->setHandleType( $previous );
        }
    }

    public function testPurgeOldRemovesOnlyEarlierGenerations()
    {
        $handler = new sevenxValkeyClusterFileHandler();
        $handler->fileStoreContents( $this->dir . '/old/1.cache', 'old' );
        sevenxValkeyClusterFileHandler::clearAll();
        $handler->fileStoreContents( $this->dir . '/new/1.cache', 'new' );
        $this->assertGreaterThanOrEqual( 2, sevenxValkeyClusterFileHandler::purgeOldGenerations( true ), 'entry and index of the old generation' );
        $removed = sevenxValkeyClusterFileHandler::purgeOldGenerations();
        $this->assertGreaterThanOrEqual( 2, $removed );
        $this->assertSame( 0, sevenxValkeyClusterFileHandler::purgeOldGenerations( true ) );
        $this->emptyLocalDisk();
        $this->assertSame( 'new', ( new sevenxValkeyClusterFileHandler( $this->dir . '/new/1.cache' ) )->fetchContents() );
    }
}
