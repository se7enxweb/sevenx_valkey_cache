<?php
/**
 * sevenxValkeyCacheHandler: which entries a content change purges, run against the in-memory connection fake. The
 * path lookup and the store are supplied by a subclass, so no kernel and no database are needed.
 *   phpunit tests/sevenxValkeyCacheHandlerTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !interface_exists( 'ezpStaticCache' ) )
{
    /** The kernel's interface, for a run without the kernel */
    interface ezpStaticCache
    {
        public function generateNodeListCache( $nodeList );
        public function generateAlwaysUpdatedCache( $quiet = false, $cli = false, $delay = true );
        public function generateCache( $force = false, $quiet = false, $cli = false, $delay = true );
        public function cacheURL( $url, $nodeID = false, $skipExisting = false, $delay = true );
        public function removeURL( $url );
    }
}
if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
if ( !class_exists( 'sevenxValkeyCacheHandler' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycachehandler.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheHandlerTestHandler extends sevenxValkeyCacheHandler
{
    public $store;
    public $paths = array();
    public $lookups = array();

    protected function cache()
    {
        return $this->store;
    }

    protected function fetchPathStrings( array $nodeIDs )
    {
        $this->lookups[] = $nodeIDs;
        return array_intersect_key( $this->paths, array_flip( $nodeIDs ) );
    }
}

class sevenxValkeyCacheHandlerTest extends PHPUnit\Framework\TestCase
{
    private $redis;
    private $block;
    private $handler;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->block = sevenxValkeyCacheBlock::forTests( $this->redis );
        $this->handler = new sevenxValkeyCacheHandlerTestHandler();
        $this->handler->store = $this->block;
    }

    /** Puts a block that expires with a subtree and/or a node; true if it is still cached afterwards */
    private function put( $name, $subTree, $node = 0 )
    {
        $this->block->put( $name, 'content', null, $subTree, $node );
    }

    private function cached( $name )
    {
        return $this->redis->get( $this->block->cacheKeysToKey( $name ) ) !== false;
    }

    public function testMenuKeyedToATopNodeIsPurgedWhenADescendantChanges()
    {
        $this->handler->paths = array( 62 => '/1/2/60/61/62/' );
        $this->put( 'menu2', 2 );
        $this->put( 'menu60', 60 );
        $this->put( 'menu61', 61 );
        $this->put( 'node62', 0, 62 );
        $this->put( 'other', 70 );

        $this->handler->generateNodeListCache( array( 62 ) );

        foreach ( array( 'menu2', 'menu60', 'menu61', 'node62' ) as $name )
            $this->assertFalse( $this->cached( $name ), $name );
        $this->assertTrue( $this->cached( 'other' ) );
    }

    public function testEveryLocationOfAnObjectPurgesItsAncestors()
    {
        $this->handler->paths = array( 62 => '/1/2/60/62/', 81 => '/1/2/80/81/' );
        $this->put( 'a', 60 );
        $this->put( 'b', 80 );
        $this->put( 'c', 99 );

        $this->handler->generateNodeListCache( array( 62, 81 ) );

        $this->assertFalse( $this->cached( 'a' ) );
        $this->assertFalse( $this->cached( 'b' ) );
        $this->assertTrue( $this->cached( 'c' ) );
    }

    public function testTheRootNodeIsNeverPurgedBySubtree()
    {
        $this->handler->paths = array( 62 => '/1/2/62/' );
        $this->put( 'root', 1 );

        $this->handler->generateNodeListCache( array( 62 ) );

        $this->assertTrue( $this->cached( 'root' ) );
    }

    public function testEachDistinctIdIsPurgedOnce()
    {
        $this->handler->paths = array( 62 => '/1/2/60/62/', 63 => '/1/2/60/63/' );
        $store = $this->getMockBuilder( 'sevenxValkeyCacheBlock' )->disableOriginalConstructor()
            ->onlyMethods( array( 'isEnabled', 'purgeIndexList', 'purgeBySubTree', 'purgeByNode' ) )->getMock();
        $store->method( 'isEnabled' )->willReturn( true );
        $subTrees = array();
        $nodes = array();
        // one batched purge of every index, not one round trip per subtree or node
        $store->expects( $this->once() )->method( 'purgeIndexList' )->willReturnCallback( function ( $s, $n ) use ( &$subTrees, &$nodes ) { $subTrees = $s; $nodes = $n; return true; } );
        $store->expects( $this->never() )->method( 'purgeBySubTree' );
        $store->expects( $this->never() )->method( 'purgeByNode' );
        $this->handler->store = $store;

        $this->handler->generateNodeListCache( array( 62, 63, 62 ) );

        sort( $subTrees );
        $this->assertSame( array( 2, 60, 62, 63 ), $subTrees );
        sort( $nodes );
        $this->assertSame( array( 62, 63 ), $nodes );
        $this->assertCount( 1, $this->handler->lookups );
    }

    public function testANodeWithoutARowIsStillPurgedAsItself()
    {
        $this->handler->paths = array();
        $this->put( 'sub', 62 );
        $this->put( 'node', 0, 62 );

        $this->handler->generateNodeListCache( array( 62 ) );

        $this->assertFalse( $this->cached( 'sub' ) );
        $this->assertFalse( $this->cached( 'node' ) );
    }

    public function testEmptyAndInvalidListsDoNothing()
    {
        $this->put( 'sub', 62 );
        foreach ( array( array(), 'x', null, array( 0, -3, 'abc' ) ) as $list )
            $this->handler->generateNodeListCache( $list );
        $this->assertTrue( $this->cached( 'sub' ) );
        $this->assertSame( array(), $this->handler->lookups );
    }

    public function testNodeIdsAreNormalisedToIntegers()
    {
        $this->handler->paths = array( 62 => '/1/2/62/' );
        $this->put( 'sub', 2 );

        $this->handler->generateNodeListCache( array( '62' ) );

        $this->assertSame( array( array( 62 ) ), $this->handler->lookups );
        $this->assertFalse( $this->cached( 'sub' ) );
    }

    public function testPurgeWithTheCacheSwitchedOffLogsTheAffectedNodes()
    {
        $errors = array();
        $store = sevenxValkeyCacheBlock::forTests( null, array( 'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; } ) );
        $this->assertFalse( $store->isEnabled() );
        $this->handler->store = $store;
        $this->handler->paths = array( 62 => '/1/2/60/62/' );

        $this->handler->generateNodeListCache( array( 62 ) );

        $text = implode( "\n", $errors );
        $this->assertStringContainsString( 'not purged: ', $text );
        foreach ( array( 'subtree 2', 'subtree 60', 'subtree 62', 'node 62' ) as $what )
            $this->assertMatchesRegularExpression( '/not purged: (.*, )?' . $what . '(,|$)/m', $text );
        $this->assertStringNotContainsString( 'subtree 1', str_replace( 'subtree 1' . '0', '', $text ), 'the root is not purged' );
    }

    public function testPurgeAfterTheServerFailedEarlierInTheRequestLogsTheAffectedNodes()
    {
        $errors = array();
        $store = sevenxValkeyCacheBlock::forTests( $this->redis, array( 'logger' => function ( $m ) use ( &$errors ) { $errors[] = $m; } ) );
        $this->redis->failOnCommand( 'get', 1 );
        $store->get( 'k', false );
        $this->assertFalse( $store->isEnabled() );
        $errors = array();
        $this->handler->store = $store;

        $this->handler->generateNodeListCache( array( 7 ) );

        $this->assertMatchesRegularExpression( '/not purged: (.*, )?node 7(,|$)/m', implode( "\n", $errors ) );
    }

    public function testTheKernelNeedNotWorkOutURLsForThisHandler()
    {
        $this->assertFalse( $this->handler->needsCacheURLs(), 'no page is stored by URL' );
    }
}
