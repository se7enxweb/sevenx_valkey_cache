<?php
/**
 * File containing the sevenxValkeyExpiryStorage class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package sevenx_valkey_cache
 */

/**
 * The expiry timestamps of a site (what expiry.php holds) in one Valkey hash shared by every server and function
 * instance: site.ini [FileSettings] ExpiryStorage=sevenxValkeyExpiryStorage (kernel interface expExpiryStorage,
 * Exponential 6.0.15). raise() sets a value only when it is larger (a Lua max, atomic), increment() is HINCRBY, so
 * concurrent instances never lose an update. The hash has no lifetime and lies outside the cache generation: a clear
 * of all caches does not drop it. When Valkey cannot be reached the store is empty, which makes caches count as
 * expired (the safe side). Redmine #16915 (add-valkey-cache-serverless, D6).
 *
 * @since 1.0.2.16
 * @package sevenx_valkey_cache
 */
class sevenxValkeyExpiryStorage implements expExpiryStorage
{
    /** Sets each field to the larger of the stored and the given value */
    const RAISE_SCRIPT = "for i = 1, #ARGV, 2 do local cur = tonumber(redis.call('hget', KEYS[1], ARGV[i])) local new = tonumber(ARGV[i+1]) if (not cur) or new > cur then redis.call('hset', KEYS[1], ARGV[i], ARGV[i+1]) end end return 1";

    /** @var string */
    private $scope;

    /** @var string the hash key */
    private $key;

    /**
     * @param string $scope the expiry.php path the store stands for
     */
    public function __construct( $scope )
    {
        $this->scope = (string)$scope;
        $state = sevenxValkeyClusterFileHandler::state();
        $this->key = $state['prefix'] . 'expiry:{' . $this->scope . '}';
    }

    /** @return string the hash key (tests, the check) */
    public function key()
    {
        return $this->key;
    }

    public function name()
    {
        return $this->scope;
    }

    public function load()
    {
        $redis = sevenxValkeyClusterFileHandler::redis();
        if ( !$redis )
            return array();
        try
        {
            $values = $redis->hGetAll( $this->key );
            return is_array( $values ) ? array_map( array( __CLASS__, 'number' ), $values ) : array();
        }
        catch ( Exception $e )
        {
            self::failed( $e );
            return array();
        }
    }

    public function raise( array $values )
    {
        $redis = sevenxValkeyClusterFileHandler::redis();
        if ( !$redis || !$values )
            return;
        $args = array( $this->key );
        foreach ( $values as $name => $value )
        {
            $args[] = (string)$name;
            $args[] = (string)$value;
        }
        try
        {
            $redis->eval( self::RAISE_SCRIPT, $args, 1 );
        }
        catch ( Exception $e )
        {
            self::failed( $e );
        }
    }

    public function increment( $name )
    {
        $redis = sevenxValkeyClusterFileHandler::redis();
        if ( !$redis )
            return time();
        try
        {
            return (int)$redis->hIncrBy( $this->key, (string)$name, 1 );
        }
        catch ( Exception $e )
        {
            self::failed( $e );
            return time();
        }
    }

    public function values( array $names )
    {
        $result = array_fill_keys( $names, null );
        $redis = sevenxValkeyClusterFileHandler::redis();
        if ( !$redis || !$names )
            return $result;
        try
        {
            $values = $redis->hMGet( $this->key, array_map( 'strval', $names ) );
            foreach ( $names as $name )
            {
                if ( isset( $values[$name] ) && $values[$name] !== false )
                    $result[$name] = self::number( $values[$name] );
            }
        }
        catch ( Exception $e )
        {
            self::failed( $e );
        }
        return $result;
    }

    /** @return int|float a stored value as the number it was */
    public static function number( $value )
    {
        return strpbrk( (string)$value, '.E' ) !== false ? (float)$value : (int)$value;
    }

    private static function failed( $e )
    {
        if ( class_exists( 'eZDebug' ) )
            eZDebug::writeError( 'Valkey expiry store unavailable: ' . get_class( $e ), __CLASS__ );
    }
}
