<?php
/**
 * File containing the expAiLayoutsProposals class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The proposals of the layout prompt panel, kept in the editor's session between "Create proposal" and "Apply as
 * draft": "Apply as draft" names a proposal by its id, and only the spec the panel showed (checked by the service in
 * its dry run, with the fingerprint of the layout it was made for) can be written, never a spec sent by the browser.
 * At most MAX proposals per session, each for at most TTL seconds.
 */
class expAiLayoutsProposals
{
    const SESSION_KEY = 'expai_layouts_proposals';
    const MAX = 5;
    const TTL = 3600;

    /** @var array|null proposals held in memory instead of the session (tests) */
    public static $memory = null;

    /** @return array id => proposal */
    protected static function all()
    {
        if ( self::$memory !== null )
            return self::$memory;
        $http = eZHTTPTool::instance();
        $list = $http->hasSessionVariable( self::SESSION_KEY ) ? $http->sessionVariable( self::SESSION_KEY ) : array();
        return is_array( $list ) ? $list : array();
    }

    protected static function save( array $list )
    {
        if ( self::$memory !== null )
        {
            self::$memory = $list;
            return;
        }
        eZHTTPTool::instance()->setSessionVariable( self::SESSION_KEY, $list );
    }

    /**
     * Keeps a proposal.
     * @param array $proposal layout (identifier), spec, fingerprint, user_id, usage_ids
     * @return string its id
     */
    public static function put( array $proposal, $now = null )
    {
        $now = $now === null ? time() : (int) $now;
        $list = self::prune( self::all(), $now );
        $id = bin2hex( random_bytes( 12 ) );
        $list[$id] = $proposal + array( 'created' => $now, 'applied' => null );
        if ( count( $list ) > self::MAX )
            $list = array_slice( $list, -self::MAX, null, true );
        self::save( $list );
        return $id;
    }

    /** @return array|null the proposal of the id, when it is the user's and not too old */
    public static function get( $id, $userID, $now = null )
    {
        $now = $now === null ? time() : (int) $now;
        if ( !is_string( $id ) || !preg_match( '/^[0-9a-f]{24}$/', $id ) )
            return null;
        $list = self::prune( self::all(), $now );
        if ( !isset( $list[$id] ) || (int) $list[$id]['user_id'] !== (int) $userID )
            return null;
        return $list[$id];
    }

    /** Notes that a proposal was applied (the answer of the service), so a second click answers the same */
    public static function markApplied( $id, array $result )
    {
        $list = self::all();
        if ( isset( $list[$id] ) )
        {
            $list[$id]['applied'] = $result;
            self::save( $list );
        }
    }

    /** @return array the proposals younger than TTL */
    protected static function prune( array $list, $now )
    {
        foreach ( $list as $id => $proposal )
            if ( !is_array( $proposal ) || !isset( $proposal['created'] ) || (int) $proposal['created'] < $now - self::TTL )
                unset( $list[$id] );
        return $list;
    }
}
