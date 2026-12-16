<?php
/**
 * sevenxValkeyCacheBlock against a real Valkey or Redis: the miss that takes the generation lock, put, the hit, the
 * purge by node, the lock as a set-if-absent key, EXPIRE with the GT option, and an index that outlives a shorter
 * entry written after a longer one. The keys are written under a prefix of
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
        // cluster mode (1.0.2.17): VALKEY_TEST_CLUSTER_SEEDS=host:port,host:port,... and optional VALKEY_TEST_USER /
        // VALKEY_TEST_PASSWORD; every key of the run carries one hash tag, as the block cache's keys do on a cluster
        $seeds = getenv( 'VALKEY_TEST_CLUSTER_SEEDS' );
        if ( $seeds )
        {
            if ( !class_exists( 'RedisCluster' ) )
                $this->markTestSkipped( 'needs the PHP redis extension with RedisCluster' );
            $auth = getenv( 'VALKEY_TEST_PASSWORD' ) ? ( getenv( 'VALKEY_TEST_USER' ) ? array( getenv( 'VALKEY_TEST_USER' ), getenv( 'VALKEY_TEST_PASSWORD' ) ) : getenv( 'VALKEY_TEST_PASSWORD' ) ) : null;
            try
            {
                $this->redis = new RedisCluster( null, explode( ',', $seeds ), 2.0, 2.0, false, $auth );
            }
            catch ( Exception $e )
            {
                $this->markTestSkipped( 'the Valkey cluster at ' . $seeds . ' does not answer: ' . $e->getMessage() );
            }
            $this->base = sevenxValkeyCacheBlock::clusterPrefix( 'svc-test-' . bin2hex( random_bytes( 6 ) ) . ':' );
            return;
        }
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

    public function testPurgeByNodeRemovesTheEntryAndTheIndex()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'node view' );
        $index = $this->base . 'zidx:node:4563';

        $block->put( 'node view', 'content', null, 0, 4563 );
        $this->assertSame( 1, (int) $this->redis->exists( $key ) );
        $this->assertSame( 0, (int) $this->redis->exists( $key . ':meta' ) );
        $this->assertContains( $key, $this->redis->zRangeByScore( $index, '-inf', '+inf' ) );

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

    public function testALateWriterLeavesTheLockAndOnlyTheHolderReleasesIt()
    {
        $this->lateWriter();
    }

    public function testTheLockTokenIsComparedWithTheSerializerSwitchedOn()
    {
        $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP );
        try
        {
            $this->lateWriter();
        }
        finally
        {
            $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE );
        }
    }

    private function lateWriter()
    {
        $a = $this->block();
        $b = $this->block();
        $lock = $a->cacheKeysToKey( 'late' ) . ':lock';

        $this->assertFalse( $a->get( 'late' ) );
        $token = $this->redis->get( $lock );
        $this->assertNotFalse( $token );

        $this->assertTrue( $b->put( 'late', 'B' ) );
        $this->assertSame( $token, $this->redis->get( $lock ), 'a writer without the lock leaves it in place' );

        $this->assertTrue( $a->put( 'late', 'A' ) );
        $this->assertSame( 0, (int) $this->redis->exists( $lock ), 'the holder releases it' );
        $this->assertTrue( $a->isEnabled() );

        // a held lock that expired and was taken by another request survives the release of the first holder
        $this->assertFalse( $a->get( 'gone' ) );
        $other = $a->cacheKeysToKey( 'gone' ) . ':lock';
        $this->redis->del( $other );
        $this->assertFalse( $b->get( 'gone' ) );
        $tokenB = $this->redis->get( $other );
        $this->assertTrue( $a->releaseHeldLocks() );
        $this->assertSame( $tokenB, $this->redis->get( $other ) );

        $this->assertTrue( $b->releaseHeldLocks() );
        $this->assertSame( 0, (int) $this->redis->exists( $other ), 'the shutdown release deletes its own token' );
        $this->assertTrue( $b->isEnabled() );
    }

    public function testExpireGtOnlyExtendsATtl()
    {
        $key = $this->base . 'ttl';
        $this->redis->setEx( $key, 100, '1' );

        $cluster = sevenxValkeyCacheBlock::isCluster( $this->redis );
        $raw = function ( ...$args ) use ( $cluster, $key ) {
            // a cluster sends a raw command to the node of a key, named first
            return $cluster ? $this->redis->rawCommand( $key, ...$args ) : $this->redis->rawCommand( ...$args );
        };
        $res = $raw( 'EXPIRE', $key, 1000, 'GT' );
        if ( $res === false )
            $this->markTestSkipped( 'the server does not support EXPIRE ... GT' );
        $this->assertSame( 1, (int) $res );
        $this->assertGreaterThan( 100, $this->redis->ttl( $key ) );

        $this->assertSame( 0, (int) $raw( 'EXPIRE', $key, 50, 'GT' ) );
        $this->assertGreaterThan( 100, $this->redis->ttl( $key ) );
    }

    public function testAShortEntryAfterALongOneKeepsTheIndexAliveWithExpireGt()
    {
        $info = sevenxValkeyCacheBlock::isCluster( $this->redis ) ? $this->redis->info( $this->base . 'probe', 'server' ) : $this->redis->info( 'server' );
        if ( !sevenxValkeyCacheBlock::versionSupportsExpireGt( isset( $info['redis_version'] ) ? $info['redis_version'] : '', phpversion( 'redis' ) ) )
            $this->markTestSkipped( 'the server does not support EXPIRE ... GT' );
        $this->shortAfterLong( $this->block() );
    }

    public function testAShortEntryAfterALongOneKeepsTheIndexAliveWithTheLuaFallback()
    {
        // the instance takes the server for an old one when INFO tells no version
        if ( sevenxValkeyCacheBlock::isCluster( $this->redis ) )
            $this->markTestSkipped( 'the stand-in hides RedisCluster from the instance; the Lua fallback runs on one server' );
        $redis = $this->redis;
        $old = new class( $redis ) {
            private $r;
            public function __construct( $r ) { $this->r = $r; }
            public function info( $section = null ) { return array(); }
            public function __call( $name, $args ) { return $this->r->$name( ...$args ); }
        };
        $this->shortAfterLong( sevenxValkeyCacheBlock::forTests( $old, array( 'prefix' => $this->base, 'localCache' => false ) ) );
    }

    public function testTheIndexWorksWithTheSerializerSwitchedOn()
    {
        $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP );
        try
        {
            $this->shortAfterLong( $this->block() );
        }
        finally
        {
            $this->redis->setOption( Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE );
        }
    }

    private function shortAfterLong( sevenxValkeyCacheBlock $block )
    {
        $index = $this->base . 'zidx:node:5';
        $this->assertTrue( $block->put( 'long', 'A', 3600, 0, 5 ) );
        $this->assertGreaterThan( 3590, $this->redis->ttl( $index ), 'a new index gets a TTL' );
        $this->assertTrue( $block->put( 'short', 'B', 60, 0, 5 ) );

        $this->assertGreaterThanOrEqual( 3540, $this->redis->ttl( $index ) );
        $this->assertCount( 2, $this->redis->zRangeByScore( $index, '-inf', '+inf' ) );

        $this->assertTrue( $block->purgeByNode( 5 ) );
        $this->assertFalse( $block->get( 'long', false ) );
        $this->assertSame( 0, (int) $this->redis->exists( $index ) );
    }

    public function testAListPurgeRemovesTheEntriesAndIndexesAndSkipsAMissingIndex()
    {
        $block = $this->block();
        $block->put( 'sub', 'S', null, 4560 );
        $block->put( 'node', 'N', null, 0, 4561 );
        $block->put( 'kept', 'K', null, 4570, 4571 );

        // 4569 has no index: RENAME answers "no such key" inside the pipeline, which is nothing to purge
        $this->assertTrue( $block->purgeIndexList( array( 4560, 4569 ), array( 4561 ) ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertSame( 0, (int) $this->redis->exists( $block->cacheKeysToKey( 'sub' ) ) );
        $this->assertSame( 0, (int) $this->redis->exists( $block->cacheKeysToKey( 'node' ) ) );
        $this->assertSame( 0, (int) $this->redis->exists( $this->base . 'zidx:subtree:4560' ) );
        $this->assertSame( 0, (int) $this->redis->exists( $this->base . 'zidx:node:4561' ) );
        $this->assertSame( 'K', $block->get( 'kept', false ) );
        $left = sevenxValkeyCacheBlock::isCluster( $this->redis )
            ? $this->redis->rawCommand( $this->base . 'probe', 'KEYS', $this->base . '*:purge:*' )
            : $this->redis->keys( $this->base . '*:purge:*' );
        $this->assertSame( array(), $left, 'no taken index is left' );
    }
}
