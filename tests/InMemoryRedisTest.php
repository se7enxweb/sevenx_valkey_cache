<?php
/**
 * The in-memory connection fake itself: what later tests rely on (clock, EXPIRE GT, sorted sets, scripts, faults).
 *   phpunit tests/InMemoryRedisTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

require_once __DIR__ . '/Fake/InMemoryRedis.php';

class InMemoryRedisTest extends PHPUnit\Framework\TestCase
{
    public function testSetNxFailsOnALiveKeyAndSucceedsAfterExpiry()
    {
        $r = new InMemoryRedis();
        $this->assertTrue( $r->set( 'l', '1', array( 'nx', 'ex' => 10 ) ) );
        $this->assertFalse( $r->set( 'l', '2', array( 'nx', 'ex' => 10 ) ) );
        $r->advance( 11 );
        $this->assertTrue( $r->set( 'l', '3', array( 'nx', 'ex' => 10 ) ) );
        $this->assertSame( '3', $r->get( 'l' ) );
    }

    public function testExpireGtOnlyExtends()
    {
        $r = new InMemoryRedis();
        $r->sAdd( 'i', 'a' );
        $this->assertFalse( $r->expire( 'i', 100, 'GT' ), 'no TTL counts as infinite' );
        $r->expire( 'i', 100 );
        $this->assertFalse( $r->expire( 'i', 50, 'GT' ) );
        $this->assertTrue( $r->expire( 'i', 200, 'GT' ) );
        $this->assertSame( 200, $r->ttl( 'i' ) );
    }

    public function testExpireGtUnsupportedThrowsAndTheLuaFallbackStillWorks()
    {
        $r = new InMemoryRedis();
        $r->setExpireGtSupported( false );
        $r->sAdd( 'i', 'a' );
        $r->expire( 'i', 100 );
        try
        {
            $r->expire( 'i', 200, 'GT' );
            $this->fail( 'RedisException expected' );
        }
        catch ( RedisException $e )
        {
            $this->assertStringContainsString( 'Unsupported', $e->getMessage() );
        }
        $script = "local t = redis.call('ttl', KEYS[1]) if t < tonumber(ARGV[1]) then return redis.call('expire', KEYS[1], ARGV[1]) end return 0";
        $this->assertSame( 1, $r->eval( $script, array( 'i', 300 ), 1 ) );
        $this->assertSame( 300, $r->ttl( 'i' ) );
        $this->assertSame( 0, $r->eval( $script, array( 'i', 100 ), 1 ) );
    }

    public function testTheTtlScriptComparesSecondsAndThePttlScriptMilliseconds()
    {
        $r = new InMemoryRedis();
        $byTtl = "local t = redis.call('ttl', KEYS[1]) if t < tonumber(ARGV[1]) then return redis.call('expire', KEYS[1], ARGV[1]) end return 0";
        $byPttl = "local t = redis.call('pttl', KEYS[1]) if t < tonumber(ARGV[1]) * 1000 then return redis.call('expire', KEYS[1], ARGV[1]) end return 0";
        $r->setEx( 'i', 60, '1' );
        $r->advance( 0.6 );

        $this->assertSame( 59400, $r->pttl( 'i' ) );
        $this->assertSame( 0, $r->eval( $byTtl, array( 'i', 60 ), 1 ), 'whole seconds: 60 is not less than 60' );
        $this->assertSame( 1, $r->eval( $byPttl, array( 'i', 60 ), 1 ) );
        $this->assertSame( 60000, $r->pttl( 'i' ) );
        $this->assertSame( -2, $r->pttl( 'missing' ) );
    }

    public function testCompareAndDeleteScript()
    {
        $r = new InMemoryRedis();
        $r->set( 'k', 'token' );
        $script = "if redis.call('get',KEYS[1])==ARGV[1] then return redis.call('del',KEYS[1]) end return 0";
        $this->assertSame( 0, $r->eval( $script, array( 'k', 'other' ), 1 ) );
        $this->assertSame( 1, $r->eval( $script, array( 'k', 'token' ), 1 ) );
        $this->assertFalse( $r->get( 'k' ) );
    }

    public function testSortedSetRanges()
    {
        $r = new InMemoryRedis();
        $r->zAdd( 'z', 10, 'a' );
        $r->zAdd( 'z', 20, 'b' );
        $r->zAdd( 'z', 30, 'c' );
        $this->assertSame( array( 'b', 'c' ), $r->zRangeByScore( 'z', 15, '+inf' ) );
        $this->assertSame( 1, $r->zRemRangeByScore( 'z', '-inf', 10 ) );
        $this->assertSame( array( 'c' ), $r->zRangeByScore( 'z', '(20', '+inf' ) );
    }

    public function testRenameMovesTheKeyAndAMissingSourceThrows()
    {
        $r = new InMemoryRedis();
        $r->sAdd( 'i', 'a' );
        $r->rename( 'i', 'j' );
        $this->assertSame( array( 'j' ), $r->keys() );
        $this->expectException( RedisException::class );
        $r->rename( 'i', 'x' );
    }

    public function testScanPagesAndMatchesWithEscapes()
    {
        $r = new InMemoryRedis();
        foreach ( array( 'p:1', 'p:2', 'p:3', 'q:1' ) as $k )
            $r->set( $k, 'v' );
        $seen = array();
        $it = null;
        do
        {
            $page = $r->scan( $it, 'p:*', 2 );
            $seen = array_merge( $seen, $page );
        } while ( $it > 0 );
        $this->assertSame( array( 'p:1', 'p:2', 'p:3' ), $seen );
    }

    public function testPipelineQueuesUntilExec()
    {
        $r = new InMemoryRedis();
        $p = $r->multi( InMemoryRedis::PIPELINE );
        $p->setEx( 'k', 10, 'v' )->sAdd( 'i', 'k' );
        $this->assertSame( array(), $r->keys() );
        $this->assertSame( array( true, 1 ), $p->exec() );
        $this->assertSame( array( 'i', 'k' ), $r->keys() );
    }

    public function testFaultOnTheNthCallThrowsOnceAndIsRecorded()
    {
        $r = new InMemoryRedis();
        $r->failOnCall( 2 );
        $r->get( 'a' );
        try
        {
            $r->get( 'b' );
            $this->fail( 'RedisException expected' );
        }
        catch ( RedisException $e )
        {
        }
        $r->get( 'c' );
        $this->assertSame( 3, $r->callCount() );
    }

    public function testFaultOnANamedCommandAndOnEverything()
    {
        $r = new InMemoryRedis();
        $r->failOnCommand( 'sMembers' );
        $r->get( 'a' );
        try
        {
            $r->sMembers( 'i' );
            $this->fail( 'RedisException expected' );
        }
        catch ( RedisException $e )
        {
        }
        $r->clearFaults();
        $r->failAll();
        $before = $r->callCount();
        try
        {
            $r->get( 'a' );
            $this->fail( 'RedisException expected' );
        }
        catch ( RedisException $e )
        {
        }
        $this->assertSame( $before + 1, $r->callCount() );
    }

    public function testInjectedClockIsUsed()
    {
        $t = 5.0;
        $r = new InMemoryRedis( function () use ( &$t ) { return $t; } );
        $r->setEx( 'k', 10, 'v' );
        $t = 16.0;
        $this->assertFalse( $r->get( 'k' ) );
    }
}
