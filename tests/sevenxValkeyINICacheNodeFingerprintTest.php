<?php
/**
 * 1.0.2.8: the compiled INI arrays are keyed by the content of their settings files on each node, so the nodes of a
 * cluster share an INI whose files are the same on all of them and keep their own of an INI they set differently
 * (se7enx.com, 2026-11-30: web read cluster's katalyst.ini Transport=local and Katalyst tried to SSH to itself).
 * DB-less and Valkey-less: only the static parts, on folders made for the test.
 *   phpunit tests/sevenxValkeyINICacheNodeFingerprintTest.php
 *
 * @license http://www.gnu.org/licenses/gpl-2.0.txt GNU General Public License v2 (or any later version)
 */

if ( !class_exists( 'sevenxValkeyINICache' ) )
    require_once __DIR__ . '/../classes/sevenxvalkeyinicache.php';

class sevenxValkeyINICacheNodeFingerprintTest extends PHPUnit\Framework\TestCase
{
    private $roots = array();

    protected function tearDown(): void
    {
        foreach ( $this->roots as $root )
            $this->removeTree( $root );
    }

    public function testTheININameOfACompiledCacheFile()
    {
        $this->assertSame( 'katalyst', sevenxValkeyINICache::iniNameOfCacheFile( '/x/var/cache/ini/katalyst-' . md5( 'a' ) . '.php' ) );
        $this->assertSame( 'site', sevenxValkeyINICache::iniNameOfCacheFile( 'site-' . md5( 'b' ) . '.php' ) );
    }

    public function testNodesShareTheINIsTheySetAlikeAndKeepTheirOwnOfTheOthers()
    {
        $cluster = $this->install( array( 'settings/override/katalyst.ini.append.php' => "Transport=local\n" ) );
        $web = $this->install( array( 'settings/override/katalyst.ini.append.php' => "Transport=ssh\nSshTarget=root@cluster\n" ) );
        $a = sevenxValkeyINICache::computeSettingsFingerprints( $cluster );
        $b = sevenxValkeyINICache::computeSettingsFingerprints( $web );
        $this->assertNotSame( $a['katalyst'], $b['katalyst'], 'a per-node value: each node its own compiled array' );
        $this->assertSame( $a['site'], $b['site'], 'the same files on both nodes: one shared array' );
        $this->assertSame( $a['design'], $b['design'] );
    }

    public function testBackupsDoNotCountAndAFolderLinkIsReadOnce()
    {
        $root = $this->install( array() );
        $before = sevenxValkeyINICache::computeSettingsFingerprints( $root );
        file_put_contents( "$root/settings/override/site.ini.append.php.bak-20261130", "anything\n" );
        mkdir( "$root/settings/siteaccess" );
        symlink( "$root/settings", "$root/settings/siteaccess/loop" ); // a link back up must not loop
        $after = sevenxValkeyINICache::computeSettingsFingerprints( $root );
        $this->assertSame( $before['site'], $after['site'] );
    }

    public function testTheDatabaseOfTheGlobalOverrideIsReadWithoutEZINI()
    {
        $root = $this->install( array( 'settings/override/site.ini.append.php' => "<?php /* #?ini charset=\"utf-8\"?\n"
            . "[SiteSettings]\nSiteName=Test\n# Server=commented\n[DatabaseSettings]\nServer=db-prod\nPort=3306\nDatabase=exp\n"
            . "[Other]\nServer=not-this\n*/ ?>\n" ) );
        $this->assertSame( 'db-prod|3306|exp', sevenxValkeyINICache::databaseOfSettings( $root ) );
        $this->assertSame( '||', sevenxValkeyINICache::databaseOfSettings( $root . '/missing' ), 'no override: empty fields' );
    }

    public function testTheINIHashTakesTheDatabaseAndStaysOneForEveryHostWhenShared()
    {
        $m = new ReflectionMethod( 'sevenxValkeyINICache', 'computeInstallationHash' );
        if ( PHP_VERSION_ID < 80100 ) $m->setAccessible( true );
        $c = ( new ReflectionClass( 'sevenxValkeyINICache' ) )->newInstanceWithoutConstructor();
        $_SERVER['HTTP_HOST'] = 'www.example.com';
        $production = $m->invoke( $c, true, 'db-prod|3306|exp' );
        $perHost = $m->invoke( $c, false, 'db-prod|3306|exp' );
        $this->assertNotSame( $production, $m->invoke( $c, true, 'db-staging|3306|exp' ), 'staging and production on one Valkey: apart' );
        $this->assertNotSame( $perHost, $m->invoke( $c, false, 'db-staging|3306|exp' ) );
        $_SERVER['HTTP_HOST'] = 'admin.example.com';
        $this->assertSame( $production, $m->invoke( $c, true, 'db-prod|3306|exp' ), 'shared across hosts as before' );
        $this->assertNotSame( $perHost, $m->invoke( $c, false, 'db-prod|3306|exp' ), 'per host as before' );
        unset( $_SERVER['HTTP_HOST'] );
    }

    /** A made-up installation: site.ini, design.ini and katalyst.ini, plus $files (relative path => content). */
    private function install( array $files )
    {
        $root = sys_get_temp_dir() . '/svc-inifp-' . bin2hex( random_bytes( 6 ) );
        $this->roots[] = $root;
        $files += array(
            'settings/site.ini' => "[SiteSettings]\nSiteName=Test\n",
            'settings/override/site.ini.append.php' => "<?php /* #?ini charset=\"utf-8\"?\n[DatabaseSettings]\nDatabase=exp\n*/ ?>\n",
            'extension/demo/settings/design.ini.append.php' => "[ExtensionSettings]\nDesignExtensions[]=demo\n",
            'settings/override/katalyst.ini.append.php' => "Transport=local\n",
        );
        foreach ( $files as $path => $content )
        {
            @mkdir( dirname( "$root/$path" ), 0700, true );
            file_put_contents( "$root/$path", $content );
        }
        return $root;
    }

    private function removeTree( $dir )
    {
        if ( is_link( $dir ) || is_file( $dir ) )
            return unlink( $dir );
        if ( !is_dir( $dir ) )
            return;
        foreach ( scandir( $dir ) as $e )
            if ( $e !== '.' && $e !== '..' )
                $this->removeTree( "$dir/$e" );
        rmdir( $dir );
    }
}
