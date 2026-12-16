<?php
/**
 * Cluster mode (1.0.2.17) inside an Exponential 6.0.15 installation: the block cache connects through the connection
 * layer as a cluster and keeps every key of the installation under one hash tag; the INI cache connects from
 * EXP_INI__valkey__ValkeySettings__ environment variables; one cache entry round-trips through each.
 *
 *   VALKEY_TEST_CLUSTER_SEEDS=127.0.0.1:7001,127.0.0.1:7002,127.0.0.1:7003 [VALKEY_TEST_USER=... VALKEY_TEST_PASSWORD=...] \
 *   php vendor/bin/phpunit extension/sevenx_valkey_cache/tests/kernel/sevenxValkeyClusterModeKernelTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package sevenx_valkey_cache
 */

class sevenxValkeyClusterModeKernelTest extends ezpTestCase
{
    private $seeds;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seeds = getenv( 'VALKEY_TEST_CLUSTER_SEEDS' );
        if ( !$this->seeds || !class_exists( 'RedisCluster' ) || !class_exists( 'sevenxValkeyConnection' ) )
            $this->markTestSkipped( 'Needs VALKEY_TEST_CLUSTER_SEEDS, RedisCluster and sevenx_valkey' );
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Mode', 'cluster' );
        ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Seeds', explode( ',', $this->seeds ) );
        if ( getenv( 'VALKEY_TEST_USER' ) )
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'Username', getenv( 'VALKEY_TEST_USER' ) );
        if ( getenv( 'VALKEY_TEST_PASSWORD' ) )
            ezpINIHelper::setINISetting( 'valkey.ini', 'ValkeySettings', 'PasswordEnvVar', 'VALKEY_TEST_PASSWORD' );
        sevenxValkeyConnection::reset();
    }

    protected function tearDown(): void
    {
        ezpINIHelper::restoreINISettings();
        if ( class_exists( 'sevenxValkeyConnection', false ) )
            sevenxValkeyConnection::reset();
        parent::tearDown();
    }

    public function testTheBlockCacheGetsAClusterAndOneHashTag()
    {
        $redis = sevenxValkeyCacheBlock::layerConnection();
        $this->assertInstanceOf( 'RedisCluster', $redis );
        $prefix = sevenxValkeyCacheBlock::clusterPrefix( 'svc-kt-' . bin2hex( random_bytes( 5 ) ) . ':' );
        $this->assertMatchesRegularExpression( '/^\{svc-kt-[0-9a-f]+\}:$/', $prefix );
        $block = sevenxValkeyCacheBlock::forTests( $redis, array( 'prefix' => $prefix, 'localCache' => false ) );
        $this->assertFalse( $block->get( 'page' ) );
        $this->assertTrue( $block->put( 'page', 'content', null, 0, 77 ) );
        $this->assertSame( 'content', $block->get( 'page', false ) );
        $this->assertTrue( $block->purgeIndexList( array(), array( 77 ) ) !== false );
        $this->assertFalse( $block->get( 'page', false ) );
        sevenxValkeyCacheBlock::deleteKeys( $redis, $prefix );
    }

    public function testTheIniCacheConnectsFromTheEnvironment()
    {
        $environment = array( 'EXP_INI__valkey__ValkeySettings__Mode' => 'cluster', 'EXP_INI__valkey__ValkeySettings__Seeds' => json_encode( explode( ',', $this->seeds ) ) );
        if ( getenv( 'VALKEY_TEST_USER' ) )
            $environment['EXP_INI__valkey__ValkeySettings__Username'] = getenv( 'VALKEY_TEST_USER' );
        if ( getenv( 'VALKEY_TEST_PASSWORD' ) )
            $environment['EXP_INI__valkey__ValkeySettings__PasswordEnvVar'] = 'VALKEY_TEST_PASSWORD';
        $redis = sevenxValkeyINICache::environmentConnection( $environment );
        $this->assertInstanceOf( 'RedisCluster', $redis );
        $key = 'svc-kt-ini-' . bin2hex( random_bytes( 5 ) );
        $this->assertTrue( (bool)$redis->set( $key, 'v', array( 'ex' => 30 ) ) );
        $this->assertSame( 'v', $redis->get( $key ) );
        $redis->del( $key );
        $this->assertNull( sevenxValkeyINICache::environmentConnection( array() ), 'without the variables: as before' );
    }
}
