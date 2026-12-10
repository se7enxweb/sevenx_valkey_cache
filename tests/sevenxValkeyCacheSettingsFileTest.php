<?php
/**
 * The settings of the INI cache and of the clear script: the extension's valkeycache.ini.append.php, then the global
 * settings override below the installation root; later wins. Kernel-less, on a temporary root.
 *   phpunit tests/sevenxValkeyCacheSettingsFileTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyCacheSettingsFile' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeycachesettingsfile.php';

class sevenxValkeyCacheSettingsFileTest extends PHPUnit\Framework\TestCase
{
    private $root;

    private $defaults = array(
        'Host'      => '127.0.0.1',
        'Port'      => 6379,
        'Database'  => 0,
        'KeyPrefix' => 'sevenx_valkey_cache:',
    );

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/svc-settings-' . bin2hex( random_bytes( 6 ) );
        mkdir( $this->root . '/extension/sevenx_valkey_cache/settings', 0777, true );
        mkdir( $this->root . '/settings/override', 0777, true );
    }

    protected function tearDown(): void
    {
        foreach ( array(
            '/extension/sevenx_valkey_cache/settings/valkeycache.ini.append.php',
            '/settings/override/valkeycache.ini.append.php' ) as $file )
        {
            @unlink( $this->root . $file );
        }
        foreach ( array( '/extension/sevenx_valkey_cache/settings', '/extension/sevenx_valkey_cache', '/extension',
                         '/settings/override', '/settings', '' ) as $dir )
        {
            @rmdir( $this->root . $dir );
        }
    }

    private function write( $relative, $body )
    {
        file_put_contents( $this->root . '/' . $relative, "<?php /* #?ini charset=\"utf-8\"?\n\n" . $body . "\n*/ ?>\n" );
    }

    private function extensionFile( $body )
    {
        $this->write( sevenxValkeyCacheSettingsFile::EXTENSION_FILE, $body );
    }

    private function overrideFile( $body )
    {
        $this->write( sevenxValkeyCacheSettingsFile::OVERRIDE_FILE, $body );
    }

    public function testOverrideWinsOverTheExtensionFile()
    {
        $this->extensionFile( "[ValkeySettings]\nHost=127.0.0.1\nPort=6379\nKeyPrefix=ext:" );
        $this->overrideFile( "[ValkeySettings]\nHost=valkey.example.test\nPort=6380" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertSame( 'valkey.example.test', $settings['Host'] );
        $this->assertSame( '6380', $settings['Port'] );
        $this->assertSame( 'ext:', $settings['KeyPrefix'], 'a key the override leaves out keeps the extension value' );
    }

    public function testHostSetOnlyInTheOverride()
    {
        $this->extensionFile( "[ValkeySettings]\nPort=6379" );
        $this->overrideFile( "[ValkeySettings]\nHost=override.example.test" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertSame( 'override.example.test', $settings['Host'] );
    }

    public function testMissingOverrideFileIsFine()
    {
        $this->extensionFile( "[ValkeySettings]\nHost=ext.example.test" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertSame( 'ext.example.test', $settings['Host'] );
    }

    public function testNoFilesGivesTheDefaults()
    {
        $this->assertSame( $this->defaults, sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root ) );
    }

    public function testMalformedOverrideFallsBackToTheExtensionFile()
    {
        $this->extensionFile( "[ValkeySettings]\nHost=ext.example.test" );
        $this->overrideFile( "[ValkeySettings\nHost=\"broken" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertSame( 'ext.example.test', $settings['Host'] );
    }

    public function testHashCommentsAndThePHPWrapperAreHandled()
    {
        $this->overrideFile( "# a comment\n[ValkeySettings]\n  # indented comment\nHost=hash.example.test\n\n# Port=1" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertSame( 'hash.example.test', $settings['Host'] );
        $this->assertSame( 6379, $settings['Port'], 'a commented-out key is not read' );
    }

    public function testOnlyKnownKeysAreAccepted()
    {
        $this->overrideFile( "[ValkeySettings]\nHost=known.example.test\nSomethingElse=1" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root );

        $this->assertArrayNotHasKey( 'SomethingElse', $settings );
        $this->assertSame( array_keys( $this->defaults ), array_keys( $settings ) );
    }

    public function testTrailingSlashOnTheRootIsFine()
    {
        $this->overrideFile( "[ValkeySettings]\nHost=slash.example.test" );

        $settings = sevenxValkeyCacheSettingsFile::read( $this->defaults, $this->root . '/' );

        $this->assertSame( 'slash.example.test', $settings['Host'] );
    }

    public function testParseFileOfAMissingFileIsEmpty()
    {
        $this->assertSame( array(), sevenxValkeyCacheSettingsFile::parseFile( $this->root . '/nope.ini.append.php' ) );
    }
}
