<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// The node and subtree indexes are sorted sets scored by the moment each entry expires. An index lives as long as its
// longest-lived entry, whatever shorter entries are written after it (EXPIRE ... GT, or a Lua script on a server older
// than 7.0), and the members whose entry has expired are dropped at the next write and never read. Run against the
// in-memory connection fake with its clock.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockSortedIndexTest extends PHPUnit\Framework\TestCase
{
    /** @var InMemoryRedis */
    private $redis;
    private $hadRequestTime;
    private $requestTime;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->hadRequestTime = array_key_exists( 'REQUEST_TIME_FLOAT', $_SERVER );
        $this->requestTime = $this->hadRequestTime ? $_SERVER['REQUEST_TIME_FLOAT'] : null;
        $_SERVER['REQUEST_TIME_FLOAT'] = 1000.5;
    }

    protected function tearDown(): void
    {
        if ( $this->hadRequestTime )
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->requestTime;
        else
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
    }

    private function block( array $settings = array(), $redis = null )
    {
        $redis = $redis ?: $this->redis;
        return sevenxValkeyCacheBlock::forTests( $redis, $settings + array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) { throw new RuntimeException( 'unexpected error: ' . $m ); },
        ) );
    }

    /** The EXPIRE commands sent with a mode (NX, GT): a server before 7.0 rejects them. */
    private function expiresWithAMode( InMemoryRedis $redis )
    {
        return array_values( array_filter( $redis->callsTo( 'expire' ), function ( $c ) { return isset( $c[1][2] ); } ) );
    }

    public static function serverModes()
    {
        return array(
            'EXPIRE GT' => array( true, '6.3.0' ),
            'Lua fallback, server before 7.0' => array( false, '6.3.0' ),
            'Lua fallback, phpredis before 6.0' => array( true, '5.3.7' ),
        );
    }

    private function serverMode( $expireGt, $phpredis, array $settings = array() )
    {
        $this->redis->setExpireGtSupported( $expireGt );
        return $this->block( $settings + array( 'phpredisVersion' => $phpredis ) );
    }

    /** @dataProvider serverModes (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( 'serverModes' )]
    public function testAShortEntryWrittenLaterDoesNotShortenTheIndex( $expireGt, $phpredis )
    {
        $block = $this->serverMode( $expireGt, $phpredis );

        $block->put( 'a', 'A', 3600, 0, 5 );
        $this->assertSame( 3600, $this->redis->ttl( 'test:zidx:node:5' ), 'a new index gets the TTL of its first entry' );
        $this->redis->advance( 10 );
        $block->put( 'b', 'B', 60, 0, 5 );

        $this->assertGreaterThanOrEqual( 3540, $this->redis->ttl( 'test:zidx:node:5' ) );
    }

    /** @dataProvider serverModes (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( 'serverModes' )]
    public function testALongerEntryWrittenLaterExtendsTheIndex( $expireGt, $phpredis )
    {
        $block = $this->serverMode( $expireGt, $phpredis );

        $block->put( 'b', 'B', 60, 7, 0 );
        $block->put( 'a', 'A', 3600, 7, 0 );

        $this->assertSame( 3600, $this->redis->ttl( 'test:zidx:subtree:7' ) );
    }

    /** @dataProvider serverModes (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( 'serverModes' )]
    public function testShortEntryAfterLongEntry( $expireGt, $phpredis )
    {
        $block = $this->serverMode( $expireGt, $phpredis, array( 'localCache' => false ) );
        $block->put( 'a', 'A', 3600, 0, 5 );
        $block->put( 'b', 'B', 60, 0, 5 );

        $this->redis->advance( 120 );
        $this->assertTrue( $block->purgeByNode( 5 ) );

        $this->assertFalse( $block->get( 'a', false ) );
        $this->assertSame( array(), $this->redis->keys() );
    }

    /**
     * The case seen on a blog listing: many variants of one node written with the long view TTL, then one with a short
     * cache-block TTL. Before 1.0.2.14 that last write cut the index to its own TTL; once it had gone the index was gone
     * with it, and a purge of the node found only what was written after, leaving every older variant in place.
     * @dataProvider serverModes
     */
    #[PHPUnit\Framework\Attributes\DataProvider( 'serverModes' )]
    public function testAShortWriteAfterManyLongOnesLeavesEveryVariantPurgeable( $expireGt, $phpredis )
    {
        $block = $this->serverMode( $expireGt, $phpredis, array( 'localCache' => false ) );
        for ( $i = 1; $i <= 14; $i++ )
            $block->put( 'variant-' . $i, 'old ' . $i, 3600, 0, 62 );
        $block->put( 'short', 'S', 60, 0, 62 );

        $this->redis->advance( 300 );
        $block->put( 'after', 'A', 60, 0, 62 );
        // the expired short entry is pruned by that write; the 14 long ones and the new one stay listed
        $this->assertSame( 15, $this->redis->zCard( 'test:zidx:node:62' ), 'the index outlives its short entry' );

        $this->assertTrue( $block->purgeByNode( 62 ) );
        for ( $i = 1; $i <= 14; $i++ )
            $this->assertFalse( $block->get( 'variant-' . $i, false ), "variant $i is purged" );
        $this->assertSame( array(), $this->redis->keys() );
    }

    /** @dataProvider serverModes (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( 'serverModes' )]
    public function testBusyNodeKeepsNoMemberExpiredBeforeTheLastWrite( $expireGt, $phpredis )
    {
        $block = $this->serverMode( $expireGt, $phpredis );

        // a write every 31 s of entries that live 60 s: each write finds the one of two writes ago expired
        $previousWrite = null;
        for ( $i = 0; $i < 20; $i++ )
        {
            $block->put( 'variant ' . $i, 'x', 60, 9, 5 );
            foreach ( array( 'test:zidx:node:5', 'test:zidx:subtree:9' ) as $index )
            {
                $this->assertNotFalse( $this->redis->zScore( $index, $block->cacheKeysToKey( 'variant ' . $i ) ),
                                       "$index lists the entry just written" );
                $this->assertGreaterThanOrEqual( 1, $this->redis->zCard( $index ) );
                if ( $previousWrite !== null )
                    $this->assertSame( array(), $this->redis->zRangeByScore( $index, '-inf', '(' . $previousWrite ),
                                       "$index after write $i holds a member expired before the previous write" );
                // this write, the one before, and the one before that while within the prune grace (expired 2 s ago)
                $this->assertLessThanOrEqual( 3, $this->redis->zCard( $index ) );
            }
            $previousWrite = $this->redis->now();
            $this->redis->advance( 31 );
        }
    }

    public function testTheScoreIsTheMomentTheEntryExpires()
    {
        $block = $this->block();
        $block->put( 'k', 'x', 120, 7, 9 );
        $key = $block->cacheKeysToKey( 'k' );

        $this->assertSame( 1000.0 + 120, $this->redis->zScore( 'test:zidx:node:9', $key ) );
        $this->assertSame( 1000.0 + 120, $this->redis->zScore( 'test:zidx:subtree:7', $key ) );
    }

    public function testWithExpireGtTheTtlIsSetWithNxAndGtAndNoScript()
    {
        $block = $this->block();
        $block->put( 'k', 'x', 120, 0, 9 );

        $this->assertSame( array( array( 'test:zidx:node:9', 120, 'NX' ), array( 'test:zidx:node:9', 120, 'GT' ) ),
                           array_map( function ( $c ) { return $c[1]; }, $this->redis->callsTo( 'expire' ) ) );
        $this->assertCount( 0, $this->redis->callsTo( 'eval' ) );
    }

    public function testBeforeSevenTheScriptRaisesTheTtlAndNoExpireWithAModeIsSent()
    {
        $this->redis->setExpireGtSupported( false );
        $block = $this->block();
        $block->put( 'k', 'x', 120, 0, 9 );

        $this->assertSame( array(), $this->expiresWithAMode( $this->redis ) );
        $evals = $this->redis->callsTo( 'eval' );
        $this->assertCount( 1, $evals );
        $this->assertSame( array( 'test:zidx:node:9', 120 ), $evals[0][1][1] );
        $this->assertSame( 1, $evals[0][1][2] );
    }

    public function testTheServerVersionIsAskedOncePerRequest()
    {
        $block = $this->block();
        $block->put( 'a', 'x', 120, 0, 9 );
        $block->put( 'b', 'x', 120, 7, 9 );
        $this->assertCount( 1, $this->redis->callsTo( 'info' ) );

        $_SERVER['REQUEST_TIME_FLOAT'] += 1.25;
        $block->forRequest();
        $this->redis->setExpireGtSupported( false );
        $block->put( 'c', 'x', 120, 0, 9 );

        $this->assertCount( 2, $this->redis->callsTo( 'info' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'eval' ), 'the new request sees the downgraded server' );
    }

    public function testAPutWithoutIndexesDoesNotAskForTheVersion()
    {
        $block = $this->block();
        $block->put( 'k', 'x' );

        $this->assertCount( 0, $this->redis->callsTo( 'info' ) );
    }

    public function testAnUnreadableVersionUsesTheScript()
    {
        $redis = new class extends InMemoryRedis {
            public function info( $section = null )
            {
                parent::info( $section );
                return array( 'os' => 'Linux' );
            }
        };
        $block = $this->block( array(), $redis );

        $this->assertTrue( $block->put( 'k', 'x', 120, 0, 9 ) );

        $this->assertCount( 1, $redis->callsTo( 'eval' ) );
        $this->assertSame( array(), $this->expiresWithAMode( $redis ) );
        $this->assertSame( 120, $redis->ttl( 'test:zidx:node:9' ) );
    }

    public function testAFailingVersionQueryUsesTheScriptAndKeepsTheCacheOn()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'info' );

        $this->assertTrue( $block->put( 'k', 'x', 120, 0, 9 ) );
        $this->assertTrue( $block->put( 'l', 'x', 120, 0, 9 ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertCount( 1, $this->redis->callsTo( 'info' ), 'asked once per request, also when it failed' );
        $this->assertCount( 2, $this->redis->callsTo( 'eval' ) );
        $this->assertSame( array(), $this->expiresWithAMode( $this->redis ) );
        $this->assertSame( 120, $this->redis->ttl( 'test:zidx:node:9' ) );
    }

    public function testAnOldPhpredisNeverSendsExpireWithAMode()
    {
        // phpredis before 6.0 has no mode argument to expire() and throws ArgumentCountError on one
        $block = $this->block( array( 'phpredisVersion' => '5.3.7' ) );

        $this->assertTrue( $block->put( 'k', 'x', 120, 7, 9 ) );

        $this->assertSame( array(), $this->expiresWithAMode( $this->redis ) );
        $this->assertCount( 2, $this->redis->callsTo( 'eval' ) );
    }

    /** @return array name => array( the command whose pipeline slot comes back false ) */
    public static function failingSlots()
    {
        return array( 'ZADD' => array( 'zadd' ), 'ZREMRANGEBYSCORE' => array( 'zremrangebyscore' ), 'EVAL' => array( 'eval' ) );
    }

    /** @dataProvider failingSlots (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( 'failingSlots' )]
    public function testAFailedIndexCommandInThePipelineSwitchesOff( $command )
    {
        // phpredis reports an error reply inside a pipeline as false in that command's slot, without an exception
        $redis = new class extends InMemoryRedis {
            public $failing = '';
            public function zAdd( $key ) { $r = parent::zAdd( ...func_get_args() ); return $this->failing === 'zadd' ? false : $r; }
            public function zRemRangeByScore( $key, $min, $max ) { $r = parent::zRemRangeByScore( $key, $min, $max ); return $this->failing === 'zremrangebyscore' ? false : $r; }
            public function eval( $script, $args = array(), $numKeys = 0 ) { $r = parent::eval( $script, $args, $numKeys ); return $this->failing === 'eval' ? false : $r; }
        };
        $redis->failing = $command;
        $redis->setExpireGtSupported( false );
        $errors = array();
        $block = $this->block( array( 'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; } ), $redis );

        $this->assertFalse( $block->put( 'k', 'x', 120, 0, 9 ) );

        $this->assertFalse( $block->isEnabled() );
        $this->assertCount( 1, $errors );
    }

    public function testTheScriptComparesMillisecondsSoTheIndexNeverDiesBeforeAnEntry()
    {
        // whole seconds would read 59.4 s left as 60 and leave the index 0.6 s short of the second entry
        $this->redis->setExpireGtSupported( false );
        $block = $this->block();
        $block->put( 'a', 'A', 60, 0, 5 );
        $this->redis->advance( 0.6 );
        $block->put( 'b', 'B', 60, 0, 5 );

        $this->assertGreaterThanOrEqual( $this->redis->pttl( $block->cacheKeysToKey( 'b' ) ), $this->redis->pttl( 'test:zidx:node:5' ) );
    }

    public function testThePruneLeavesAGraceForClockSkew()
    {
        $block = $this->block();
        $block->put( 'long', 'L', 3600, 0, 5 );
        $block->put( 'a', 'A', 60, 0, 5 );
        $this->redis->advance( 61 );
        $block->put( 'b', 'B', 60, 0, 5 );
        $this->assertCount( 3, $this->redis->zRangeByScore( 'test:zidx:node:5', '-inf', '+inf' ), 'expired 1 s ago: within the grace' );

        $this->redis->advance( 10 );
        $block->put( 'c', 'C', 60, 0, 5 );
        $this->assertSame( array( $block->cacheKeysToKey( 'b' ), $block->cacheKeysToKey( 'c' ), $block->cacheKeysToKey( 'long' ) ),
                           $this->redis->zRangeByScore( 'test:zidx:node:5', '-inf', '+inf' ) );
    }

    public function testThePurgeDeletesEveryMemberEvenOneWhoseScoreLooksExpired()
    {
        // the web server's clock may run ahead of the cache server's: an entry the index calls expired may still live
        $block = $this->block( array( 'localCache' => false ) );
        $this->redis->zAdd( 'test:zidx:node:5', $this->redis->now() - 30, 'test:skewed' );
        $this->redis->set( 'test:skewed', 'still alive on the server' );

        $this->assertTrue( $block->purgeByNode( 5 ) );

        $this->assertSame( array(), $this->redis->keys() );
    }

    public function testVersionsThatKnowExpireGt()
    {
        $this->assertTrue( sevenxValkeyCacheBlock::versionSupportsExpireGt( '7.0.0', '6.0.0' ) );
        $this->assertTrue( sevenxValkeyCacheBlock::versionSupportsExpireGt( '7.2.4', '6.3.0' ) );
        $this->assertTrue( sevenxValkeyCacheBlock::versionSupportsExpireGt( '8.0.1', '6.0.2' ) );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '6.2.14', '6.3.0' ) );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '', '6.3.0' ) );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( 'unknown', '6.3.0' ) );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '8.0.1', '5.3.7' ), 'phpredis before 6.0' );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '8.0.1', '6.0.0RC1' ), 'a release candidate' );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '8.0.1', false ), 'no redis extension' );
        $this->assertFalse( sevenxValkeyCacheBlock::versionSupportsExpireGt( '8.0.1', '' ) );
    }

    public function testNoMetaKeyIsWritten()
    {
        $block = $this->block();
        $key = $block->cacheKeysToKey( 'k' );
        $block->put( 'k', 'x', 120, 7, 9 );

        $this->assertSame( array( $key, 'test:zidx:node:9', 'test:zidx:subtree:7' ), $this->redis->keys() );
        $this->assertCount( 0, $this->redis->callsTo( 'hmset' ) );
    }

    public function testThePrefetchReadsOnlyTheLiveMembersOfTheSortedIndex()
    {
        $writer = $this->block();
        $writer->put( 'a', 'A', 3600, 0, 9 );
        $writer->put( 'short', 'S', 10, 0, 9 );
        $this->redis->advance( 20 );
        $reader = $this->block();
        $this->redis->resetCalls();

        $this->assertSame( 'A', $reader->get( 'a', true, 0, 9 ) );

        $mgets = $this->redis->callsTo( 'mget' );
        $this->assertCount( 1, $mgets );
        $this->assertSame( array( $writer->cacheKeysToKey( 'a' ) ), $mgets[0][1][0] );
        $this->assertCount( 0, $this->redis->callsTo( 'smembers' ) );
        $this->assertCount( 0, $this->redis->callsTo( 'scard' ) );
    }

    public function testTheOldIndexSetsAreNeitherReadNorWritten()
    {
        $block = $this->block();
        $this->redis->sAdd( 'test:idx:node:9', 'test:old' );
        $this->redis->set( 'test:old', 'O' );

        $block->put( 'k', 'x', 120, 0, 9 );
        $this->assertTrue( $block->purgeByNode( 9 ) );

        $this->assertSame( array( 'test:idx:node:9', 'test:old' ), $this->redis->keys() );
        $this->assertCount( 0, $this->redis->callsTo( 'smembers' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'sadd' ), 'only the one of the test itself' );
    }
}
