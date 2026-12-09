<?php
/**
 * sevenxValkeyCacheTemplateFunction: the default lifetime and the global expiry, shared by the compiled and the
 * runtime path of {valkey-block}. No kernel needed.
 *   phpunit tests/sevenxValkeyCacheTemplateFunctionTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'eZExpiryHandler', false ) )
{
    /** Stand-in for the kernel's handler: timestamps are set by the test */
    class eZExpiryHandler
    {
        public static $timestamps = array();

        public static function getTimestamp( $name, $default = false )
        {
            return isset( self::$timestamps[$name] ) ? self::$timestamps[$name] : $default;
        }
    }
}
if ( !class_exists( 'sevenxValkeyCacheTemplateFunction', false ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycachetemplatefunction.php';

class sevenxValkeyCacheTemplateFunctionTest extends PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        eZExpiryHandler::$timestamps = array();
    }

    public function testExpiryOrNullKeepsPositiveSeconds()
    {
        $this->assertSame( 120, sevenxValkeyCacheTemplateFunction::expiryOrNull( 120 ) );
        $this->assertSame( 120, sevenxValkeyCacheTemplateFunction::expiryOrNull( '120' ) );
    }

    public function testExpiryOrNullFallsBackToTheCacheDefault()
    {
        foreach ( array( 0, -5, '', null, false, 'abc' ) as $value )
            $this->assertNull( sevenxValkeyCacheTemplateFunction::expiryOrNull( $value ), var_export( $value, true ) );
    }

    public function testNoDefaultOfItsOwn()
    {
        $this->assertFalse( defined( 'sevenxValkeyCacheTemplateFunction::DEFAULT_TTL' ) );
    }

    public function testGlobalExpiryIsNullUntilSomethingExpired()
    {
        $this->assertNull( sevenxValkeyCacheTemplateFunction::globalExpiry() );
    }

    public function testGlobalExpiryIsTheLatestOfBothHandlers()
    {
        eZExpiryHandler::$timestamps = array( 'template-block-cache' => 100, 'global-template-block-cache' => 250 );
        $this->assertSame( 250, sevenxValkeyCacheTemplateFunction::globalExpiry() );
        eZExpiryHandler::$timestamps = array( 'template-block-cache' => 300 );
        $this->assertSame( 300, sevenxValkeyCacheTemplateFunction::globalExpiry() );
    }

    public function testNonPositiveTimestampIsNoExpiry()
    {
        eZExpiryHandler::$timestamps = array( 'template-block-cache' => 0 );
        $this->assertNull( sevenxValkeyCacheTemplateFunction::globalExpiry() );
    }
}
