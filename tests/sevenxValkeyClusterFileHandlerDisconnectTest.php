<?php
/**
 * sevenxValkeyClusterFileHandler::disconnect(): closes the connection before a process forks, so that each process
 * opens its own. DB-less and Valkey-less.
 *   phpunit tests/sevenxValkeyClusterFileHandlerDisconnectTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheBlock' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycacheblock.php';
if ( !class_exists( 'eZFSFileHandler' ) )
{
    // the kernel's file handler is not loaded without an installation; the hash needs none of it
    class eZFSFileHandler
    {
    }
}
if ( !class_exists( 'sevenxValkeyClusterFileHandler' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeyclusterfilehandler.php';

class sevenxValkeyClusterFileHandlerDisconnectTest extends PHPUnit\Framework\TestCase
{
    protected function tearDown(): void
    {
        sevenxValkeyClusterFileHandler::resetState();
    }

    /** @return ReflectionProperty where the handler keeps its connection */
    private function kept()
    {
        $property = new ReflectionProperty( 'sevenxValkeyClusterFileHandler', 'redis' );
        if ( PHP_VERSION_ID < 80100 )
            $property->setAccessible( true );
        return $property;
    }

    public function testTheConnectionIsClosedAndForgotten()
    {
        $connection = new class { public $closed = 0; public function close() { $this->closed++; } };
        $this->kept()->setValue( null, $connection );
        $handler = ( new ReflectionClass( 'sevenxValkeyClusterFileHandler' ) )->newInstanceWithoutConstructor();
        $handler->disconnect();
        $this->assertSame( 1, $connection->closed );
        $this->assertNull( $this->kept()->getValue() );
        $handler->disconnect();
        $this->assertSame( 1, $connection->closed, 'nothing left to close' );
    }

    public function testAConnectionTheServerHasClosedIsForgottenToo()
    {
        $this->kept()->setValue( null, new class { public function close() { throw new RedisException( 'gone' ); } } );
        ( new ReflectionClass( 'sevenxValkeyClusterFileHandler' ) )->newInstanceWithoutConstructor()->disconnect();
        $this->assertNull( $this->kept()->getValue() );
    }
}
