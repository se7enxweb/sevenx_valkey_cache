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

/*!
  \class sevenxValkeyCacheHandler sevenxvalkeycachehandler.php
  \brief Static cache handler that purges Redis/Valkey cached content on node changes.

  Registered as ContentSettings.StaticCacheHandler, this class is invoked by
  eZContentCacheManager whenever content changes. It purges view cache and
  cache block entries stored in Redis/Valkey using the reverse node and subtree
  indexes maintained by sevenxValkeyCacheBlock.
*/

class sevenxValkeyCacheHandler implements ezpStaticCache
{
    /**
     * Purges Redis/Valkey cache entries related to the supplied node list.
     *
     * @param array $nodeList List of node ids that changed.
     */
    public function generateNodeListCache( $nodeList )
    {
        if ( empty( $nodeList ) || !is_array( $nodeList ) )
        {
            return;
        }

        $nodeIDs = array();
        foreach ( $nodeList as $nodeID )
        {
            $nodeID = (int) $nodeID;
            if ( $nodeID > 0 )
            {
                $nodeIDs[$nodeID] = $nodeID;
            }
        }
        if ( !$nodeIDs )
        {
            return;
        }

        // No isEnabled() check here: a purge that cannot run (cache off, server down) logs what it did not purge,
        // and only these calls know the affected nodes.
        $cache = $this->cache();

        // Purge by every node on the path from the root to each changed node, for every location of the object.
        // This covers cache blocks that use subtree_expiry on any ancestor. The root node is skipped, like
        // eZSubtreeCache::cleanup() does. A node without a row (already deleted) is still purged as itself.
        $subTreeIDs = $nodeIDs;
        foreach ( $this->fetchPathStrings( array_values( $nodeIDs ) ) as $pathString )
        {
            foreach ( explode( '/', trim( (string) $pathString, '/' ) ) as $id )
            {
                $id = (int) $id;
                if ( $id > 0 )
                {
                    $subTreeIDs[$id] = $id;
                }
            }
        }
        unset( $subTreeIDs[1] );

        // Every subtree index and every node index (the exact nodes that changed: view caches and cache blocks that
        // use node_expiry) in one batched purge: a round trip per index made a forum post's publish exceed 120 s.
        if ( method_exists( $cache, 'purgeIndexList' ) )
        {
            $cache->purgeIndexList( array_values( $subTreeIDs ), array_values( $nodeIDs ) );
            return;
        }
        foreach ( $subTreeIDs as $id )
        {
            $cache->purgeBySubTree( $id );
        }
        foreach ( $nodeIDs as $nodeID )
        {
            $cache->purgeByNode( $nodeID );
        }
    }

    /**
     * The cache store; a seam so that tests can supply one.
     *
     * @return sevenxValkeyCacheBlock
     */
    protected function cache()
    {
        return sevenxValkeyCacheBlock::instance();
    }

    /**
     * Looks up the path strings of nodes, in one query.
     *
     * @param int[] $nodeIDs Positive node ids.
     * @return array Path string (such as "/1/2/60/") by node id; nodes without a row are missing.
     */
    protected function fetchPathStrings( array $nodeIDs )
    {
        $rows = eZDB::instance()->arrayQuery(
            'SELECT node_id, path_string FROM ezcontentobject_tree WHERE node_id IN ( ' . implode( ', ', array_map( 'intval', $nodeIDs ) ) . ' )'
        );
        $paths = array();
        foreach ( $rows as $row )
        {
            $paths[(int) $row['node_id']] = $row['path_string'];
        }
        return $paths;
    }

    public function generateAlwaysUpdatedCache( $quiet = false, $cli = false, $delay = true )
    {
    }

    public function generateCache( $force = false, $quiet = false, $cli = false, $delay = true )
    {
    }

    public function cacheURL( $url, $nodeID = false, $skipExisting = false, $delay = true )
    {
        return true;
    }

    /**
     * No page is stored by URL here (entries are purged by node and subtree in generateNodeListCache()), so the
     * kernel need not work out the URL alias of every node it clears for cacheURL() (eZContentCacheManager).
     *
     * @return bool
     */
    public function needsCacheURLs()
    {
        return false;
    }

    public function removeURL( $url )
    {
        return true;
    }

    public static function executeActions()
    {
    }
}
