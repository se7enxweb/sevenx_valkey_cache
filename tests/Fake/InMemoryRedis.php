<?php
/**
 * An in-memory stand-in for the subset of phpredis the extension uses, for tests that run without a server and
 * without the redis extension.
 *
 * It is not a Redis implementation: Lua scripts are recognised by their text (see registerScript()), not run.
 * It offers what a test needs to be deterministic:
 *  - a clock the test controls (advance(), setNow(), or an injected callable), so expiry never depends on real time;
 *  - fault injection (failOnCall(), failOnCommand(), failAll()) that throws RedisException;
 *  - a record of every command (calls(), callsTo(), callCount()) to assert that nothing was sent after a failure;
 *  - a switch that makes EXPIRE ... GT unsupported, as on a server older than 7.0 (setExpireGtSupported());
 *  - OPT_SERIALIZER = SERIALIZER_PHP as phpredis applies it: string values are serialized by GET/SET/SETEX/MGET and
 *    _serialize(), but script arguments are sent as they are.
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

class InMemoryRedis
{
    const OPT_SERIALIZER = 1;
    const OPT_READ_TIMEOUT = 3;
    const SERIALIZER_NONE = 0;
    const SERIALIZER_PHP = 1;
    const PIPELINE = 2;
    const MULTI = 1;

    const SCRIPT_COMPARE_AND_DELETE =
        "if redis.call('get',KEYS[1])==ARGV[1] then return redis.call('del',KEYS[1]) end return 0";

    /** @var array key => array( 'type' => string|hash|set|zset, 'value' => mixed, 'expires' => float|null ) */
    private $data = array();
    private $now = 1000.0;
    /** @var callable|null */
    private $clock;
    private $options = array();
    private $calls = array();
    private $callCount = 0;
    private $failOnCall = array();
    private $failOnCommand = array();
    private $failAll = null;
    private $expireGt = true;
    private $version = '8.0.0';
    /** @var array list of array( 'match' => callable( string $script ): bool, 'run' => callable( array $keys, array $args ) ) */
    private $scripts = array();

    /**
     * @param callable|null $clock returns the current time in seconds (float); null: the internal clock, moved by
     *                             advance() and setNow(), which never reads the real time
     */
    private $softFail = array();
    private $lastError = null;

    public function __construct( $clock = null )
    {
        $this->clock = $clock;
        $this->registerScript(
            function ( $script ) { return self::normalizeScript( $script ) === self::SCRIPT_COMPARE_AND_DELETE; },
            function ( array $keys, array $args ) {
                $value = $this->peek( $keys[0], 'string' );
                return ( $value !== null && $value === $args[0] ) ? $this->del( $keys[0] ) : 0;
            } );
        // the fallback for a server without EXPIRE GT: sets a TTL only when it is longer than the current one. A script
        // that reads TTL compares whole seconds, one that reads PTTL milliseconds, as the real commands do.
        $this->registerScript(
            function ( $script ) {
                $s = strtolower( $script );
                return preg_match( "/redis\\.call\\('p?ttl'/", $s ) === 1 && strpos( $s, "redis.call('expire'" ) !== false;
            },
            function ( array $keys, array $args, $script ) {
                if ( strpos( strtolower( $script ), "redis.call('pttl'" ) !== false )
                    $raise = $this->pttl( $keys[0] ) < (int) $args[0] * 1000;
                else
                    $raise = $this->ttl( $keys[0] ) < (int) $args[0];
                if ( $raise )
                    return $this->expire( $keys[0], (int) $args[0] ) ? 1 : 0;
                return 0;
            } );
    }

    // ---- test controls ---------------------------------------------------------------------------------------

    public function now()
    {
        return $this->clock !== null ? (float) call_user_func( $this->clock ) : $this->now;
    }

    public function setNow( $seconds )
    {
        $this->now = (float) $seconds;
    }

    public function advance( $seconds )
    {
        $this->now += (float) $seconds;
    }

    /** false: EXPIRE with a mode (NX, XX, GT, LT) throws "unknown option", as Redis before 7.0 does. */
    public function setExpireGtSupported( $supported )
    {
        $this->expireGt = (bool) $supported;
        $this->version = $supported ? '8.0.0' : '6.2.0';
    }

    /**
     * Teaches eval() a script: $match( $scriptText ) says whether it is that script, $run( $keys, $args, $scriptText ) is
     * its effect.
     */
    public function registerScript( $match, $run )
    {
        array_unshift( $this->scripts, array( 'match' => $match, 'run' => $run ) );
    }

    /** The $n-th command from now on (1 = the next one; each command of a pipeline counts) throws. */
    public function failOnCall( $n, $exception = null )
    {
        $this->failOnCall[$this->callCount + (int) $n] = $exception;
    }

    /** The next $times commands called $name (case-insensitive, e.g. 'get', 'exec', 'sadd') throw. */
    /** The command answers with an error reply, as phpredis reports it: false, the message from getLastError(). */
    public function softFailOnCommand( $name, $message )
    {
        $this->softFail[strtolower( $name )] = $message;
    }

    public function getLastError()
    {
        return $this->lastError;
    }

    public function clearLastError()
    {
        $this->lastError = null;
        return true;
    }

    private function softFailed( $name )
    {
        if ( !isset( $this->softFail[$name] ) )
            return false;
        $this->lastError = $this->softFail[$name];
        return true;
    }

    public function failOnCommand( $name, $times = PHP_INT_MAX, $exception = null )
    {
        $this->failOnCommand[strtolower( $name )] = array( $times, $exception );
    }

    /** Every command from now on throws (the connection is gone). */
    public function failAll( $exception = null )
    {
        $this->failAll = array( $exception );
    }

    public function clearFaults()
    {
        $this->failOnCall = array();
        $this->failOnCommand = array();
        $this->failAll = null;
    }

    /** @return array list of array( lower-case command, arguments ) in the order they were run */
    public function calls()
    {
        return $this->calls;
    }

    public function callsTo( $name )
    {
        $name = strtolower( $name );
        return array_values( array_filter( $this->calls, function ( $c ) use ( $name ) { return $c[0] === $name; } ) );
    }

    public function callCount()
    {
        return $this->callCount;
    }

    public function resetCalls()
    {
        $this->calls = array();
        $this->callCount = 0;
        $this->failOnCall = array();
    }

    /** The live keys, sorted, without a command being recorded. */
    public function keys()
    {
        $keys = array();
        foreach ( array_keys( $this->data ) as $key )
            if ( $this->live( $key ) )
                $keys[] = $key;
        sort( $keys );
        return $keys;
    }

    // ---- connection ------------------------------------------------------------------------------------------

    public function connect( $host = null, $port = 6379, $timeout = 0.0 )
    {
        $this->enter( 'connect', func_get_args() );
        return true;
    }

    public function pconnect( $host = null, $port = 6379, $timeout = 0.0 )
    {
        $this->enter( 'pconnect', func_get_args() );
        return true;
    }

    public function select( $db )
    {
        $this->enter( 'select', func_get_args() );
        return true;
    }

    public function setOption( $option, $value )
    {
        $this->enter( 'setoption', func_get_args() );
        $this->options[$option] = $value;
        return true;
    }

    public function getOption( $option )
    {
        $this->enter( 'getoption', func_get_args() );
        return isset( $this->options[$option] ) ? $this->options[$option] : false;
    }

    public function info( $section = null )
    {
        $this->enter( 'info', func_get_args() );
        return array( 'redis_version' => $this->version );
    }

    // ---- serializer ------------------------------------------------------------------------------------------

    /** The value as it is stored with the current serializer option; not a server command, so not recorded. */
    public function _serialize( $value )
    {
        if ( $this->serializerIsPhp() )
            return serialize( $value );
        return is_scalar( $value ) ? (string) $value : $value;
    }

    private function serializerIsPhp()
    {
        return isset( $this->options[self::OPT_SERIALIZER] ) && $this->options[self::OPT_SERIALIZER] === self::SERIALIZER_PHP;
    }

    private function pack( $value )
    {
        return $this->serializerIsPhp() ? serialize( $value ) : $value;
    }

    private function unpack( $value )
    {
        if ( !$this->serializerIsPhp() || !is_string( $value ) )
            return $value;
        $v = @unserialize( $value );
        return ( $v === false && $value !== serialize( false ) ) ? $value : $v;
    }

    // ---- strings ---------------------------------------------------------------------------------------------

    public function get( $key )
    {
        $this->enter( 'get', func_get_args() );
        $v = $this->peek( $key, 'string' );
        return $v === null ? false : $this->unpack( $v );
    }

    /**
     * @param array|null $options phpredis style: array( 'nx', 'ex' => seconds ), also 'xx', 'px'; or an integer TTL
     */
    public function set( $key, $value, $options = null )
    {
        $this->enter( 'set', func_get_args() );
        $nx = false;
        $xx = false;
        $ttl = null;
        if ( is_int( $options ) )
            $ttl = (float) $options;
        elseif ( is_array( $options ) )
        {
            $nx = in_array( 'nx', $options, true ) || in_array( 'NX', $options, true );
            $xx = in_array( 'xx', $options, true ) || in_array( 'XX', $options, true );
            foreach ( $options as $k => $v )
            {
                if ( is_string( $k ) && strtolower( $k ) === 'ex' )
                    $ttl = (float) $v;
                elseif ( is_string( $k ) && strtolower( $k ) === 'px' )
                    $ttl = $v / 1000;
            }
        }
        $exists = $this->live( $key );
        if ( ( $nx && $exists ) || ( $xx && !$exists ) )
            return false;
        $this->data[$key] = array( 'type' => 'string', 'value' => $this->pack( $value ),
                                   'expires' => $ttl !== null ? $this->now() + $ttl : null );
        return true;
    }

    public function setEx( $key, $ttl, $value )
    {
        $this->enter( 'setex', func_get_args() );
        $this->data[$key] = array( 'type' => 'string', 'value' => $this->pack( $value ), 'expires' => $this->now() + (float) $ttl );
        return true;
    }

    public function mGet( array $keys )
    {
        $this->enter( 'mget', func_get_args() );
        $out = array();
        foreach ( $keys as $key )
        {
            $v = $this->peek( $key, 'string' );
            $out[] = $v === null ? false : $this->unpack( $v );
        }
        return $out;
    }

    public function exists( $key )
    {
        $this->enter( 'exists', func_get_args() );
        return $this->live( $key ) ? 1 : 0;
    }

    /** @param string|array $keys one key, a list, or several arguments */
    public function del( $keys )
    {
        $this->enter( 'del', func_get_args() );
        return $this->remove( func_get_args() );
    }

    public function unlink( $keys )
    {
        $this->enter( 'unlink', func_get_args() );
        if ( $this->softFailed( 'unlink' ) )
            return false;
        return $this->remove( func_get_args() );
    }

    // ---- hashes ----------------------------------------------------------------------------------------------

    public function hMSet( $key, array $fields )
    {
        $this->enter( 'hmset', func_get_args() );
        $h = $this->open( $key, 'hash' );
        foreach ( $fields as $f => $v )
            $h[$f] = $v;
        $this->store( $key, 'hash', $h );
        return true;
    }

    public function hGetAll( $key )
    {
        $this->enter( 'hgetall', func_get_args() );
        $v = $this->peek( $key, 'hash' );
        return $v === null ? array() : $v;
    }

    // ---- sets ------------------------------------------------------------------------------------------------

    public function sAdd( $key, $member )
    {
        $this->enter( 'sadd', func_get_args() );
        $set = $this->open( $key, 'set' );
        $added = 0;
        foreach ( array_slice( func_get_args(), 1 ) as $m )
        {
            if ( !isset( $set[(string) $m] ) )
                $added++;
            $set[(string) $m] = true;
        }
        $this->store( $key, 'set', $set );
        return $added;
    }

    public function sMembers( $key )
    {
        $this->enter( 'smembers', func_get_args() );
        $v = $this->peek( $key, 'set' );
        return $v === null ? array() : array_map( 'strval', array_keys( $v ) );
    }

    public function sCard( $key )
    {
        $this->enter( 'scard', func_get_args() );
        $v = $this->peek( $key, 'set' );
        return $v === null ? 0 : count( $v );
    }

    public function sRem( $key, $member )
    {
        $this->enter( 'srem', func_get_args() );
        $set = $this->open( $key, 'set' );
        $removed = 0;
        foreach ( array_slice( func_get_args(), 1 ) as $m )
            if ( isset( $set[(string) $m] ) )
            {
                unset( $set[(string) $m] );
                $removed++;
            }
        $this->store( $key, 'set', $set );
        return $removed;
    }

    // ---- sorted sets -----------------------------------------------------------------------------------------

    /** zAdd( key, score, member [, score, member ...] ), with an optional options array after the key. */
    public function zAdd( $key )
    {
        $this->enter( 'zadd', func_get_args() );
        $args = array_slice( func_get_args(), 1 );
        if ( isset( $args[0] ) && is_array( $args[0] ) )
            array_shift( $args );
        $z = $this->open( $key, 'zset' );
        $added = 0;
        for ( $i = 0; $i + 1 < count( $args ); $i += 2 )
        {
            if ( !isset( $z[(string) $args[$i + 1]] ) )
                $added++;
            $z[(string) $args[$i + 1]] = (float) $args[$i];
        }
        $this->store( $key, 'zset', $z );
        return $added;
    }

    public function zRemRangeByScore( $key, $min, $max )
    {
        $this->enter( 'zremrangebyscore', func_get_args() );
        $z = $this->open( $key, 'zset' );
        $removed = 0;
        foreach ( $z as $member => $score )
            if ( self::inRange( $score, $min, $max ) )
            {
                unset( $z[$member] );
                $removed++;
            }
        $this->store( $key, 'zset', $z );
        return $removed;
    }

    public function zRangeByScore( $key, $min, $max, array $options = array() )
    {
        $this->enter( 'zrangebyscore', func_get_args() );
        $z = $this->peek( $key, 'zset' );
        if ( $z === null )
            return array();
        $members = array();
        foreach ( $z as $member => $score )
            if ( self::inRange( $score, $min, $max ) )
                $members[] = array( (string) $member, $score );
        usort( $members, function ( $a, $b ) { return $a[1] <=> $b[1] ?: strcmp( $a[0], $b[0] ); } );
        if ( isset( $options['limit'] ) )
            $members = array_slice( $members, $options['limit'][0], $options['limit'][1] );
        if ( !empty( $options['withscores'] ) )
        {
            $out = array();
            foreach ( $members as $m )
                $out[$m[0]] = $m[1];
            return $out;
        }
        return array_map( function ( $m ) { return $m[0]; }, $members );
    }

    public function zCard( $key )
    {
        $this->enter( 'zcard', func_get_args() );
        $z = $this->peek( $key, 'zset' );
        return $z === null ? 0 : count( $z );
    }

    public function zScore( $key, $member )
    {
        $this->enter( 'zscore', func_get_args() );
        $z = $this->peek( $key, 'zset' );
        return ( $z !== null && isset( $z[(string) $member] ) ) ? $z[(string) $member] : false;
    }

    // ---- expiry, rename, scan --------------------------------------------------------------------------------

    /** @param string|null $mode NX, XX, GT or LT; throws RedisException when setExpireGtSupported( false ) */
    public function expire( $key, $ttl, $mode = null )
    {
        $this->enter( 'expire', func_get_args() );
        if ( $mode !== null && !$this->expireGt )
            throw new RedisException( 'ERR Unsupported option ' . $mode );
        if ( !$this->live( $key ) )
            return false;
        $new = $this->now() + (float) $ttl;
        $old = $this->data[$key]['expires'];
        switch ( $mode === null ? '' : strtoupper( $mode ) )
        {
            case 'NX': if ( $old !== null ) return false; break;
            case 'XX': if ( $old === null ) return false; break;
            // a key without a TTL counts as an infinite one: GT never applies, LT always does
            case 'GT': if ( $old === null || $new <= $old ) return false; break;
            case 'LT': if ( $old !== null && $new >= $old ) return false; break;
        }
        $this->data[$key]['expires'] = $new;
        return true;
    }

    /** Milliseconds left, -1 without a TTL, -2 without the key. */
    public function pttl( $key )
    {
        $this->enter( 'pttl', func_get_args() );
        if ( !$this->live( $key ) )
            return -2;
        $e = $this->data[$key]['expires'];
        return $e === null ? -1 : (int) round( ( $e - $this->now() ) * 1000 );
    }

    /** Seconds left, -1 without a TTL, -2 without the key. */
    public function ttl( $key )
    {
        $this->enter( 'ttl', func_get_args() );
        if ( !$this->live( $key ) )
            return -2;
        $e = $this->data[$key]['expires'];
        return $e === null ? -1 : (int) ceil( $e - $this->now() );
    }

    public function rename( $from, $to )
    {
        $this->enter( 'rename', func_get_args() );
        if ( $this->softFailed( 'rename' ) )
            return false;
        if ( !$this->live( $from ) )
            throw new RedisException( 'ERR no such key' );
        $this->data[$to] = $this->data[$from];
        if ( $from !== $to )
            unset( $this->data[$from] );
        return true;
    }

    /** SCAN in pages of $count keys (default 10) in key order; $iterator ends at 0. A MATCH glob: * ? [..] \ . */
    public function scan( &$iterator, $pattern = null, $count = 0 )
    {
        $this->enter( 'scan', array( $iterator, $pattern, $count ) );
        $keys = $this->keys();
        $offset = (int) $iterator;
        $page = (int) $count > 0 ? (int) $count : 10;
        $slice = array_slice( $keys, $offset, $page );
        $iterator = ( $offset + $page >= count( $keys ) ) ? 0 : $offset + $page;
        if ( $pattern !== null && $pattern !== '' )
        {
            $regex = self::globToRegex( $pattern );
            $slice = array_values( array_filter( $slice, function ( $k ) use ( $regex ) { return preg_match( $regex, $k ) === 1; } ) );
        }
        return $slice;
    }

    // ---- scripts and pipelines -------------------------------------------------------------------------------

    public function eval( $script, $args = array(), $numKeys = 0 )
    {
        $this->enter( 'eval', func_get_args() );
        if ( $this->softFailed( 'eval' ) )
            return false;
        $keys = array_slice( $args, 0, $numKeys );
        $argv = array_slice( $args, $numKeys );
        foreach ( $this->scripts as $s )
            if ( call_user_func( $s['match'], $script ) )
                return call_user_func( $s['run'], $keys, $argv, $script );
        throw new RedisException( 'ERR the fake does not know this script' );
    }

    /** @return InMemoryRedisPipeline commands queue up and run at exec() */
    public function multi( $mode = self::MULTI )
    {
        $this->enter( 'multi', func_get_args() );
        return new InMemoryRedisPipeline( $this );
    }

    /** Runs a queued list array( array( name, args ) ); used by the pipeline. */
    public function runQueue( array $queue )
    {
        $this->enter( 'exec', array() );
        $results = array();
        foreach ( $queue as $c )
        {
            // phpredis answers an error reply inside a pipeline with false in its slot; a lost connection still throws
            try
            {
                $results[] = call_user_func_array( array( $this, $c[0] ), $c[1] );
            }
            catch ( RedisException $e )
            {
                if ( !preg_match( '/^(ERR|WRONGTYPE) /', $e->getMessage() ) )
                    throw $e;
                $this->lastError = $e->getMessage();
                $results[] = false;
            }
        }
        return $results;
    }

    // ---- internals -------------------------------------------------------------------------------------------

    /** Records a command and throws when a fault is set for it. */
    private function enter( $name, array $args )
    {
        $this->callCount++;
        $this->calls[] = array( $name, $args );
        $fault = null;
        $hit = false;
        if ( array_key_exists( $this->callCount, $this->failOnCall ) )
        {
            $hit = true;
            $fault = $this->failOnCall[$this->callCount];
        }
        elseif ( isset( $this->failOnCommand[$name] ) && $this->failOnCommand[$name][0] > 0 )
        {
            $hit = true;
            $fault = $this->failOnCommand[$name][1];
            if ( $this->failOnCommand[$name][0] !== PHP_INT_MAX )
                $this->failOnCommand[$name][0]--;
        }
        elseif ( $this->failAll !== null )
        {
            $hit = true;
            $fault = $this->failAll[0];
        }
        if ( $hit )
            throw $fault !== null ? $fault : new RedisException( 'Connection lost (injected by the test)' );
    }

    private function live( $key )
    {
        if ( !isset( $this->data[$key] ) )
            return false;
        $e = $this->data[$key]['expires'];
        if ( $e !== null && $e <= $this->now() )
        {
            unset( $this->data[$key] );
            return false;
        }
        return true;
    }

    /** The value of a live key of that type, null when missing; WRONGTYPE otherwise. */
    private function peek( $key, $type )
    {
        if ( !$this->live( $key ) )
            return null;
        if ( $this->data[$key]['type'] !== $type )
            throw new RedisException( 'WRONGTYPE Operation against a key holding the wrong kind of value' );
        return $this->data[$key]['value'];
    }

    private function open( $key, $type )
    {
        $v = $this->peek( $key, $type );
        return $v === null ? array() : $v;
    }

    /** Writes a collection; keeps the TTL of an existing key; an empty collection removes the key, as Redis does. */
    private function store( $key, $type, array $value )
    {
        if ( empty( $value ) )
        {
            unset( $this->data[$key] );
            return;
        }
        $expires = $this->live( $key ) ? $this->data[$key]['expires'] : null;
        $this->data[$key] = array( 'type' => $type, 'value' => $value, 'expires' => $expires );
    }

    private function remove( array $args )
    {
        $keys = array();
        foreach ( $args as $a )
            foreach ( (array) $a as $k )
                $keys[] = $k;
        $n = 0;
        foreach ( $keys as $key )
            if ( $this->live( $key ) )
            {
                unset( $this->data[$key] );
                $n++;
            }
        return $n;
    }

    private static function normalizeScript( $script )
    {
        return trim( preg_replace( '/\s+/', ' ', (string) $script ) );
    }

    private static function inRange( $score, $min, $max )
    {
        return self::aboveMin( $score, $min ) && self::belowMax( $score, $max );
    }

    private static function aboveMin( $score, $min )
    {
        $min = (string) $min;
        if ( $min === '-inf' )
            return true;
        if ( $min !== '' && $min[0] === '(' )
            return $score > (float) substr( $min, 1 );
        return $score >= (float) $min;
    }

    private static function belowMax( $score, $max )
    {
        $max = (string) $max;
        if ( $max === '+inf' || $max === 'inf' )
            return true;
        if ( $max !== '' && $max[0] === '(' )
            return $score < (float) substr( $max, 1 );
        return $score <= (float) $max;
    }

    private static function globToRegex( $glob )
    {
        $re = '';
        $n = strlen( $glob );
        for ( $i = 0; $i < $n; $i++ )
        {
            $c = $glob[$i];
            if ( $c === '\\' && $i + 1 < $n )
                $re .= preg_quote( $glob[++$i], '/' );
            elseif ( $c === '*' )
                $re .= '.*';
            elseif ( $c === '?' )
                $re .= '.';
            elseif ( $c === '[' && ( $end = strpos( $glob, ']', $i + 1 ) ) !== false )
            {
                $re .= '[' . str_replace( '\\', '\\\\', substr( $glob, $i + 1, $end - $i - 1 ) ) . ']';
                $i = $end;
            }
            else
                $re .= preg_quote( $c, '/' );
        }
        return '/^' . $re . '$/s';
    }
}

/** The object multi( PIPELINE ) returns: queues every call, runs them in order at exec(). */
class InMemoryRedisPipeline
{
    private $redis;
    private $queue = array();

    public function __construct( InMemoryRedis $redis )
    {
        $this->redis = $redis;
    }

    public function __call( $name, array $args )
    {
        $this->queue[] = array( $name, $args );
        return $this;
    }

    public function exec()
    {
        $queue = $this->queue;
        $this->queue = array();
        return $this->redis->runQueue( $queue );
    }

    /** What is queued and not yet run, as array( name, args ). */
    public function queued()
    {
        return $this->queue;
    }
}
