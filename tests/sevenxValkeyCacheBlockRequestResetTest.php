<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// A worker that outlives requests keeps one cache object. What it read in an earlier request must not be served in a
// later one, and a server failure in one request must not switch the cache off for good. Two requests are simulated
// with two values of REQUEST_TIME_FLOAT on one instance.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockRequestResetTest extends PHPUnit\Framework\TestCase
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

    private function block( array $settings = array() )
    {
        return sevenxValkeyCacheBlock::forTests( $this->redis, $settings + array( 'logger' => function ( $m ) {} ) );
    }

    private function nextRequest( sevenxValkeyCacheBlock $block )
    {
        $_SERVER['REQUEST_TIME_FLOAT'] += 1.25;
        $block->forRequest();
    }

    public function testTheLocalCopyOfAnEarlierRequestIsNotServed()
    {
        $worker = $this->block();
        $other = $this->block();
        $other->put( 'node5', 'old', null, 0, 5 );

        $this->assertSame( 'old', $worker->get( 'node5', false ) );
        $this->assertSame( 'old', $worker->get( 'node5', false ), 'served from the copy within the request' );

        $other->put( 'node5', 'new', null, 0, 5 );
        $this->assertSame( 'old', $worker->get( 'node5', false ), 'same request: the copy stays' );

        $this->nextRequest( $worker );
        $this->assertSame( 'new', $worker->get( 'node5', false ) );
    }

    public function testAnUnchangedRequestKeepsTheLocalCopy()
    {
        $worker = $this->block();
        $other = $this->block();
        $other->put( 'k', 'old' );
        $this->assertSame( 'old', $worker->get( 'k', false ) );
        $other->put( 'k', 'new' );

        $worker->forRequest();
        $worker->forRequest();

        $this->assertSame( 'old', $worker->get( 'k', false ) );
    }

    public function testPrefetchStateStartsAgainInANewRequest()
    {
        $worker = $this->block();
        $other = $this->block();
        $other->put( 'a', 'x', null, 0, 5 );
        $other->put( 'b', 'y', null, 0, 5 );
        $other->put( 'c', 'z', null, 0, 5 );

        $worker->get( 'a', false, 0, 5 );
        $before = $this->redis->callCount();
        $worker->get( 'b', false, 0, 5 );
        $sameRequest = $this->redis->callCount() - $before;

        $this->nextRequest( $worker );
        $before = $this->redis->callCount();
        $worker->get( 'c', false, 0, 5 );
        $newRequest = $this->redis->callCount() - $before;

        $this->assertGreaterThan( $sameRequest, $newRequest, 'the node index is read again in the new request' );
    }

    public function testAFailureInOneRequestDoesNotSwitchTheWorkerOffForGood()
    {
        $worker = $this->block();
        $this->redis->failOnCommand( 'get', 1 );

        $this->assertFalse( $worker->get( 'k', false ) );
        $this->assertFalse( $worker->isEnabled() );

        $this->nextRequest( $worker );
        $this->assertTrue( $worker->isEnabled() );
        $this->assertTrue( $worker->put( 'k', 'v' ) );
        $this->assertSame( 'v', $worker->get( 'k', false ) );
    }

    public function testAFailureStaysSwitchedOffWithinTheRequest()
    {
        $worker = $this->block();
        $this->redis->failOnCommand( 'get', 1 );
        $worker->get( 'k', false );

        $worker->forRequest();

        $this->assertFalse( $worker->isEnabled() );
    }

    public function testAWorkerWithoutAConnectionConnectsAgainInTheNextRequest()
    {
        // starts as after a failed first connect: no connection
        $attempts = 0;
        $redis = $this->redis;
        $worker = sevenxValkeyCacheBlock::forTests( null, array(
            'logger' => function ( $m ) {},
            'connector' => function () use ( &$attempts, $redis ) {
                ++$attempts;
                return $redis;
            },
        ) );
        $this->assertFalse( $worker->isEnabled() );
        $this->assertFalse( $worker->put( 'k', 'v' ) );

        $worker->forRequest();
        $this->assertSame( 0, $attempts, 'the same request does not connect' );

        $this->nextRequest( $worker );
        $this->assertSame( 1, $attempts );
        $this->assertTrue( $worker->isEnabled() );
        $this->assertTrue( $worker->put( 'k', 'v' ) );
        $this->assertSame( 'v', $worker->get( 'k', false ) );

        $this->nextRequest( $worker );
        $this->assertSame( 1, $attempts, 'with a connection there is no further connect' );
    }

    public function testAFailedReconnectStaysOffUntilTheNextRequest()
    {
        $attempts = 0;
        $worker = sevenxValkeyCacheBlock::forTests( null, array(
            'logger' => function ( $m ) {},
            'connector' => function () use ( &$attempts ) {
                ++$attempts;
                throw new RedisException( 'refused' );
            },
        ) );

        $this->nextRequest( $worker );
        $this->assertFalse( $worker->isEnabled() );
        $worker->forRequest();
        $this->assertSame( 1, $attempts );
        $this->nextRequest( $worker );
        $this->assertSame( 2, $attempts );
    }
}
