<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// 1.0.2.13: the in-memory LocalCache belongs to one request. A persistent worker (Velocity) kept its entries for
// every later request, so a purge in Valkey did not reach a page the worker held in memory until it was restarted.
// No Valkey and no kernel needed: forTests() builds the object around the in-memory connection fake.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

class sevenxValkeyCacheBlockLocalCacheTest extends PHPUnit\Framework\TestCase
{
    private $hadRequestTime;
    private $savedRequestTime;
    /** @var InMemoryRedis */
    private $store;

    protected function setUp(): void
    {
        $this->hadRequestTime = array_key_exists( 'REQUEST_TIME_FLOAT', $_SERVER );
        $this->savedRequestTime = $this->hadRequestTime ? $_SERVER['REQUEST_TIME_FLOAT'] : null;
        $this->store = new InMemoryRedis();
    }

    protected function tearDown(): void
    {
        if ( $this->hadRequestTime )
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->savedRequestTime;
        else
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
        $this->setStatic( 'instance', null );
    }

    private function setStatic( $name, $value )
    {
        $p = new ReflectionProperty( 'sevenxValkeyCacheBlock', $name );
        if ( PHP_VERSION_ID < 80100 )
            $p->setAccessible( true );
        $p->setValue( null, $value );
    }

    /** A cache object as the constructor would make it with LocalCache=enabled, on the in-memory store. */
    private function cache()
    {
        return sevenxValkeyCacheBlock::forTests( $this->store, array( 'prefetchMaxKeys' => 32, 'logger' => function ( $m ) {},
            'clock' => function () { return $this->store->now(); } ) );
    }

    private function startRequest( $time )
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = $time;
    }

    /** Reads of entries sent to the store (GET and MGET). */
    private function reads()
    {
        return count( $this->store->callsTo( 'get' ) ) + count( $this->store->callsTo( 'mget' ) );
    }

    public function testOneRequestReadsAnEntryFromValkeyOnce()
    {
        $cache = $this->cache();
        $key = $cache->cacheKeysToKey( 'view-1' );
        $this->store->set( $key, 'old page' );

        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 1, $this->reads(), 'the second read of one request is served from memory'  );
    }

    public function testTwoRequestsDoNotShareLocalEntries()
    {
        $cache = $this->cache();
        $key = $cache->cacheKeysToKey( 'view-1' );
        $this->store->set( $key, 'old page' );

        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $this->assertSame( 'old page', $cache->get( 'view-1', false ) );
        $this->assertSame( 1, $cache->localCacheCount() );

        // another process (the admin) purges the entry in Valkey and the page is rendered again
        $this->store->set( $key, 'new page' );

        $this->startRequest( 1000.2 );
        $this->assertSame( 'new page', $cache->get( 'view-1', false ), 'the next request reads Valkey, not the old copy' );
        $this->assertSame( 2, $this->reads()  );
    }

    public function testTheObjectAWorkerKeptFromItsWarmUpStartsEmpty()
    {
        // a Velocity worker serves its requests with the object its warm-up (or its first request) made
        $cache = $this->cache();
        $key = $cache->cacheKeysToKey( 'view-1' );
        $this->store->set( $key, 'warm-up page' );
        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $cache->get( 'view-1', false );

        $this->store->del( $key );
        $this->startRequest( 1000.3 );
        $this->assertFalse( $cache->get( 'view-1', false ), 'a purged entry is not served from memory' );
    }

    public function testThePreinputListenerEmptiesTheLocalCache()
    {
        $cache = $this->cache();
        $this->store->set( $cache->cacheKeysToKey( 'view-1' ), 'page' );
        $this->startRequest( 1000.1 );
        $cache->forRequest();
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
        $cache = $this->cache();
        $indexed = $cache->cacheKeysToKey( 'view-node-62' );
        $unlisted = $cache->cacheKeysToKey( 'view-node-62-variant' );
        $this->store->set( $indexed, 'old' );
        $this->store->set( $unlisted, 'old variant' );
        $this->store->zAdd( 'test:zidx:node:62', $this->store->now() + 3600, $indexed );

        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $cache->get( 'view-node-62', false );
        $cache->get( 'view-node-62-variant', false );
        $this->assertSame( 2, $cache->localCacheCount() );

        $cache->purgeByNode( 62 );
        $this->assertSame( 0, $cache->localCacheCount(), 'also the entry the index no longer lists' );
        $this->assertSame( 0, $this->store->exists( $indexed ) );

        $this->store->set( $unlisted, 'new variant' );
        $this->assertSame( 'new variant', $cache->get( 'view-node-62-variant', false ) );
    }

    public function testAPurgeBySubTreeClearsTheLocalEntries()
    {
        $cache = $this->cache();
        $key = $cache->cacheKeysToKey( 'view-sub' );
        $this->store->set( $key, 'old' );
        $this->store->zAdd( 'test:zidx:subtree:2', $this->store->now() + 3600, $key );

        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $cache->get( 'view-sub', false );
        $cache->purgeBySubTree( 2 );
        $this->assertSame( 0, $cache->localCacheCount() );
        $this->assertFalse( $cache->get( 'view-sub', false ) );
    }

    public function testAPrefetchKeepsNoMissAsAnEntry()
    {
        $cache = $this->cache();
        $present = $cache->cacheKeysToKey( 'a' );
        $expired = $cache->cacheKeysToKey( 'b' );
        $this->store->set( $present, 'A' );
        $this->store->zAdd( 'test:zidx:node:7', $this->store->now() + 3600, $present, $this->store->now() + 3600, $expired );

        $this->startRequest( 1000.1 );
        $cache->forRequest();
        $cache->prefetchByNode( 7 );
        $this->assertSame( 1, $cache->localCacheCount() );
    }
}
