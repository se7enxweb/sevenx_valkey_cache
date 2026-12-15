<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// A purge takes the node or subtree index with RENAME before it reads and deletes the members, so an entry indexed
// while the purge runs is not lost with the old index, and removes the keys with UNLINK in batches inside a pipeline.
// Run against the in-memory connection fake.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

/** A connection that runs a callback when the purge reads the members: the moment a concurrent request can write. */
class PurgeTakeRacingRedis extends InMemoryRedis
{
    public $onRead;

    public function zRangeByScore( $key, $min, $max, array $options = array() )
    {
        $members = parent::zRangeByScore( $key, $min, $max, $options );
        if ( $this->onRead )
        {
            $callback = $this->onRead;
            $this->onRead = null;
            $callback();
        }
        return $members;
    }
}

class sevenxValkeyCachePurgeTakeTest extends PHPUnit\Framework\TestCase
{
    private $hadRequestTime;
    private $requestTime;

    protected function setUp(): void
    {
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

    private function block( InMemoryRedis $redis, array $settings = array() )
    {
        return sevenxValkeyCacheBlock::forTests( $redis, $settings + array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) { throw new RuntimeException( 'unexpected error: ' . $m ); },
            'localCache' => false,
        ) );
    }

    public function testTheIndexIsTakenWithARenameBeforeItsMembersAreRead()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );
        $block->put( 'a', 'A', 120, 0, 9 );
        $redis->resetCalls();

        $this->assertTrue( $block->purgeByNode( 9 ) );

        $names = array_map( function ( $c ) { return $c[0]; }, $redis->calls() );
        $this->assertSame( 'rename', $names[0] );
        $this->assertSame( 'test:zidx:node:9', $redis->callsTo( 'rename' )[0][1][0] );
        $this->assertSame( 'zrangebyscore', $names[1] );
        $this->assertNotSame( 'test:zidx:node:9', $redis->callsTo( 'zrangebyscore' )[0][1][0], 'the members are read from the taken index' );
        $this->assertSame( array(), $redis->keys() );
    }

    public function testAnEntryIndexedWhilePurgingIsClearedByTheNextPurge()
    {
        $redis = new PurgeTakeRacingRedis();
        $block = $this->block( $redis );
        $other = $this->block( $redis );
        $block->put( 'a', 'A', 120, 0, 5 );
        $late = $other->cacheKeysToKey( 'late' );
        $redis->onRead = function () use ( $other ) { $other->put( 'late', 'L', 120, 0, 5 ); };

        $this->assertTrue( $block->purgeByNode( 5 ) );

        $this->assertSame( array( $late, 'test:zidx:node:5' ), $redis->keys(), 'the late entry and its index survive the first purge' );
        $this->assertTrue( $block->purgeByNode( 5 ) );
        $this->assertSame( array(), $redis->keys() );
    }

    public function testAMissingIndexIsNothingToPurge()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );

        $this->assertTrue( $block->purgeByNode( 9 ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertSame( array(), $redis->callsTo( 'unlink' ) );
    }

    public function testAThousandTwoHundredMembersAreRemovedInThreeUnlinkCalls()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );
        for ( $i = 0; $i < 1200; $i++ )
        {
            $redis->zAdd( 'test:zidx:node:3', $redis->now() + 100, "test:e$i" );
            $redis->set( "test:e$i", 'x' );
            $redis->set( "test:e$i:lock", 'x' );
        }
        $redis->resetCalls();

        $this->assertTrue( $block->purgeByNode( 3 ) );

        $entryUnlinks = array_values( array_filter( $redis->callsTo( 'unlink' ), function ( $c ) { return is_array( $c[1][0] ) && count( $c[1][0] ) > 1; } ) );
        $this->assertCount( 3, $entryUnlinks );
        $this->assertCount( 500, $entryUnlinks[0][1][0], '500 entries' );
        $this->assertCount( 200, $entryUnlinks[2][1][0] );
        $this->assertCount( 1, $redis->callsTo( 'multi' ), 'one pipeline' );
        $this->assertSame( array(), $redis->callsTo( 'del' ) );
        $this->assertCount( 1200, $redis->keys(), 'the locks of other requests stay' );
        foreach ( $redis->keys() as $key )
            $this->assertStringEndsWith( ':lock', $key );
    }

    public function testAPurgeDropsTheEntriesFromTheLocalCache()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis, array( 'localCache' => true ) );
        $block->put( 'a', 'A', 120, 0, 9 );
        $this->assertSame( 'A', $block->get( 'a' ) );

        $block->purgeByNode( 9 );

        $this->assertFalse( $block->get( 'a', false ) );
    }

    public function testAPipelineThatDoesNotCompleteSwitchesTheCacheOff()
    {
        $errors = array();
        $redis = new InMemoryRedis();
        $block = sevenxValkeyCacheBlock::forTests( $redis, array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; },
        ) );
        $block->put( 'a', 'A', 120, 0, 9 );
        $redis->failOnCommand( 'unlink' );

        $this->assertFalse( $block->purgeByNode( 9 ) );

        $this->assertFalse( $block->isEnabled() );
        $this->assertStringContainsString( 'not purged: node 9', end( $errors ) );
    }

    public function testAnErrorReplyToTheRenameIsAFailureExceptForAMissingKey()
    {
        $errors = array();
        $redis = new InMemoryRedis();
        $block = sevenxValkeyCacheBlock::forTests( $redis, array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; },
        ) );
        $block->put( 'a', 'A', 120, 0, 9 );
        $redis->softFailOnCommand( 'rename', 'READONLY You can\'t write against a read only replica.' );

        $this->assertFalse( $block->purgeByNode( 9 ) );

        $this->assertFalse( $block->isEnabled() );
        $this->assertStringContainsString( 'not purged: node 9', end( $errors ) );
    }

    public function testAMissingIndexAnsweredWithAnErrorReplyIsNothingToPurge()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );
        $redis->softFailOnCommand( 'rename', 'ERR no such key' );

        $this->assertTrue( $block->purgeByNode( 9 ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertNull( $redis->getLastError(), 'the error is cleared' );
    }

    public function testAnErrorReplyInsideThePipelineIsAFailure()
    {
        $errors = array();
        $redis = new InMemoryRedis();
        $block = sevenxValkeyCacheBlock::forTests( $redis, array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; },
        ) );
        $block->put( 'a', 'A', 120, 0, 9 );
        $redis->softFailOnCommand( 'unlink', 'ERR boom' );

        $this->assertFalse( $block->purgeByNode( 9 ) );
        $this->assertFalse( $block->isEnabled() );
    }

    public function testAListPurgeClearsEverySubtreeAndNodeInThreePipelines()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );
        $block->put( 'sub60', 'A', 120, 60 );
        $block->put( 'node62', 'B', 120, 0, 62 );
        $block->put( 'both', 'C', 120, 2, 62 );
        $block->put( 'other', 'D', 120, 70, 71 );
        $redis->resetCalls();

        $this->assertTrue( $block->purgeIndexList( array( 2, 60, 61 ), array( 62, 63 ) ) );

        $this->assertCount( 3, $redis->callsTo( 'multi' ), 'take, read, remove: three round trips for every index' );
        $this->assertFalse( $block->get( 'sub60', false ) );
        $this->assertFalse( $block->get( 'node62', false ) );
        $this->assertFalse( $block->get( 'both', false ) );
        $this->assertSame( 'D', $block->get( 'other', false ) );
        foreach ( $redis->keys() as $key )
            $this->assertStringNotContainsString( ':purge:', $key, 'no taken index is left' );
        $this->assertTrue( $block->isEnabled() );
    }

    public function testAListPurgeOfMissingIndexesIsNothingToPurge()
    {
        $redis = new InMemoryRedis();
        $block = $this->block( $redis );

        $this->assertTrue( $block->purgeIndexList( array( 5 ), array( 6 ) ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertSame( array(), $redis->callsTo( 'unlink' ) );
        $this->assertNull( $redis->getLastError(), 'the error is cleared' );
    }

    public function testAListPurgeWhoseTakeIsRefusedIsAFailure()
    {
        $errors = array();
        $redis = new InMemoryRedis();
        $block = sevenxValkeyCacheBlock::forTests( $redis, array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; },
        ) );
        $block->put( 'a', 'A', 120, 0, 9 );
        $redis->softFailOnCommand( 'rename', 'READONLY You can\'t write against a read only replica.' );

        $this->assertFalse( $block->purgeIndexList( array( 4 ), array( 9 ) ) );

        $this->assertFalse( $block->isEnabled() );
        $this->assertStringContainsString( 'not purged: subtree 4, node 9', end( $errors ) );
    }
}
