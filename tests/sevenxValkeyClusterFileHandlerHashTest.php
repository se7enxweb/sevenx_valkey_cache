<?php
/**
 * The hash of the cluster file handler's keys and of the expiry store (sevenxValkeyClusterFileHandler::fileHandlerHash()):
 * one per installation, the same for every siteaccess, document root and node. With InstallationHash=auto each
 * siteaccess with a site name of its own had a namespace of its own, so a publish in the administration raised the
 * expiry timestamps and cleared the cache-blocks of the administration only. DB-less and Valkey-less.
 *   phpunit tests/sevenxValkeyClusterFileHandlerHashTest.php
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

class sevenxValkeyClusterFileHandlerHashTest extends PHPUnit\Framework\TestCase
{
    public function testTheAutoHashIsOfTheDatabaseNameAndTheVarDirectoryOnly()
    {
        $hash = sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_site', 'var/site' );
        $this->assertSame( sevenxValkeyCacheBlock::installationHash( '', '', 'exp_site', '', 'var/site' ), $hash );
        $this->assertSame( $hash, sevenxValkeyClusterFileHandler::fileHandlerHash( '', '', 'exp_site', '/var/site/' ),
                           'empty settings are auto; slashes around the var directory do not count' );
    }

    public function testEverySiteaccessOfAnInstallationSharesTheHash()
    {
        // what differs between the siteaccesses, document roots and nodes of one installation is not an input
        $front = sevenxValkeyCacheBlock::installationHash( '127.0.0.1', '6432', 'exp_site', 'Site', '/var/www/a' );
        $admin = sevenxValkeyCacheBlock::installationHash( '10.0.0.2', '5433', 'exp_site', 'Site Admin', '/var/www/b' );
        $this->assertNotSame( $front, $admin, 'InstallationHash=auto differs per siteaccess' );
        $this->assertSame( sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_site', 'var/site' ),
                           sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_site', 'var/site' ) );
    }

    public function testInstallationsWithAnotherDatabaseOrVarDirectoryDiffer()
    {
        $site = sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_site', 'var/site' );
        $this->assertNotSame( $site, sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_other', 'var/site' ) );
        $this->assertNotSame( $site, sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'auto', 'exp_site', 'var/other' ) );
    }

    public function testAFixedHashWins()
    {
        $this->assertSame( 'pinned', sevenxValkeyClusterFileHandler::fileHandlerHash( 'pinned', 'fixed', 'exp_site', 'var/site' ) );
        $this->assertSame( 'fixed', sevenxValkeyClusterFileHandler::fileHandlerHash( 'auto', 'fixed', 'exp_site', 'var/site' ),
                           'a fixed InstallationHash is one per installation already' );
    }
}
