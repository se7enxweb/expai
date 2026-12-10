<?php
/**
 * File containing the expAiChainLayoutTranslator class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The translation of a layout draft for the step type layout_translate: the translatable fields of its blocks
 * (TranslatableParameters[] of the block definitions) go through the translation service of the language pair and
 * come back as translation rows with the hash of the main text they were made from, so the translation status of the
 * layout reads "complete" for the language.
 *
 * A field is a parameter (one unit) or a field of a list parameter ("<list>.<field>"): the main text of a list has one
 * item per line, the translation is a JSON list with one text per item. Only fields that are missing or outdated are
 * translated, so a language that was written before is not paid twice when a held run continues.
 */
class expAiChainLayoutTranslator
{
    /** @var int the text length of a field beyond which it is cut before it is sent */
    const MAX_FIELD_LENGTH = 6000;

    /**
     * @return string[] the languages to translate into: the step's languages ("all": every content language of the
     *                  site) without the main language of the layout, cut to those the plan named when it named any
     */
    public static function languages( expAiChainRun $run, array $step, $mainLanguage )
    {
        $languages = $step['languages'];
        if ( !$languages || in_array( 'all', $languages, true ) )
            $languages = eZContentLanguage::fetchLocaleList();
        $planned = isset( expAiChainPageSubject::of( $run )['languages'] ) ? (array) expAiChainPageSubject::of( $run )['languages'] : array();
        if ( $planned )
            $languages = array_intersect( $languages, array_map( 'strval', $planned ) );
        return array_values( array_unique( array_diff( array_map( 'strval', $languages ), array( (string) $mainLanguage ) ) ) );
    }

    /**
     * The fields of the layout draft that have no current translation in a language.
     *
     * @return array[] list of block_id, path, main (the main text), list (bool: a field of a list parameter)
     */
    public static function pendingFields( expLayoutsLayout $layout, $language )
    {
        $status = (int) $layout->attribute( 'status' );
        $blocks = eZDB::instance()->arrayQuery( 'SELECT id, definition_identifier FROM explayouts_block WHERE layout_id = ' . (int) $layout->attribute( 'id' )
                                                . ' AND status = ' . $status . ' ORDER BY id' );
        $rows = expLayoutsBlockParameterTranslation::fetchByLayout( (int) $layout->attribute( 'id' ), $status, (string) $language );
        $fields = array();
        foreach ( is_array( $blocks ) ? $blocks : array() as $block )
        {
            $blockID = (int) $block['id'];
            $info = expLayoutsBlockHandlerFactory::getBlockInfo( $block['definition_identifier'] );
            if ( !is_array( $info ) || empty( $info['translatable_parameters'] ) )
                continue;
            foreach ( $info['translatable_parameters'] as $path )
            {
                $main = (string) expLayoutsTranslationStatus::mainValue( $blockID, $path );
                $current = expLayoutsTranslationStatus::fieldStatus( $main, isset( $rows[$blockID][$path] ) ? $rows[$blockID][$path] : null );
                if ( $current === null || $current === expLayoutsTranslationStatus::COMPLETE )
                    continue;
                $fields[] = array( 'block_id' => $blockID, 'path' => (string) $path, 'main' => $main, 'list' => strpos( $path, '.' ) !== false );
            }
        }
        return $fields;
    }

    /**
     * The translation request of the pending fields of a language.
     *
     * @param array[] $fields pendingFields()
     * @return array array( expAiTranslationRequest, array map: unit id => array( field index, line index or -1 ) )
     */
    public static function request( array $fields, $source, $target, $pageObjectID, $pageNodeID, $userID, expAiTranslationProviderRegistry $registry )
    {
        $request = new expAiTranslationRequest();
        $request->source = (string) $source;
        $request->target = (string) $target;
        $request->purpose = 'field';
        $request->doNotTranslate = $registry->terms();
        $request->glossary = $registry->glossary( $source, $target );
        $request->action = 'chain.layout_translate';
        $request->objectIDs = $pageObjectID ? array( (int) $pageObjectID ) : array();
        $request->nodeID = (int) $pageNodeID;
        $request->userID = (int) $userID;
        $map = array();
        foreach ( $fields as $index => $field )
        {
            $parts = $field['list'] ? self::lines( $field['main'] ) : array( $field['main'] );
            foreach ( $parts as $line => $text )
            {
                $id = 'u' . ( count( $map ) + 1 );
                $text = expAiText::cut( $text, self::MAX_FIELD_LENGTH );
                $html = $text !== strip_tags( $text );
                $request->units[] = expAiTranslationRequest::unit( array( 'id' => $id, 'field' => $field['path'], 'kind' => $html ? 'html' : 'text',
                                                                         'format' => $html ? 'html' : 'text', 'text' => $text ) );
                $map[$id] = array( $index, $field['list'] ? $line : -1 );
            }
        }
        return array( $request, $map );
    }

    /** @return string[] the paths of the fields with a unit longer than MAX_FIELD_LENGTH (such a field is not translated) */
    public static function tooLong( array $fields )
    {
        $paths = array();
        foreach ( $fields as $field )
            foreach ( $field['list'] ? self::lines( $field['main'] ) : array( $field['main'] ) as $text )
                if ( mb_strlen( (string) $text ) > self::MAX_FIELD_LENGTH )
                {
                    $paths[] = $field['block_id'] . ':' . $field['path'];
                    break;
                }
        return $paths;
    }

    /** @return string[] the items of a list parameter's main text: its lines that are not empty, in order */
    public static function lines( $main )
    {
        return array_values( array_filter( preg_split( '/\r\n|\r|\n/', (string) $main ), function ( $line ) { return trim( $line ) !== ''; } ) );
    }

    /**
     * Writes the translations of a complete result as rows with the hash of the main text.
     *
     * @param array[] $fields pendingFields()
     * @param array $map request(): unit id => array( field index, line index or -1 )
     * @return int the rows written
     */
    public static function write( array $fields, array $map, expAiTranslationResult $result, $language )
    {
        $texts = array();
        foreach ( $map as $id => $place )
            $texts[$place[0]][$place[1]] = isset( $result->units[$id] ) ? (string) $result->units[$id] : '';
        $written = 0;
        foreach ( $fields as $index => $field )
        {
            if ( empty( $texts[$index] ) )
                continue;
            if ( $field['list'] )
            {
                ksort( $texts[$index] );
                $value = json_encode( array_values( $texts[$index] ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            }
            else
                $value = $texts[$index][-1];
            expLayoutsBlockParameterTranslation::set( (int) $field['block_id'], $field['path'], (string) $language, $value,
                                                      expLayoutsTranslationStatus::hashOf( $field['main'] ) );
            ++$written;
        }
        return $written;
    }
}
