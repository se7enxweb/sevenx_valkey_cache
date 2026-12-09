<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// 1.0.2.13: the in-memory LocalCache belongs to one request. A persistent worker (Velocity) kept its entries for
// every later request, so a purge in Valkey did not reach a page the worker held in memory until it was restarted.
// No Valkey and no kernel needed: the object is built without its constructor around a stand-in for the connection.
//

require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';

/** A stand-in for the Redis connection: a key/value store and sets, counting its reads. */
class sevenxValkeyCacheBlockLocalCacheTestStore
{
    public $values = array();
    public $sets = array();
    public $reads = 0;

    public function get( $key )
    {
        $this->reads++;
        return array_key_exists( $key, $this->values ) ? $this->values[$key] : false;
    }

    public function del( $key )
    {
        unset( $this->values[$key], $this->sets[$key] );
        return 1;
    }

    public function sMembers( $key )
    {
        return isset( $this->sets[$key] ) ? array_keys( $this->sets[$key] ) : array();
    }

    public function sCard( $key )
    {
        return isset( $this->sets[$key] ) ? count( $this->sets[$key] ) : 0;
    }

    public function mGet( array $keys )
    {
        $this->reads++;
        $out = array();
        foreach ( $keys as $key )
            $out[] = array_key_exists( $key, $this->values ) ? $this->values[$key] : false;
        return $out;
    }
}

class sevenxValkeyCacheBlockLocalCacheTest extends PHPUnit\Framework\TestCase
{
    private $savedRequestTime;

    protected function setUp(): void
    {
        $this->savedRequestTime = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? $_SERVER['REQUEST_TIME_FLOAT'] : null;
    }

    protected function tearDown(): void
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = $this->savedRequestTime;
        $this->setStatic( 'instance', null );
    }

    private function setStatic( $name, $value )
    {
        $p = new ReflectionProperty( 'sevenxValkeyCacheBlock', $name );
        if ( PHP_VERSION_ID < 80100 )
            $p->setAccessible( true );
        $p->setValue( null, $value );
    }

    /** A cache object as the constructor would make it with LocalCache=enabled, on the stand-in store. */
    private function cache( sevenxValkeyCacheBlockLocalCacheTestStore $store )
    {
        $class = new ReflectionClass( 'sevenxValkeyCacheBlock' );
        $cache = $class->newInstanceWithoutConstructor();
        $set = array(
            'redis' => $store, 'reader' => $store, 'enabled' => true, 'useLocalCache' => true,
            'prefix' => 'test:', 'installationPrefixes' => array( 'test:' ), 'prefetchMaxKeys' => 32,
        );
        foreach ( $set as $name => $value )
        {
            $p = $class->getProperty( $name );
            if ( PHP_VERSION_ID < 80100 )
                $p->setAccessible( true );
            $p->setValue( $cache, $value );
        }
        return $cache;
    }

    private function startRequest( $time )
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = $time;
    }

    public function testOneRequestReadsAnEntryFromValkeyOnce()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $key = $cache->cacheKeysToKey( 'view-1' );
        $store->values[$key] = 'old page';

        $this->startRequest( 1000.1 );
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 1, $store->reads, 'the second read of one request is served from memory' );
    }

    public function testTwoRequestsDoNotShareLocalEntries()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $key = $cache->cacheKeysToKey( 'view-1' );
        $store->values[$key] = 'old page';

        $this->startRequest( 1000.1 );
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 1, $cache->localCacheCount() );

        // another process (the admin) purges the entry in Valkey and the page is rendered again
        $store->values[$key] = 'new page';

        $this->startRequest( 1000.2 );
        $this->assertSame( 'new page', $cache->get( 'view-1', false ), 'the next request reads Valkey, not the old copy' );
        $this->assertSame( 2, $store->reads );
    }

    public function testTheObjectAWorkerKeptFromItsWarmUpStartsEmpty()
    {
        // a Velocity worker serves its requests with the object its warm-up (or its first request) made
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $key = $cache->cacheKeysToKey( 'view-1' );
        $store->values[$key] = 'warm-up page';
        $this->startRequest( 1000.1 );
        $cache->get( 'view-1', false );

        unset( $store->values[$key] );
        $this->startRequest( 1000.3 );
        $this->assertFalse( $cache->get( 'view-1', false ), 'a purged entry is not served from memory' );
    }

    public function testThePreinputListenerEmptiesTheLocalCache()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $store->values[$cache->cacheKeysToKey( 'view-1' )] = 'page';
        $this->startRequest( 1000.1 );
        $cache->get( 'view-1', false );
        $this->assertSame( 1, $cache->localCacheCount() );

        $this->setStatic( 'instance', $cache );
        sevenxValkeyCacheBlock::startRequest();
        $this->assertSame( 0, $cache->localCacheCount() );
    }

    public function testThePreinputListenerConnectsToNothingWhenTheCacheWasNotUsed()
    {
        $this->setStatic( 'instance', null );
        sevenxValkeyCacheBlock::startRequest();
        $p = new ReflectionProperty( 'sevenxValkeyCacheBlock', 'instance' );
        if ( PHP_VERSION_ID < 80100 )
            $p->setAccessible( true );
        $this->assertNull( $p->getValue() );
    }

    public function testAPurgeByNodeClearsTheLocalEntries()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $indexed = $cache->cacheKeysToKey( 'view-node-62' );
        $unlisted = $cache->cacheKeysToKey( 'view-node-62-variant' );
        $store->values[$indexed] = 'old';
        $store->values[$unlisted] = 'old variant';
        $store->sets['test:idx:node:62'] = array( $indexed => true );

        $this->startRequest( 1000.1 );
        $cache->get( 'view-node-62', false );
        $cache->get( 'view-node-62-variant', false );
        $this->assertSame( 2, $cache->localCacheCount() );

        $cache->purgeByNode( 62 );
        $this->assertSame( 0, $cache->localCacheCount(), 'also the entry the index no longer lists' );
        $this->assertArrayNotHasKey( $indexed, $store->values );

        $store->values[$unlisted] = 'new variant';
        $this->assertSame( 'new variant', $cache->get( 'view-node-62-variant', false ) );
    }

    public function testAPurgeBySubTreeClearsTheLocalEntries()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $key = $cache->cacheKeysToKey( 'view-sub' );
        $store->values[$key] = 'old';
        $store->sets['test:idx:subtree:2'] = array( $key => true );

        $this->startRequest( 1000.1 );
        $cache->get( 'view-sub', false );
        $cache->purgeBySubTree( 2 );
        $this->assertSame( 0, $cache->localCacheCount() );
        $this->assertFalse( $cache->get( 'view-sub', false ) );
    }

    public function testAPrefetchKeepsNoMissAsAnEntry()
    {
        $store = new sevenxValkeyCacheBlockLocalCacheTestStore();
        $cache = $this->cache( $store );
        $present = $cache->cacheKeysToKey( 'a' );
        $expired = $cache->cacheKeysToKey( 'b' );
        $store->values[$present] = 'A';
        $store->sets['test:idx:node:7'] = array( $present => true, $expired => true );

        $this->startRequest( 1000.1 );
        $cache->prefetchByNode( 7 );
        $this->assertSame( 1, $cache->localCacheCount() );
    }
}
