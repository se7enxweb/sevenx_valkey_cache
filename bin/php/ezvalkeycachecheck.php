#!/usr/bin/env php
<?php
/**
 * Checks the connection to Valkey with the settings of valkey.ini [ValkeySettings] (sevenx_valkey 1.0.7): writes,
 * reads and deletes a test entry and reports the server's version, mode, memory and eviction policy; warns about a
 * policy that can evict keys without a lifetime. Exit code 0 when every check passed, 1 otherwise.
 *
 *   php extension/sevenx_valkey_cache/bin/php/ezvalkeycachecheck.php [--siteaccess=<siteaccess>]
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

require_once 'autoload.php';

$cli = eZCLI::instance();
$script = eZScript::instance( array(
    'description' => "Checks the Valkey connection of the cache store\nWrites, reads and deletes a test entry; reports version, mode, memory and eviction policy.\n",
    'use-session' => false,
    'use-modules' => false,
    'use-extensions' => true,
) );
$script->startup();
$script->getOptions( '', '', array() );
$script->initialize();

require_once __DIR__ . '/../../classes/sevenxvalkeycachecheck.php';
if ( !class_exists( 'sevenxValkeyConnection' ) )
{
    $cli->error( 'FAIL sevenx_valkey 1.0.7 or later (sevenxValkeyConnection) is not installed or not active.' );
    $script->shutdown( 1 );
}
$settings = sevenxValkeyConnection::settings();
$cli->output( 'Siteaccess: ' . ( $script->usedSiteAccess() ?: '(default)' ) . ', server ' . sevenxValkeyConnection::address( $settings ) );
$ok = sevenxValkeyCacheCheck::run( sevenxValkeyConnection::open( 'write' ), function ( $status, $text ) use ( $cli ) {
    if ( $status === 'FAIL' )
        $cli->error( "FAIL $text" );
    elseif ( $status === 'WARN' )
        $cli->warning( "WARN $text" );
    else
        $cli->output( "$status $text" );
} );
$cli->output( $ok ? 'PASS every check passed' : 'FAIL a check failed' );
$script->shutdown( $ok ? 0 : 1 );
