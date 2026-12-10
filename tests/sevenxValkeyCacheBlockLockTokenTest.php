<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// A generation lock belongs to the request that took it: its value is a random token, and only the holder deletes it,
// with a compare-and-delete script. A writer without the lock leaves it alone; a lock still held when the request ends
// is released by releaseHeldLocks(), which the shutdown function calls. Run against the in-memory connection fake.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockLockTokenTest extends PHPUnit\Framework\TestCase
{
    /** @var InMemoryRedis */
    private $redis;
    /** @var string[] the errors the cache logged */
    private $errors = array();
    private $hadRequestTime;
    private $requestTime;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->errors = array();
        $this->hadRequestTime = array_key_exists( 'REQUEST_TIME_FLOAT', $_SERVER );
        $this->requestTime = $this->hadRequestTime ? $_SERVER['REQUEST_TIME_FLOAT'] : null;
        $_SERVER['REQUEST_TIME_FLOAT'] = 2000.5;
    }

    protected function tearDown(): void
    {
        if ( $this->hadRequestTime )
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->requestTime;
        else
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
    }

    private function block( array $settings = array() )
    {
        $redis = $this->redis;
        return sevenxValkeyCacheBlock::forTests( $redis, $settings + array(
            'logger' => function ( $m ) { $this->errors[] = $m; },
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'lockTtl' => 30,
            'retryDelay' => 1,
        ) );
    }

    private function lockOf( sevenxValkeyCacheBlock $block, $cacheKeys )
    {
        return $block->cacheKeysToKey( $cacheKeys ) . ':lock';
    }

    public function testTheLockValueIsARandomToken()
    {
        $a = $this->block();
        $b = $this->block();

        $this->assertFalse( $a->get( 'one' ) );
        $this->assertFalse( $b->get( 'two' ) );

        $tokenA = $this->redis->get( $this->lockOf( $a, 'one' ) );
        $tokenB = $this->redis->get( $this->lockOf( $b, 'two' ) );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $tokenA );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $tokenB );
        $this->assertNotSame( $tokenA, $tokenB );
    }

    public function testTheHolderReleasesItsLockWithCompareAndDeleteWhenItWrites()
    {
        $a = $this->block();
        $a->get( 'k' );
        $lock = $this->lockOf( $a, 'k' );
        $token = $this->redis->get( $lock );
        $this->redis->resetCalls();

        $this->assertTrue( $a->put( 'k', 'A' ) );

        $this->assertFalse( $this->redis->get( $lock ) );
        $evals = $this->redis->callsTo( 'eval' );
        $this->assertCount( 1, $evals );
        $this->assertSame( InMemoryRedis::SCRIPT_COMPARE_AND_DELETE, $evals[0][1][0] );
        $this->assertSame( array( $lock, $token ), $evals[0][1][1] );
        $this->assertSame( 1, $evals[0][1][2] );
        // the fake records the DEL the script runs right after its EVAL; any other DEL would be unconditional
        $names = array_map( function ( $c ) { return $c[0]; }, $this->redis->calls() );
        foreach ( array_keys( $names, 'del', true ) as $i )
            $this->assertSame( 'eval', $names[$i - 1], 'the lock is never deleted unconditionally' );
    }

    public function testTheTokenIsComparedAsStoredWithTheSerializerSwitchedOn()
    {
        // phpredis serializes the value of SET, but sends script arguments as they are
        $this->redis->setOption( InMemoryRedis::OPT_SERIALIZER, InMemoryRedis::SERIALIZER_PHP );
        $a = $this->block();
        $b = $this->block();
        $a->get( 'k' );
        $lock = $this->lockOf( $a, 'k' );
        $token = $this->redis->get( $lock );

        $this->assertTrue( $b->put( 'k', 'B' ) );
        $this->assertSame( $token, $this->redis->get( $lock ) );

        $this->assertTrue( $a->put( 'k', 'A' ) );
        $this->assertFalse( $this->redis->get( $lock ) );

        $a->get( 'other' );
        $this->assertTrue( $a->releaseHeldLocks() );
        $this->assertSame( array( $a->cacheKeysToKey( 'k' ) ), $this->redis->keys() );
    }

    public function testALateWriterLeavesTheLockOfTheHolderInPlace()
    {
        $a = $this->block();
        $b = $this->block();
        $this->assertFalse( $a->get( 'k' ) );
        $lock = $this->lockOf( $a, 'k' );
        $token = $this->redis->get( $lock );

        // B has given up waiting (stood in for by a read without the lock) and generates the entry itself
        $this->assertFalse( $b->get( 'k', false ) );
        $this->redis->resetCalls();
        $this->assertTrue( $b->put( 'k', 'B' ) );

        $this->assertSame( $token, $this->redis->get( $lock ), 'the lock of A stays until A writes or ends' );
        $this->assertSame( array(), $this->redis->callsTo( 'eval' ), 'B holds no lock and sends no release' );
        $this->assertSame( array(), $this->redis->callsTo( 'del' ) );

        $this->assertTrue( $a->put( 'k', 'A' ) );
        $this->assertFalse( $this->redis->get( $lock ) );
    }

    public function testAHolderWhoseLockExpiredDoesNotReleaseTheLockOfTheNextHolder()
    {
        $a = $this->block();
        $c = $this->block();
        $a->get( 'k' );
        $lock = $this->lockOf( $a, 'k' );

        $this->redis->advance( 31 );
        $this->assertFalse( $c->get( 'k' ) );
        $tokenC = $this->redis->get( $lock );

        $this->assertTrue( $a->put( 'k', 'A' ) );
        $this->assertSame( $tokenC, $this->redis->get( $lock ), 'put() of A deletes only its own token' );

        $a2 = $this->block();
        $a2->get( 'other' );
        $this->redis->advance( 31 );
        $this->assertFalse( $c->get( 'other' ) );
        $tokenOther = $this->redis->get( $this->lockOf( $c, 'other' ) );
        $this->assertTrue( $a2->releaseHeldLocks() );
        $this->assertSame( $tokenOther, $this->redis->get( $this->lockOf( $c, 'other' ) ),
                           'the shutdown release of A deletes only its own token' );
    }

    public function testReleaseHeldLocksFreesTheLocksOfAFailedGeneration()
    {
        $a = $this->block();
        $this->assertFalse( $a->get( 'one' ) );
        $this->assertFalse( $a->get( 'two' ) );
        $this->redis->resetCalls();

        $this->assertTrue( $a->releaseHeldLocks() );

        $this->assertSame( array(), $this->redis->keys() );
        $this->assertCount( 2, $this->redis->callsTo( 'eval' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'exec' ), 'one round-trip' );

        // the next request for that entry does not wait for the lock: it takes it at once
        $next = $this->block( array( 'maxRetries' => 5 ) );
        $this->redis->resetCalls();
        $this->assertFalse( $next->get( 'one' ) );
        $this->assertCount( 1, $this->redis->callsTo( 'get' ), 'no retry' );
        $this->assertCount( 1, $this->redis->callsTo( 'set' ) );
        $this->assertNotFalse( $this->redis->get( $this->lockOf( $next, 'one' ) ) );
    }

    public function testReleaseHeldLocksForgetsWhatItReleased()
    {
        $a = $this->block();
        $a->get( 'k' );
        $this->assertTrue( $a->releaseHeldLocks() );
        $this->redis->resetCalls();

        $this->assertTrue( $a->releaseHeldLocks() );
        $this->assertSame( 0, $this->redis->callCount(), 'nothing held, no server call' );
    }

    public function testAWrittenEntryIsNoLongerHeld()
    {
        $a = $this->block();
        $a->get( 'k' );
        $a->put( 'k', 'A' );
        $this->redis->resetCalls();

        $this->assertTrue( $a->releaseHeldLocks() );
        $this->assertSame( 0, $this->redis->callCount() );
    }

    public function testPurgeReleasesAHeldLock()
    {
        $a = $this->block();
        $a->get( 'k' );

        $this->assertTrue( $a->purge( 'k' ) );

        $this->assertSame( array(), $this->redis->keys() );
        $this->redis->resetCalls();
        $a->releaseHeldLocks();
        $this->assertSame( 0, $this->redis->callCount(), 'the purge released it' );
    }

    public function testPurgeDoesNotTouchAForeignLock()
    {
        $a = $this->block();
        $b = $this->block();
        $a->get( 'k' );
        $lock = $this->lockOf( $a, 'k' );
        $token = $this->redis->get( $lock );
        $b->put( 'k', 'B' );

        $this->assertTrue( $b->purge( 'k' ) );

        $this->assertSame( array( $lock ), $this->redis->keys() );
        $this->assertSame( $token, $this->redis->get( $lock ) );
    }

    public function testPurgeByNodeReleasesOnlyTheLocksThisRequestHolds()
    {
        $a = $this->block();
        $b = $this->block();
        // A holds the lock of one entry, B of another; both are listed in the index of node 9
        $this->assertFalse( $a->get( 'theirs' ) );
        $this->assertFalse( $b->get( 'mine' ) );
        $theirsLock = $this->lockOf( $a, 'theirs' );
        $theirsToken = $this->redis->get( $theirsLock );
        $this->redis->zAdd( 'test:zidx:node:9', $this->redis->now() + 100, $a->cacheKeysToKey( 'theirs' ) );
        $this->redis->zAdd( 'test:zidx:node:9', $this->redis->now() + 100, $b->cacheKeysToKey( 'mine' ) );
        $this->redis->set( $a->cacheKeysToKey( 'theirs' ), 'stale' );

        $this->assertTrue( $b->purgeByNode( 9 ) );

        $this->assertSame( array( $theirsLock ), $this->redis->keys(), 'the foreign lock stays, the own lock is released' );
        $this->assertSame( $theirsToken, $this->redis->get( $theirsLock ) );
        $this->redis->resetCalls();
        $b->releaseHeldLocks();
        $this->assertSame( 0, $this->redis->callCount() );
    }

    public function testReleaseHeldLocksWithTheCacheSwitchedOffMakesNoServerCall()
    {
        $a = $this->block();
        $a->get( 'k' );
        $this->redis->failOnCommand( 'get', 1 );
        $a->get( 'other', false );
        $this->assertFalse( $a->isEnabled() );
        $this->errors = array();
        $this->redis->resetCalls();

        $this->assertFalse( $a->releaseHeldLocks() );

        $this->assertSame( 0, $this->redis->callCount() );
        $this->assertSame( array(), $this->errors, 'no log noise when the cache is already off' );
    }

    public function testAFailingReleaseIsGuardedAndLogged()
    {
        $a = $this->block();
        $a->get( 'k' );
        $this->redis->failOnCommand( 'exec' );

        $this->assertFalse( $a->releaseHeldLocks() );

        $this->assertFalse( $a->isEnabled() );
        $this->assertCount( 1, $this->errors );
        $this->assertStringContainsString( "'unlock'", $this->errors[0] );
    }

    public function testAnErrorReplyToTheReleaseIsAFailure()
    {
        $a = $this->block();
        $a->get( 'k' );
        $this->redis->softFailOnCommand( 'eval', 'ERR Error running script' );

        $this->assertFalse( $a->releaseHeldLocks() );

        $this->assertFalse( $a->isEnabled() );
        $this->assertNull( $this->redis->getLastError(), 'the error is cleared' );
    }

    public function testANewRequestReleasesTheLocksTheLastRequestStillHeld()
    {
        $worker = $this->block();
        $worker->get( 'k' );
        $lock = $this->lockOf( $worker, 'k' );
        $this->assertNotFalse( $this->redis->get( $lock ) );

        $_SERVER['REQUEST_TIME_FLOAT'] += 1.25;
        $worker->forRequest();

        $this->assertFalse( $this->redis->get( $lock ) );
        $this->redis->resetCalls();
        $worker->releaseHeldLocks();
        $this->assertSame( 0, $this->redis->callCount(), 'nothing of the last request is held any more' );
    }

    public function testANewRequestAfterAFailedOneDropsTheLocksOrReleasesThemWhenTheServerIsBack()
    {
        $worker = $this->block();
        $worker->get( 'k' );
        $lock = $this->lockOf( $worker, 'k' );
        $this->redis->failOnCommand( 'get', 1 );
        $worker->get( 'other', false );
        $this->assertFalse( $worker->isEnabled() );

        $_SERVER['REQUEST_TIME_FLOAT'] += 1.25;
        $worker->forRequest();

        $this->assertTrue( $worker->isEnabled() );
        $this->assertFalse( $this->redis->get( $lock ), 'released once the server answers again' );
        $this->redis->resetCalls();
        $worker->releaseHeldLocks();
        $this->assertSame( 0, $this->redis->callCount() );
    }

    public function testAFailingLockReleaseAfterASuccessfulWriteDoesNotSwitchTheCacheOff()
    {
        $block = $this->block();
        $block->get( 'k', true );
        $this->assertNotSame( array(), $this->redis->callsTo( 'set' ), 'the lock was taken' );
        $this->redis->failOnCommand( 'eval', 1 );

        $this->assertTrue( $block->put( 'k', 'v' ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertSame( 'v', $this->redis->get( $block->cacheKeysToKey( 'k' ) ) );
        $this->assertNotSame( array(), $this->errors, 'the failure is logged' );
        $this->assertTrue( $block->put( 'k2', 'w' ), 'later writes of the request still go to the server' );
    }
}
