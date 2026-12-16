<?php
/**
 * File containing the sevenxValkeyCacheCheck class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package sevenx_valkey_cache
 */

/**
 * The connection check of bin/php/ezvalkeycachecheck.php: writes, reads and deletes a test entry and reports the
 * server's version, mode, memory in use and limit and eviction policy. Entries, indexes and INI data carry lifetimes,
 * but the generation counter, the expiry timestamps and locks in flight must not be evicted before their time, so a
 * policy that evicts any key (allkeys-*) and noeviction (writes fail when memory is full) are warned about;
 * volatile-lru is recommended. Redmine #16915 (add-valkey-cache-serverless, D8).
 *
 * @since 1.0.2.16
 * @package sevenx_valkey_cache
 */
class sevenxValkeyCacheCheck
{
    /** The eviction policy the documentation recommends */
    const RECOMMENDED_POLICY = 'volatile-lru';

    /**
     * Runs the check.
     *
     * @param object|null $redis a connection (sevenxValkeyConnection::open() by default)
     * @param callable $report function( $status, $text ), status PASS, WARN, FAIL, INFO
     * @return bool whether every check passed (warnings do not fail it)
     */
    public static function run( $redis, $report )
    {
        if ( !$redis )
        {
            $report( 'FAIL', 'Cannot connect to Valkey (see the error log for the address and the error).' );
            return false;
        }
        $ok = true;
        try
        {
            $key = 'exp-check:' . bin2hex( random_bytes( 6 ) );
            $redis->set( $key, 'ok', array( 'ex' => 60 ) );
            if ( $redis->get( $key ) === 'ok' )
                $report( 'PASS', 'Wrote and read a test entry.' );
            else
                $ok = self::fail( $report, 'The test entry read back differs.' );
            $redis->del( $key );
            if ( !$redis->exists( $key ) )
                $report( 'PASS', 'Deleted the test entry.' );
            else
                $ok = self::fail( $report, 'The test entry could not be deleted.' );

            $info = self::info( $redis );
            $report( 'INFO', sprintf( 'Server %s %s, mode %s, memory used %s, limit %s, eviction policy %s.',
                $info['server'], $info['version'], $info['mode'], $info['used_memory_human'], $info['maxmemory_human'], $info['policy'] ) );
            foreach ( self::policyWarnings( $info['policy'] ) as $warning )
                $report( 'WARN', $warning );
        }
        catch ( Exception $e )
        {
            $ok = self::fail( $report, 'A command failed: ' . get_class( $e ) . ' ' . $e->getMessage() );
        }
        return $ok;
    }

    /**
     * The warnings for an eviction policy (pure).
     *
     * @param string $policy
     * @return string[]
     */
    public static function policyWarnings( $policy )
    {
        $policy = strtolower( trim( (string)$policy ) );
        if ( strpos( $policy, 'allkeys-' ) === 0 )
            return array( "The eviction policy $policy can evict keys without a lifetime: the expiry timestamps, the generation counter and locks can be lost. Use " . self::RECOMMENDED_POLICY . '.' );
        if ( $policy === 'noeviction' )
            return array( 'The eviction policy noeviction makes writes fail when memory is full. Use ' . self::RECOMMENDED_POLICY . '.' );
        return array();
    }

    /** @return array server, version, mode, used_memory_human, maxmemory_human, policy */
    private static function info( $redis )
    {
        $result = array( 'server' => 'valkey/redis', 'version' => '?', 'mode' => 'single', 'used_memory_human' => '?',
                         'maxmemory_human' => '?', 'policy' => '?' );
        $flatten = function ( $info ) {
            // RedisCluster returns one array per node; the first node speaks for all
            if ( is_array( $info ) && $info && is_array( reset( $info ) ) )
                return reset( $info );
            return is_array( $info ) ? $info : array();
        };
        $server = $redis instanceof RedisCluster ? $flatten( $redis->info( $redis->_masters()[0], 'server' ) ) : $flatten( $redis->info( 'server' ) );
        $memory = $redis instanceof RedisCluster ? $flatten( $redis->info( $redis->_masters()[0], 'memory' ) ) : $flatten( $redis->info( 'memory' ) );
        if ( isset( $server['valkey_version'] ) )
        {
            $result['server'] = 'Valkey';
            $result['version'] = $server['valkey_version'];
        }
        elseif ( isset( $server['redis_version'] ) )
        {
            $result['server'] = 'Redis';
            $result['version'] = $server['redis_version'];
        }
        if ( isset( $server['redis_mode'] ) )
            $result['mode'] = $server['redis_mode'];
        foreach ( array( 'used_memory_human', 'maxmemory_human' ) as $field )
            if ( isset( $memory[$field] ) )
                $result[$field] = $memory[$field];
        if ( isset( $memory['maxmemory_policy'] ) )
            $result['policy'] = $memory['maxmemory_policy'];
        return $result;
    }

    private static function fail( $report, $text )
    {
        $report( 'FAIL', $text );
        return false;
    }
}
