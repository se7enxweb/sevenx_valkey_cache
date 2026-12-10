<?php
/**
 * The connect and read timeouts of the server connections (valkeycache.ini ConnectTimeout / ReadTimeout).
 * DB-less and Valkey-less: a recording stand-in receives what the connection step passes on.
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';

class sevenxValkeyCacheTimeoutTest extends PHPUnit\Framework\TestCase
{
    public function testConnectReceivesTheConnectTimeout()
    {
        $r = new InMemoryRedis();
        sevenxValkeyCacheBlock::connectTo( $r, 'cache.example.com', 6380, false, 1.5, 2.5 );
        $this->assertSame( array( array( 'connect', array( 'cache.example.com', 6380, 1.5 ) ) ), $r->callsTo( 'connect' ) );
        $this->assertSame( array(), $r->callsTo( 'pconnect' ) );
    }

    public function testPersistentConnectReceivesTheConnectTimeout()
    {
        $r = new InMemoryRedis();
        sevenxValkeyCacheBlock::connectTo( $r, 'cache.example.com', 6380, true, 1.5, 2.5 );
        $this->assertSame( array( array( 'pconnect', array( 'cache.example.com', 6380, 1.5 ) ) ), $r->callsTo( 'pconnect' ) );
        $this->assertSame( array(), $r->callsTo( 'connect' ) );
    }

    public function testReadTimeoutIsSetAsOption()
    {
        $r = new InMemoryRedis();
        sevenxValkeyCacheBlock::connectTo( $r, 'h', 1, false, 1.0, 2.5 );
        $this->assertSame( array( array( 'setoption', array( InMemoryRedis::OPT_READ_TIMEOUT, 2.5 ) ) ), $r->callsTo( 'setOption' ) );
    }

    public function testAnUnreachableServerThrowsFromTheConnectionStep()
    {
        $r = new InMemoryRedis();
        $r->failOnCommand( 'connect', 1, new RedisException( 'timed out' ) );
        $this->expectException( RedisException::class );
        sevenxValkeyCacheBlock::connectTo( $r, 'h', 1, false, 1.0, 2.0 );
    }

    /** @dataProvider settings (PHPUnit 9; PHPUnit 10 and later read the attribute) */
    #[PHPUnit\Framework\Attributes\DataProvider( "settings" )]
    public function testTimeoutSetting( $value, $expected )
    {
        $this->assertSame( $expected, sevenxValkeyCacheBlock::timeoutSetting( $value, 1.0 ) );
    }

    public static function settings()
    {
        return array(
            'float text' => array( '0.25', 0.25 ),
            'integer text' => array( '3', 3.0 ),
            'number' => array( 2, 2.0 ),
            'zero' => array( '0', 1.0 ),
            'negative' => array( '-1', 1.0 ),
            'empty' => array( '', 1.0 ),
            'text' => array( 'fast', 1.0 ),
            'array' => array( array( '4' ), 4.0 ),
        );
    }
}
