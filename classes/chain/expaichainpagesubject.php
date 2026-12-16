<?php
/**
 * File containing the expAiChainPageSubject class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The subject of a chain of a page plan (expAiChain subject "page_plan"): the objects the accepted plan created (the
 * page, its containers and entries, published hidden) and the layout draft written for them. It is kept in the run's
 * data under "subject":
 *
 *   thread_id   the Vector thread the plan was accepted in (0: none), told when the run waits for an editor
 *   layout_id   the layout draft
 *   preview     the layout preview of the draft in the main language (explayouts/layout_preview/<id>/<status>)
 *   languages   the languages the plan names besides the main one (empty: those of the step)
 *   drafts      list of object_id, node_id, version, path, ref, language: the objects the review and SEO steps go through
 */
class expAiChainPageSubject
{
    /** The datatypes whose text a review reads. */
    const TEXT_DATATYPES = array( 'ezstring', 'eztext', 'ezxmltext', 'ezkeyword' );

    /**
     * @param array $page an entry of the "pages" of expAiChangeApplier::apply(): state, page, objects
     * @param array $layout an entry of its "layouts": layout_id, preview
     * @return array the subject of a run
     * @throws expAiException when the page is not completely written or has no layout
     */
    public static function fromResult( array $page, array $layout, $threadID, $language, array $languages = array() )
    {
        if ( !isset( $page['state'] ) || $page['state'] !== 'written' || empty( $page['page']['object_id'] ) )
            throw new expAiException( 'The page is not written yet: every object must be published (hidden) before the chain starts.', 'page tree state ' . ( isset( $page['state'] ) ? $page['state'] : '' ) );
        $layoutID = isset( $layout['layout_id'] ) ? (int) $layout['layout_id'] : 0;
        if ( $layoutID <= 0 )
            throw new expAiException( 'The page has no layout draft yet.', 'no layout id' );
        $drafts = array();
        foreach ( isset( $page['objects'] ) ? (array) $page['objects'] : array() as $row )
            if ( isset( $row['status'] ) && $row['status'] === 'published' && !empty( $row['object_id'] ) )
                $drafts[] = array( 'object_id' => (int) $row['object_id'], 'node_id' => (int) $row['node_id'], 'version' => (int) $row['version'],
                                   'path' => isset( $row['path'] ) ? (string) $row['path'] : '', 'ref' => isset( $row['ref'] ) ? (string) $row['ref'] : '',
                                   'language' => (string) $language );
        return array( 'thread_id' => (int) $threadID, 'layout_id' => $layoutID,
                      'languages' => array_values( array_unique( array_filter( array_map( 'strval', $languages ) ) ) ),
                      'preview' => isset( $layout['preview'] ) && $layout['preview'] !== '' ? (string) $layout['preview'] : 'explayouts/layout_preview/' . $layoutID . '/1',
                      'drafts' => $drafts );
    }

    /** @return array the subject of a run (empty: the run has none) */
    public static function of( expAiChainRun $run )
    {
        $data = $run->dataArray();
        return isset( $data['subject'] ) && is_array( $data['subject'] ) ? $data['subject'] : array();
    }

    /** @return array[] the objects the review and SEO steps go through */
    public static function drafts( expAiChainRun $run )
    {
        $subject = self::of( $run );
        return isset( $subject['drafts'] ) ? array_values( (array) $subject['drafts'] ) : array();
    }

    /**
     * The text of an object as a document (field identifier => value; HTML for rich text), what the review reads.
     * @return array
     */
    public static function document( array $draft )
    {
        $object = expAiObjects::fetch( (int) $draft['object_id'] );
        if ( !$object instanceof eZContentObject )
            return array();
        $language = isset( $draft['language'] ) ? (string) $draft['language'] : '';
        $document = array();
        foreach ( $object->fetchDataMap( false, $language !== '' ? $language : false ) as $identifier => $attribute )
        {
            $datatype = $attribute->attribute( 'data_type_string' );
            if ( !in_array( $datatype, self::TEXT_DATATYPES, true ) )
                continue;
            $value = $datatype === 'ezxmltext' ? expAiText::xmlTextToHtml( (string) $attribute->attribute( 'data_text' ) ) : (string) $attribute->toString();
            if ( trim( $value ) !== '' )
                $document[$identifier] = $value;
        }
        return $document;
    }
}
