<?php
/**
 * A server that fails during a request: reads miss, writes are dropped, purges are logged, and after the first
 * failure the cache makes no further server call for the rest of the request. Fault injection on the in-memory
 * connection fake (tests/Fake/InMemoryRedis.php).
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockFailureTest extends PHPUnit\Framework\TestCase
{
    /** @var InMemoryRedis */
    private $redis;
    /** @var string[] the errors the cache logged */
    private $errors = array();

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->errors = array();
    }

    private function block( array $settings = array() )
    {
        $redis = $this->redis;
        return sevenxValkeyCacheBlock::forTests( $redis, $settings + array( 'logger' => function ( $m ) { $this->errors[] = $m; },
                                                                            'clock' => function () use ( $redis ) { return $redis->now(); } ) );
    }

    /** Asserts that nothing reaches the server any more, whatever the cache is asked to do. */
    private function assertSwitchedOff( sevenxValkeyCacheBlock $block )
    {
        $this->assertFalse( $block->isEnabled() );
        $before = $this->redis->callCount();
        $this->assertFalse( $block->get( 'other', true, 0, 5, 6 ) );
        $this->assertFalse( $block->get( 'other', false ) );
        $this->assertFalse( $block->put( 'other', 'x', null, 6, 5 ) );
        $this->assertFalse( $block->purge( 'other' ) );
        $this->assertFalse( $block->purgeByNode( 5 ) );
        $this->assertFalse( $block->purgeBySubTree( 6 ) );
        $this->assertFalse( $block->flush() );
        $this->assertFalse( $block->clearBlocks() );
        $this->assertSame( $before, $this->redis->callCount(), 'no server call after a failure' );
    }

    public function testAFailingReadMissesLogsOnceAndSwitchesOff()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'get' );

        $this->assertFalse( $block->get( 'k' ) );

        $this->assertCount( 1, $this->errors );
        $this->assertStringContainsString( "'get'", $this->errors[0] );
        $this->assertStringContainsString( 'test:', $this->errors[0] );
        $this->assertSame( 1, $this->redis->callCount(), 'only the failed call' );
        $this->assertSwitchedOff( $block );
        $this->assertCount( 3, $this->errors, 'the failure, and the two purges that were skipped' );
        $this->assertStringContainsString( 'not purged: node 5', $this->errors[1] );
        $this->assertStringContainsString( 'not purged: subtree 6', $this->errors[2] );
    }

    public function testAFailingReadWithoutLockMisses()
    {
        $block = $this->block();
        $this->redis->failAll();

        $this->assertFalse( $block->get( 'k', false ) );
        $this->assertSwitchedOff( $block );
    }

    public function testAFailingLockTakeIsAMissWithoutWaiting()
    {
        $block = $this->block( array( 'maxRetries' => 50, 'retryDelay' => 1000000 ) );
        $this->redis->failOnCommand( 'set' );

        $start = microtime( true );
        $this->assertFalse( $block->get( 'k' ) );

        $this->assertLessThan( 0.5, microtime( true ) - $start, 'does not retry against a dead server' );
        $this->assertSame( 2, $this->redis->callCount(), 'the read, then the failed lock' );
        $this->assertSwitchedOff( $block );
    }

    public function testAFailingExecDropsTheWrite()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'exec' );

        $this->assertFalse( $block->put( 'k', 'content', null, 7, 8 ) );

        $this->assertCount( 1, $this->errors );
        $this->assertStringNotContainsString( 'content', $this->errors[0], 'the value is never logged' );
        $this->assertSame( array(), $this->redis->keys() );
        $this->assertSwitchedOff( $block );
    }

    public function testAPipelineThatFailsMidExecDropsTheWrite()
    {
        $block = $this->block();
        // a later queued command of the pipeline throws while exec() runs the queue
        $this->redis->failOnCommand( 'setex' );

        $this->assertFalse( $block->put( 'k', 'content', null, 7, 8 ) );

        $this->assertCount( 1, $this->errors );
        $this->assertSwitchedOff( $block );
        $this->assertNotSame( 'content', $this->redis->get( $block->cacheKeysToKey( 'k' ) ) );
    }

    public function testAnExecThatReportsFalseSwitchesOffAndKeepsNoLocalCopy()
    {
        $failing = new class extends InMemoryRedis {
            public function multi( $mode = self::MULTI )
            {
                return new class {
                    public function __call( $n, $a ) { return $this; }
                    public function exec() { return false; }
                };
            }
        };
        $block = sevenxValkeyCacheBlock::forTests( $failing, array( 'logger' => function ( $m ) { $this->errors[] = $m; } ) );

        $this->assertFalse( $block->put( 'k', 'content' ) );

        $this->assertFalse( $block->isEnabled() );
        $this->assertCount( 1, $this->errors );
        $this->assertStringContainsString( "'put'", $this->errors[0] );
        $this->assertStringNotContainsString( 'content', $this->errors[0] );
        $this->assertFalse( $block->get( 'k', false ), 'the dropped write is not served from the local cache' );
    }

    public function testAnExecResultWithAFailedSetExSwitchesOff()
    {
        $failing = new class extends InMemoryRedis {
            public function multi( $mode = self::MULTI )
            {
                return new class {
                    public function __call( $n, $a ) { return $this; }
                    public function exec() { return array( true, false, 1 ); }
                };
            }
        };
        $block = sevenxValkeyCacheBlock::forTests( $failing, array( 'logger' => function ( $m ) { $this->errors[] = $m; } ) );

        $this->assertFalse( $block->put( 'k', 'content' ) );
        $this->assertFalse( $block->isEnabled() );
        $this->assertCount( 1, $this->errors );
    }

    public function testAnExecResultThatIsTooShortSwitchesOff()
    {
        $failing = new class extends InMemoryRedis {
            public function multi( $mode = self::MULTI )
            {
                return new class {
                    public function __call( $n, $a ) { return $this; }
                    public function exec() { return array(); }
                };
            }
        };
        $block = sevenxValkeyCacheBlock::forTests( $failing, array( 'logger' => function ( $m ) { $this->errors[] = $m; } ) );

        $this->assertFalse( $block->put( 'k', 'content' ) );
        $this->assertFalse( $block->isEnabled() );
    }

    public function testAFailingPrefetchMissesAndSwitchesOff()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'zrangebyscore' );

        $this->assertFalse( $block->get( 'k', true, 0, 5 ) );

        $this->assertCount( 1, $this->errors );
        $this->assertSame( 1, $this->redis->callCount() );
        $this->assertSwitchedOff( $block );
    }

    public function testAFailingMembersReadDuringPrefetchSwitchesOff()
    {
        $block = $this->block();
        $block->put( 'a', 'x', null, 0, 5 );
        $this->redis->resetCalls();
        $this->redis->failOnCommand( 'zrangebyscore' );

        $this->assertFalse( $block->get( 'b', true, 0, 5 ) );

        $this->assertCount( 1, $this->errors );
        $this->assertSwitchedOff( $block );
    }

    public function testAFailingScanDuringFlushSwitchesOff()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'scan' );

        $this->assertFalse( $block->flush() );

        $this->assertCount( 1, $this->errors );
        $this->assertSwitchedOff( $block );
    }

    public function testAFailingScanDuringClearBlocksSwitchesOff()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'scan' );

        $this->assertFalse( $block->clearBlocks() );
        $this->assertSwitchedOff( $block );
    }

    public function testPurgeByNodeNamesTheNodeWhenTheServerFails()
    {
        $block = $this->block();
        $block->put( 'a', 'x', null, 0, 42 );
        $this->redis->failOnCommand( 'zrangebyscore' );

        $this->assertFalse( $block->purgeByNode( 42 ) );

        $this->assertCount( 2, $this->errors, 'the failure, then what was not purged' );
        $this->assertStringContainsString( 'not purged: node 42', $this->errors[1] );
        $this->assertSwitchedOff( $block );
    }

    public function testPurgeBySubTreeNamesTheSubtreeWhenTheServerFails()
    {
        $block = $this->block();
        $block->put( 'a', 'x', null, 17, 0 );
        $this->redis->failOnCommand( 'zrangebyscore' );

        $this->assertFalse( $block->purgeBySubTree( 17 ) );

        $this->assertStringContainsString( 'not purged: subtree 17', end( $this->errors ) );
    }

    public function testPurgeWhileTheCacheIsAlreadyOffLogsWhatWasNotPurged()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'get' );
        $block->get( 'k' );
        $this->errors = array();
        $before = $this->redis->callCount();

        $this->assertFalse( $block->purgeByNode( 42 ) );
        $this->assertFalse( $block->purgeBySubTree( 17 ) );

        $this->assertSame( array( 'Valkey cache: not purged: node 42', 'Valkey cache: not purged: subtree 17' ), $this->errors );
        $this->assertSame( $before, $this->redis->callCount() );
    }

    public function testAFailingDeleteDuringPurgeByKeyIsLogged()
    {
        $block = $this->block();
        $this->redis->failOnCommand( 'del' );

        $this->assertFalse( $block->purge( 'k' ) );

        $this->assertStringContainsString( 'not purged', end( $this->errors ) );
        $this->assertSwitchedOff( $block );
    }

    public function testAPurgeThatFailsHalfwayStopsCallingTheServer()
    {
        $block = $this->block();
        $block->put( 'a', 'x', null, 0, 5 );
        $block->put( 'b', 'y', null, 0, 5 );
        $this->redis->resetCalls();
        $this->redis->failOnCall( 3 ); // rename and zrangebyscore succeed; the pipeline's multi is the third call and throws

        $this->assertFalse( $block->purgeByNode( 5 ) );

        $this->assertSame( 3, $this->redis->callCount() );
        $this->assertFalse( $block->isEnabled() );
    }

    public function testASuccessfulRequestLogsNothing()
    {
        $block = $this->block();
        $block->get( 'k' );
        $block->put( 'k', 'v', null, 3, 4 );
        $this->assertSame( 'v', $block->get( 'k' ) );
        $this->assertTrue( $block->purgeByNode( 4 ) );
        $this->assertTrue( $block->purgeBySubTree( 3 ) );

        $this->assertTrue( $block->isEnabled() );
        $this->assertSame( array(), $this->errors );
    }
}
