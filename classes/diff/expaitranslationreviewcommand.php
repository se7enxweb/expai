<?php
/**
 * File containing the expAiTranslationReviewCommand class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * What bin/php/translation-sync.php does for --accept and --reject: the whole draft of a translation is published or
 * rejected, as the user of --login. There is no block-wise decision on the command line.
 */
class expAiTranslationReviewCommand
{
    const ACCEPT = 'accept';
    const REJECT = 'reject';

    /** options of the script that choose another action, or that only belong to another action */
    protected static $others = array( 'approve', 'skip', 'status', 'diff', 'dry-run', 'mode', 'provider' );

    /**
     * @param array $options the options of the script (name => value or false)
     * @return string the action (accept, reject) or '' when neither --accept nor --reject is given
     */
    public static function action( array $options )
    {
        if ( !empty( $options['accept'] ) )
            return self::ACCEPT;
        return !empty( $options['reject'] ) ? self::REJECT : '';
    }

    /**
     * @param array $options the options of the script
     * @param bool $registered whether --login named a registered user
     * @return string what is wrong with the combination, '' when it is fine (or no review option is given at all)
     */
    public static function problem( array $options, $registered )
    {
        $reason = isset( $options['reason'] ) ? trim( (string) $options['reason'] ) : '';
        if ( !empty( $options['accept'] ) && !empty( $options['reject'] ) )
            return '--accept and --reject exclude each other';
        $action = self::action( $options );
        if ( $action === '' )
            return $reason !== '' ? '--reason belongs to --reject' : '';
        foreach ( self::$others as $name )
            if ( !empty( $options[$name] ) )
                return '--' . $action . ' cannot be combined with --' . $name;
        if ( $action === self::ACCEPT && $reason !== '' )
            return '--reason belongs to --reject';
        if ( empty( $options['languages'] ) )
            return '--languages is required with --' . $action;
        if ( !$registered )
            return '--login is required with --' . $action;
        return '';
    }

    /**
     * Accepts or rejects the draft the sync state names, for each language.
     *
     * @param string $action ACCEPT or REJECT
     * @param array $states language code => row of expAiTranslationSync::status()['languages']
     * @param string[] $languages
     * @return array language code => array( ok, reason ('' or the reason of the refusal), text, state, result_version )
     */
    public static function decide( eZContentObject $object, $action, eZUser $user, array $languages, array $states, $reason = '' )
    {
        $report = array();
        $reason = (string) $reason;
        $missing = !expAiTranslationReview::tableExists();
        foreach ( $languages as $language )
        {
            $version = isset( $states[$language]['draft_version'] ) ? (int) $states[$language]['draft_version'] : 0;
            if ( $missing )
            {
                $report[$language] = self::line( array( 'ok' => false, 'reason' => 'no_table', 'state' => '', 'result_version' => 0 ) );
                continue;
            }
            $row = $version > 0 ? expAiTranslationReview::fetchByVersion( (int) $object->attribute( 'id' ), $version, $language ) : null;
            if ( !$row instanceof expAiTranslationReview )
            {
                $report[$language] = self::line( array( 'ok' => false, 'reason' => 'not_found', 'state' => '', 'result_version' => 0 ) );
                continue;
            }
            $outcome = $action === self::ACCEPT ? expAiTranslationReviewAccept::accept( $row, $user )
                                                : expAiTranslationReviewAccept::reject( $row, $user, $reason );
            $report[$language] = self::line( $outcome );
        }
        return $report;
    }

    /** @return array the line of a language from an outcome of expAiTranslationReviewAccept */
    protected static function line( array $outcome )
    {
        $reason = (string) $outcome['reason'];
        return array( 'ok' => !empty( $outcome['ok'] ), 'reason' => $reason,
                      'text' => $reason === '' ? '' : trim( expAiTranslationSyncServerFunctions::refusalText( $reason ) ),
                      'state' => isset( $outcome['state'] ) ? (string) $outcome['state'] : '',
                      'status' => isset( $outcome['status'] ) ? (string) $outcome['status'] : '',
                      'result_version' => isset( $outcome['result_version'] ) ? (int) $outcome['result_version'] : 0 );
    }

    /** @return int the number of languages that were refused */
    public static function refused( array $report )
    {
        $count = 0;
        foreach ( $report as $row )
            if ( empty( $row['ok'] ) )
                ++$count;
        return $count;
    }
}
