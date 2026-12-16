<?php
/**
 * sevenxValkeyCacheCheck::policyWarnings(): which eviction policies are warned about.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../classes/sevenxvalkeycachecheck.php';

class sevenxValkeyCacheCheckTest extends TestCase
{
    public function testEvictionPolicyWarnings()
    {
        $this->assertSame( array(), sevenxValkeyCacheCheck::policyWarnings( 'volatile-lru' ) );
        $this->assertSame( array(), sevenxValkeyCacheCheck::policyWarnings( 'volatile-ttl' ) );
        $this->assertStringContainsString( 'volatile-lru', sevenxValkeyCacheCheck::policyWarnings( 'allkeys-lru' )[0] );
        $this->assertStringContainsString( 'expiry timestamps', sevenxValkeyCacheCheck::policyWarnings( 'allkeys-random' )[0] );
        $this->assertCount( 1, sevenxValkeyCacheCheck::policyWarnings( 'noeviction' ) );
    }

    public function testNoConnectionFails()
    {
        $lines = array();
        $this->assertFalse( sevenxValkeyCacheCheck::run( null, function ( $s, $t ) use ( &$lines ) { $lines[] = "$s $t"; } ) );
        $this->assertStringStartsWith( 'FAIL', $lines[0] );
    }
}
