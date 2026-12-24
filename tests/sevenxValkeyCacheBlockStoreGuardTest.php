<?php
//
// Sevenx Valkey Cache extension for Exponential
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
// GNU General Public License v2.0 (or any later version)
//
// putBlock() asks the kernel's cache guard (expCacheStoreGuard::allowStore(), Exponential 6.0.15) before it stores a
// {valkey-block}: a refused block (rendered while the database failed the request) is not stored and the generation
// lock is released. Without the guard the block is stored as before. Run against the in-memory connection fake; the
// guard is a stand-in declared here (the real one needs the kernel), allowing everything unless a test says otherwise.
//

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
require_once __DIR__ . '/Fake/InMemoryRedis.php';

if ( !class_exists( 'expCacheStoreGuard' ) )
{
    class expCacheStoreGuard
    {
        /** @var bool what allowStore() answers */
        public static $allow = true;
        /** @var array[] the calls: array( name, scope, data ) */
        public static $calls = array();

        public static function allowStore( $path, $scope, $data )
        {
            self::$calls[] = array( $path, $scope, $data );
            return self::$allow;
        }
    }
}

class sevenxValkeyCacheBlockStoreGuardTest extends PHPUnit\Framework\TestCase
{
    /** @var InMemoryRedis */
    private $redis;

    protected function setUp(): void
    {
        if ( !property_exists( 'expCacheStoreGuard', 'allow' ) )
            $this->markTestSkipped( 'The kernel\'s expCacheStoreGuard is loaded; this test needs the stand-in' );
        expCacheStoreGuard::$allow = true;
        expCacheStoreGuard::$calls = array();
        $this->redis = new InMemoryRedis();
    }

    protected function tearDown(): void
    {
        if ( property_exists( 'expCacheStoreGuard', 'allow' ) )
        {
            expCacheStoreGuard::$allow = true;
            expCacheStoreGuard::$calls = array();
        }
    }

    private function block()
    {
        $redis = $this->redis;
        return sevenxValkeyCacheBlock::forTests( $redis, array(
            'clock' => function () use ( $redis ) { return $redis->now(); },
            'lockTtl' => 30,
            'retryDelay' => 1,
            'localCache' => false,
        ) );
    }

    public function testAnAllowedBlockIsStored()
    {
        $block = $this->block();
        $this->assertFalse( $block->get( 'menu' ) );
        $this->assertTrue( $block->putBlock( 'menu', '<ul><li>a</li></ul>', 60 ) );
        $this->assertSame( '<ul><li>a</li></ul>', $this->block()->get( 'menu' ) );

        $this->assertCount( 1, expCacheStoreGuard::$calls );
        list( $name, $scope, $data ) = expCacheStoreGuard::$calls[0];
        $this->assertSame( 'valkey-block ' . $block->cacheKeysToKey( 'menu' ), $name );
        $this->assertSame( 'template-block', $scope );
        $this->assertSame( '<ul><li>a</li></ul>', $data );
    }

    public function testARefusedBlockIsNotStoredAndItsLockIsReleased()
    {
        $block = $this->block();
        $this->assertFalse( $block->get( 'menu' ), 'a miss: this request holds the generation lock' );
        $lockKey = $block->cacheKeysToKey( 'menu' ) . ':lock';
        $this->assertNotFalse( $this->redis->get( $lockKey ) );

        expCacheStoreGuard::$allow = false;
        $this->assertFalse( $block->putBlock( 'menu', '<ul></ul>', 60 ) );
        $this->assertFalse( $this->redis->get( $block->cacheKeysToKey( 'menu' ) ), 'nothing stored' );
        $this->assertFalse( $this->redis->get( $lockKey ), 'the lock is released at once, not at its TTL' );

        // the next (healthy) request generates and stores the block
        expCacheStoreGuard::$allow = true;
        $next = $this->block();
        $this->assertFalse( $next->get( 'menu' ) );
        $this->assertTrue( $next->putBlock( 'menu', '<ul><li>a</li></ul>', 60 ) );
        $this->assertSame( '<ul><li>a</li></ul>', $this->block()->get( 'menu' ) );
    }

    public function testPutIsNotGuarded()
    {
        expCacheStoreGuard::$allow = false;
        $block = $this->block();
        $this->assertTrue( $block->put( 'data', 'value', 60 ), 'put() stores what its caller hands it, as before' );
        $this->assertSame( array(), expCacheStoreGuard::$calls );
    }
}
