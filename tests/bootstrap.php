<?php
/**
 * Bootstrap of the extension's own tests (no kernel, no Valkey server).
 *
 * The in-memory connection fake throws RedisException; where the redis extension is not loaded the class is
 * declared here. The fake itself never needs the extension. The Redis class is NOT declared: tests that check for it
 * (class_exists( 'Redis' )) must keep seeing the truth.
 */

if ( !class_exists( 'RedisException' ) )
{
    class RedisException extends Exception
    {
    }
}

require_once __DIR__ . '/Fake/InMemoryRedis.php';
