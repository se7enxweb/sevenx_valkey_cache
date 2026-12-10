<?php
//
// Sevenx Valkey Cache extension for Exponential / eZ Publish Legacy
// Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. (https://se7enx.com)
//
// This program is free software; you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation; either version 2 of the License, or
// (at your option) any later version.
//

/**
 * Reads valkeycache.ini.append.php straight from disk, without eZINI: the INI cache runs before eZINI exists, and
 * the clear script must work while the extension is disabled. The extension's own file is read first, then the
 * global settings override below the installation root; later wins. Siteaccess settings are not read here.
 */
class sevenxValkeyCacheSettingsFile
{
    const EXTENSION_FILE = 'extension/sevenx_valkey_cache/settings/valkeycache.ini.append.php';
    const OVERRIDE_FILE = 'settings/override/valkeycache.ini.append.php';

    /**
     * Defaults overlaid with the extension's file and then the global override. Only keys present in $defaults are
     * taken over.
     *
     * @param array $defaults
     * @param string $root the installation root
     * @return array
     */
    public static function read( array $defaults, $root )
    {
        $root = rtrim( (string) $root, '/' );
        foreach ( array( self::EXTENSION_FILE, self::OVERRIDE_FILE ) as $relative )
        {
            foreach ( self::parseFile( $root . '/' . $relative ) as $key => $value )
            {
                if ( array_key_exists( $key, $defaults ) )
                    $defaults[$key] = $value;
            }
        }

        return $defaults;
    }

    /**
     * Parse one .ini.append.php file into a flat key => value array (section headers are dropped). A missing, unreadable or malformed file gives
     * an empty array.
     *
     * @param string $file
     * @return array
     */
    public static function parseFile( $file )
    {
        $content = is_file( $file ) ? @file_get_contents( $file ) : false;
        if ( $content === false )
            return array();

        // Strip the PHP wrapper used by .ini.append.php files.
        $content = preg_replace( '@^\s*<\?php\s*/\*\s*#\?ini[^\n]*\n@', '', $content );
        $content = preg_replace( '@\s*\*/\s*\?>\s*$@', '', $content );

        // PHP 8's parse_ini_string does not accept # as a comment character, these files commonly use it.
        $clean = array();
        foreach ( explode( "\n", $content ) as $line )
        {
            $line = preg_replace( '/^\s*#.*$/', '', $line );
            if ( trim( $line ) !== '' )
                $clean[] = $line;
        }

        $parsed = @parse_ini_string( implode( "\n", $clean ), false, INI_SCANNER_RAW );

        return is_array( $parsed ) ? $parsed : array();
    }
}
