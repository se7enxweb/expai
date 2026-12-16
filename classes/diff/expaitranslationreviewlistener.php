<?php
/**
 * File containing the expAiTranslationReviewListener class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Settles the review row of a translation draft when a version is published: the draft itself, or the new version an
 * acceptance made from it (expAiTranslationReview::settleOnPublish()).
 *
 * Configured in settings/site.ini.append.php: [Event] Listeners[]=content/publish@expAiTranslationReviewListener::onPublish
 */
class expAiTranslationReviewListener
{
    /**
     * Never throws: a publish must not fail because of a review row.
     *
     * @param int $objectID
     * @param int $versionNumber
     * @return int the rows settled
     */
    public static function onPublish( $objectID, $versionNumber )
    {
        try
        {
            return expAiTranslationReview::settleOnPublish( $objectID, $versionNumber );
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            return 0;
        }
    }
}
