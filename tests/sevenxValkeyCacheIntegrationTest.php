<?php
/**
 * sevenxValkeyCacheBlock against a real Valkey or Redis: the miss that takes the generation lock, put, the hit, the
 * purge by node, the lock as a set-if-absent key, and EXPIRE with the GT option. The keys are written under a prefix of
 * the test's own in the database VALKEY_TEST_DB (default 15) and removed at the end.
 *   VALKEY_TEST_HOST=127.0.0.1 [VALKEY_TEST_PORT=6379] [VALKEY_TEST_DB=15] phpunit tests/sevenxValkeyCacheIntegrationTest.php
 * Skipped without VALKEY_TEST_HOST or the PHP redis extension.
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';

class sevenxValkeyCacheIntegrationTest extends PHPUnit\Framework\TestCase
{
    /** @var Redis */
    private $redis;
    private $base;

    protected function setUp(): void
    {
        $host = getenv( 'VALKEY_TEST_HOST' );
        if ( !$host || !extension_loaded( 'redis' ) || !class_exists( 'Redis' ) )
            $this->markTestSkipped( 'needs VALKEY_TEST_HOST and the PHP redis extension' );
        $this->redis = new Redis();
        try
        {
            $this->redis->connect( $host, (int) ( getenv( 'VALKEY_TEST_PORT' ) ?: 6379 ), 2.0 );
            $this->redis->select( (int) ( getenv( 'VALKEY_TEST_DB' ) ?: 15 ) );
        }
        catch ( Exception $e )
        {
            $this->markTestSkipped( 'Valkey at ' . $host . ' does not answer: ' . $e->getMessage() );
        }
        $this->base = 'svc-test-' . bin2hex( random_bytes( 6 ) ) . ':';
    }

    protected function tearDown(): void
    {
        if ( $this->redis && $this->base )
            sevenxValkeyCacheBlock::deleteKeys( $this->redis, $this->base );
        parent::tearDown();
    }

    private function block( array $settings = array() )
    {
        return sevenxValkeyCacheBlock::forTests( $this->redis, $settings + array( 'prefix' => $this->base, 'localCache' => false ) );
    }

    public function testMissTakesTheLockPutStoresAndReleasesItAndGetHits()
    {
        $block = $this->block( array( 'ttl' => 600, 'lockTtl' => 30 ) );
        $key = $block->cacheKeysToKey( 'page' );

        $this->assertFalse( $block->get( 'page' ) );
        $this->assertSame( 1, (int) $this->redis->exists( $key . ':lock' ) );
        $this->assertGreaterThan( 0, $this->redis->ttl( $key . ':lock' ) );
        $this->assertLessThanOrEqual( 30, $this->redis->ttl( $key . ':lock' ) );

        $this->assertTrue( $block->put( 'page', 'content' ) );
        $this->assertSame( 0, (int) $this->redis->exists( $key . ':lock' ) );
        $this->assertSame( 'content', $this->redis->get( $key ) );
        $this->assertGreaterThan( 0, $this->redis->ttl( $key ) );
        $this->assertLessThanOrEqual( 600, $this->redis->ttl( $key ) );

        $this->assertSame( 'content', $block->get( 'page' ) );
        $this->assertSame( 'content', $block->get( 'page', false ) );
    }

    public function testPurgeByNodeRemovesTheEntryItsMetaAndTheIndex()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'node view' );
        $index = $this->base . 'idx:node:4563';

        $block->put( 'node view', 'content', null, 0, 4563 );
        $this->assertSame( 1, (int) $this->redis->exists( $key ) );
        $this->assertSame( 1, (int) $this->redis->exists( $key . ':meta' ) );
        $this->assertContains( $key, $this->redis->sMembers( $index ) );

        $this->assertTrue( $block->purgeByNode( 4563 ) );

        $this->assertSame( 0, (int) $this->redis->exists( $key ) );
        $this->assertSame( 0, (int) $this->redis->exists( $index ) );
        $this->assertFalse( $block->get( 'node view', false ) );
    }

    public function testTheLockIsSetIfAbsentSoASecondTakerDoesNotGetIt()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'locked' );

        $this->assertFalse( $block->get( 'locked' ) );
        $first = $this->redis->get( $key . ':lock' );

        $this->assertFalse( $this->redis->set( $key . ':lock', 'other', array( 'nx', 'ex' => 30 ) ) );
        $this->assertSame( $first, $this->redis->get( $key . ':lock' ) );
    }

    public function testExpireGtOnlyExtendsATtl()
    {
        $key = $this->base . 'ttl';
        $this->redis->setEx( $key, 100, '1' );

        $res = $this->redis->rawCommand( 'EXPIRE', $key, 1000, 'GT' );
        if ( $res === false )
            $this->markTestSkipped( 'the server does not support EXPIRE ... GT' );
        $this->assertSame( 1, (int) $res );
        $this->assertGreaterThan( 100, $this->redis->ttl( $key ) );

        $this->assertSame( 0, (int) $this->redis->rawCommand( 'EXPIRE', $key, 50, 'GT' ) );
        $this->assertGreaterThan( 100, $this->redis->ttl( $key ) );
    }
}
