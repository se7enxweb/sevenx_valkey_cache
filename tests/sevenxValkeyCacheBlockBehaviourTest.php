<?php
/**
 * Characterisation of sevenxValkeyCacheBlock as it behaves today, run against the in-memory connection fake
 * (tests/Fake/InMemoryRedis.php): the miss that takes the generation lock, put, the hit, the node and subtree
 * indexes and the purges. These tests pin the present behaviour so that a later change shows up as a deliberate edit
 * of a test. They need neither the kernel nor a server.
 *   phpunit tests/sevenxValkeyCacheBlockBehaviourTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockBehaviourTest extends PHPUnit\Framework\TestCase
{
    /** @var InMemoryRedis */
    private $redis;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
    }

    private function block( array $settings = array() )
    {
        $redis = $this->redis;
        return sevenxValkeyCacheBlock::forTests( $redis, $settings + array( 'clock' => function () use ( $redis ) { return $redis->now(); } ) );
    }

    public function testKeyIsThePrefixAndTheMd5OfTheSortedKeys()
    {
        $block = $this->block();
        $this->assertSame( $block->cacheKeysToKey( array( 'a' => 1, 'b' => 2 ) ), $block->cacheKeysToKey( array( 'b' => 2, 'a' => 1 ) ) );
        $this->assertSame( 'test:' . md5( serialize( 'plain' ) ), $block->cacheKeysToKey( 'plain' ) );
    }

    public function testMissTakesTheGenerationLockAndReturnsFalse()
    {
        $block = $this->block( array( 'lockTtl' => 30 ) );
        $key = $block->cacheKeysToKey( 'k' );

        $this->assertFalse( $block->get( 'k' ) );

        $this->assertSame( array( $key . ':lock' ), array_values( array_diff( $this->redis->keys(), array( $key ) ) ) );
        $this->assertSame( 30, $this->redis->ttl( $key . ':lock' ) );
        $this->assertFalse( $this->redis->get( $key ) );
    }

    public function testPutStoresTheEntryWithTheDefaultTtlAndReleasesTheLock()
    {
        $block = $this->block( array( 'ttl' => 600 ) );
        $key = $block->cacheKeysToKey( 'k' );
        $block->get( 'k' );

        $this->assertTrue( $block->put( 'k', 'content' ) );

        $this->assertSame( 'content', $this->redis->get( $key ) );
        $this->assertSame( 600, $this->redis->ttl( $key ) );
        $this->assertSame( -2, $this->redis->ttl( $key . ':lock' ) );
        $this->assertSame( array( $key ), $this->redis->keys() );
    }

    public function testNullOrNonPositiveTtlFallsBackToTheDefault()
    {
        $block = $this->block( array( 'ttl' => 600 ) );
        $block->put( 'a', 'x', null );
        $block->put( 'b', 'x', 0 );
        $block->put( 'c', 'x', 90 );

        $this->assertSame( 600, $this->redis->ttl( $block->cacheKeysToKey( 'a' ) ) );
        $this->assertSame( 600, $this->redis->ttl( $block->cacheKeysToKey( 'b' ) ) );
        $this->assertSame( 90, $this->redis->ttl( $block->cacheKeysToKey( 'c' ) ) );
    }

    public function testGetHitAfterPutReadsFromTheServerWithoutTheLocalCache()
    {
        $block = $this->block( array( 'localCache' => false ) );
        $block->put( 'k', array( 'html' => '<p>x</p>' ) );
        $this->redis->resetCalls();

        $this->assertSame( array( 'html' => '<p>x</p>' ), $block->get( 'k' ) );

        $this->assertCount( 1, $this->redis->callsTo( 'get' ) );
        $this->assertCount( 0, $this->redis->callsTo( 'set' ), 'a hit takes no lock' );
    }

    public function testLocalCacheServesTheSecondGetWithoutAServerCall()
    {
        $block = $this->block();
        $block->put( 'k', 'content' );
        $this->redis->resetCalls();

        $this->assertSame( 'content', $block->get( 'k' ) );
        $this->assertSame( 'content', $block->get( 'k' ) );

        $this->assertSame( 0, $this->redis->callCount() );
    }

    public function testEntryExpiresWithTheClock()
    {
        $block = $this->block( array( 'localCache' => false ) );
        $block->put( 'k', 'content', 60 );

        $this->redis->advance( 59 );
        $this->assertSame( 'content', $block->get( 'k', false ) );
        $this->redis->advance( 2 );
        $this->assertFalse( $block->get( 'k', false ) );
    }

    public function testGetWithoutLockOnAMissTakesNoLock()
    {
        $block = $this->block();

        $this->assertFalse( $block->get( 'k', false ) );

        $this->assertSame( array(), $this->redis->keys() );
        $this->assertCount( 0, $this->redis->callsTo( 'set' ) );
    }

    public function testGetWithoutLockOnAHitReturnsTheEntry()
    {
        $block = $this->block( array( 'localCache' => false ) );
        $block->put( 'k', 'content' );

        $this->assertSame( 'content', $block->get( 'k', false ) );
    }

    public function testPutWithIndexesWritesSortedIndexesWithTheEntryTtl()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'k' );

        $block->put( 'k', 'content', 120, 7, 9 );

        $this->assertSame( array( $key ), $this->redis->zRangeByScore( 'test:zidx:subtree:7', '-inf', '+inf' ) );
        $this->assertSame( array( $key ), $this->redis->zRangeByScore( 'test:zidx:node:9', '-inf', '+inf' ) );
        foreach ( array( 'test:zidx:subtree:7', 'test:zidx:node:9', $key ) as $k )
            $this->assertSame( 120, $this->redis->ttl( $k ), $k );
        $this->assertFalse( in_array( $key . ':meta', $this->redis->keys(), true ), 'no meta hash' );
    }

    public function testPutWithoutIndexesWritesNoMetaAndNoIndex()
    {
        $block = $this->block();
        $block->put( 'k', 'content' );

        $this->assertSame( array( $block->cacheKeysToKey( 'k' ) ), $this->redis->keys() );
    }

    public function testPutGoesThroughOnePipeline()
    {
        $block = $this->block();
        $block->put( 'k', 'content', 120, 7, 9 );

        $this->assertCount( 1, $this->redis->callsTo( 'multi' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'exec' ) );
        $this->assertSame( 2, $this->redis->callsTo( 'multi' )[0][1][0], 'a pipeline, not a transaction' );
    }

    public function testPurgeByNodeRemovesTheEntriesAndTheNodeIndexButNotTheLockOfAnotherRequest()
    {
        $block = $this->block();
        $a = $block->cacheKeysToKey( 'a' );
        $b = $block->cacheKeysToKey( 'b' );
        $other = $block->cacheKeysToKey( 'other' );
        $block->put( 'a', 'A', 120, 0, 9 );
        $block->put( 'b', 'B', 120, 0, 9 );
        $block->put( 'other', 'O', 120, 0, 10 );
        $this->redis->set( $a . ':lock', 'x' );

        $this->assertTrue( $block->purgeByNode( 9 ) );

        $this->assertSame( array( $a . ':lock', $other, 'test:zidx:node:10' ), $this->redis->keys() );
        $this->assertFalse( $this->redis->get( $b ) );
    }

    public function testPurgeByNodeAlsoDropsTheEntryFromTheLocalCache()
    {
        $block = $this->block();
        $block->put( 'a', 'A', 120, 0, 9 );
        $this->assertSame( 'A', $block->get( 'a' ) );

        $block->purgeByNode( 9 );

        $this->assertFalse( $block->get( 'a', false ) );
    }

    public function testPurgeBySubTreeRemovesTheEntriesAndTheSubtreeIndex()
    {
        $block = $this->block();
        $a = $block->cacheKeysToKey( 'a' );
        $block->put( 'a', 'A', 120, 7, 0 );

        $this->assertTrue( $block->purgeBySubTree( 7 ) );

        $this->assertSame( array(), $this->redis->keys() );
        $this->assertFalse( $this->redis->get( $a ) );
    }

    public function testPurgeByNodeLeavesTheSubtreeIndexOfTheSameEntryBehind()
    {
        // today: the other index is not cleaned when an entry goes by one of them; it expires with its TTL
        $block = $this->block();
        $a = $block->cacheKeysToKey( 'a' );
        $block->put( 'a', 'A', 120, 7, 9 );

        $block->purgeByNode( 9 );

        $this->assertSame( array( 'test:zidx:subtree:7' ), $this->redis->keys() );
        $this->assertSame( array( $a ), $this->redis->zRangeByScore( 'test:zidx:subtree:7', '-inf', '+inf' ) );
    }

    public function testPurgeByNodeWalksTheIndexOfEveryInstallationPrefix()
    {
        $block = $this->block( array( 'prefixes' => array( 'test:', 'other:' ) ) );
        $this->redis->zAdd( 'other:zidx:node:9', $this->redis->now() + 100, 'other:entry' );
        $this->redis->set( 'other:entry', 'O' );

        $block->purgeByNode( 9 );

        $this->assertSame( array(), $this->redis->keys() );
    }

    public function testPurgeByNodeWithoutAnIndexDoesNothingButDeleteTheEmptyIndex()
    {
        $block = $this->block();
        $block->put( 'a', 'A' );

        $this->assertTrue( $block->purgeByNode( 9 ) );

        $this->assertSame( array( $block->cacheKeysToKey( 'a' ) ), $this->redis->keys() );
    }

    public function testPurgeByKeyRemovesTheEntryOnlyAndNotTheLockOfAnotherRequest()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'k' );
        $block->put( 'k', 'content', 120, 0, 9 );
        $this->redis->set( $key . ':lock', 'x' );

        $this->assertTrue( $block->purgeByKey( $key ) );

        $this->assertSame( array( $key . ':lock', 'test:zidx:node:9' ), $this->redis->keys() );
    }

    public function testPurgeByCacheKeysDelegatesToPurgeByKey()
    {
        $block = $this->block();
        $block->put( 'k', 'content' );

        $this->assertTrue( $block->purge( 'k' ) );

        $this->assertSame( array(), $this->redis->keys() );
        $this->assertFalse( $block->get( 'k', false ) );
    }

    public function testGetWithNodeExpiryPrefetchesTheSmallIndexWithOneMGet()
    {
        $writer = $this->block();
        $writer->put( 'a', 'A', 120, 0, 9 );
        $writer->put( 'b', 'B', 120, 0, 9 );
        $reader = $this->block();
        $this->redis->resetCalls();

        $this->assertSame( 'A', $reader->get( 'a', true, 0, 9 ) );
        $this->assertSame( 'B', $reader->get( 'b', true, 0, 9 ) );

        $this->assertCount( 1, $this->redis->callsTo( 'mget' ) );
        $this->assertCount( 0, $this->redis->callsTo( 'get' ), 'both came from the prefetch' );
        $this->assertCount( 1, $this->redis->callsTo( 'zrangebyscore' ), 'the index is asked for once per request' );
    }

    public function testAnIndexLargerThanPrefetchMaxKeysIsNotPrefetched()
    {
        $writer = $this->block();
        $writer->put( 'a', 'A', 120, 0, 9 );
        $writer->put( 'b', 'B', 120, 0, 9 );
        $reader = $this->block( array( 'prefetchMaxKeys' => 1 ) );
        $this->redis->resetCalls();

        $this->assertSame( 'A', $reader->get( 'a', true, 0, 9 ) );

        $this->assertCount( 0, $this->redis->callsTo( 'mget' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'get' ) );
    }

    public function testFlushDeletesEveryKeyUnderThePrefixAndOnlyThose()
    {
        $block = $this->block();
        $block->put( 'a', 'A', 120, 7, 9 );
        $this->redis->set( 'unrelated:key', 'x' );

        $this->assertTrue( $block->flush() );

        $this->assertSame( array( 'unrelated:key' ), $this->redis->keys() );
    }

    public function testClearBlocksKeepsTheIniKeys()
    {
        $block = $this->block();
        $block->put( 'a', 'A', 120, 7, 9 );
        $this->redis->set( 'test:ini:site.ini', 'compiled' );
        $this->redis->set( 'test:inigen:x', 'x' );

        $this->assertTrue( $block->clearBlocks() );

        $this->assertSame( array( 'test:ini:site.ini', 'test:inigen:x' ), $this->redis->keys() );
    }
}
