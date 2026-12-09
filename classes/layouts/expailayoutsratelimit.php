<?php
/**
 * File containing the expAiLayoutsRateLimit class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The rate limit of the layout prompt panel, per user: at most [LayoutSettings] RateLimitRequests model requests of
 * the panel (usage log rows with the action layouts:generate) in the last RateLimitWindow seconds. A proposal with a
 * repair counts two. 0 switches the limit off. It comes on top of the token and cost limits of [Limits], which apply
 * to the panel's requests as to every other request.
 */
class expAiLayoutsRateLimit
{
    /** @var callable|null function( int $userID, string $action, int $since ): int (tests; default the usage log) */
    public static $counter = null;

    /** @return array requests, window (seconds) */
    public static function settings( expAiConfig $config )
    {
        return array( 'requests' => $config->int( 'LayoutSettings', 'RateLimitRequests', 20, 0, 100000 ),
                      'window' => $config->int( 'LayoutSettings', 'RateLimitWindow', 600, 10, 86400 ) );
    }

    /** @return int the panel's requests of the user since $since */
    public static function count( $userID, $since )
    {
        if ( self::$counter !== null )
            return (int) call_user_func( self::$counter, (int) $userID, expAiLayoutsGenerator::ACTION, (int) $since );
        return (int) eZPersistentObject::count( expAiUsageLog::definition(), array(
            'user_id' => (int) $userID, 'action' => expAiLayoutsGenerator::ACTION, 'created' => array( '>=', (int) $since ) ) );
    }

    /**
     * Refuses a request of a user who reached the limit.
     * @param int|null $now
     * @throws expAiException
     */
    public static function check( expAiConfig $config, $userID, $now = null )
    {
        $settings = self::settings( $config );
        if ( $settings['requests'] <= 0 )
            return;
        $now = $now === null ? time() : (int) $now;
        $used = self::count( $userID, $now - $settings['window'] );
        if ( $used >= $settings['requests'] )
            throw new expAiException( 'You have asked for many layout proposals in a short time. Please wait %minutes minutes and try again.',
                                      'rate limit ' . $used . '/' . $settings['requests'] . ' in ' . $settings['window'] . 's', 429,
                                      array( '%minutes' => max( 1, (int) ceil( $settings['window'] / 60 ) ) ) );
    }
}
