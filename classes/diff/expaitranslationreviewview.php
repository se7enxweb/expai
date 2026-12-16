<?php
/**
 * File containing the expAiTranslationReviewView class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The data of the side-by-side review of a translation draft: for each attribute the blocks of the source and of the
 * draft paired by index, with the blocks marked that differ from the published translation, and the note that the
 * source was published again since the draft was made.
 *
 * pair() and sourceChangedNote() are pure (arrays in, arrays out); forRow() reads the versions and uses them.
 * Texts are the readable text of the blocks (atoms as [[embed 12]]), never markup.
 */
class expAiTranslationReviewView
{
    /**
     * Pairs the blocks of the source and of the draft of one attribute.
     *
     * @param array[] $sourceBlocks blocks of the source (expAiSegmenter::segment())
     * @param array[] $draftBlocks blocks of the draft
     * @param array[] $publishedBlocks blocks of the published translation, empty when there is none
     * @param bool $isNewTranslation the language has no published translation: every block is marked
     * @return array fallback (bool: the block counts differ, one pair for the whole attribute), changed, unchanged
     *               (counts of pairs), pairs: list of index, source, draft, changed, mergeable
     */
    public static function pair( array $sourceBlocks, array $draftBlocks, array $publishedBlocks, $isNewTranslation )
    {
        $sourceBlocks = array_values( $sourceBlocks );
        $draftBlocks = array_values( $draftBlocks );
        $publishedBlocks = array_values( $publishedBlocks );
        $all = $isNewTranslation || !$publishedBlocks;

        if ( count( $sourceBlocks ) !== count( $draftBlocks ) )
        {
            $join = function ( array $blocks ) { return implode( "\n", array_column( $blocks, 'text' ) ); };
            return array( 'fallback' => true, 'changed' => 1, 'unchanged' => 0,
                          'pairs' => array( array( 'index' => 0, 'source' => $join( $sourceBlocks ), 'draft' => $join( $draftBlocks ),
                                                   'changed' => true, 'mergeable' => false ) ) );
        }

        $pairs = array();
        $changed = 0;
        foreach ( $draftBlocks as $i => $block )
        {
            $isChanged = $all || !isset( $publishedBlocks[$i] ) || $publishedBlocks[$i]['hash'] !== $block['hash'];
            $changed += $isChanged ? 1 : 0;
            $pairs[] = array( 'index' => $i, 'source' => (string) $sourceBlocks[$i]['text'], 'draft' => (string) $block['text'],
                              'coded' => isset( $block['coded'] ) ? (string) $block['coded'] : (string) $block['text'],
                              'changed' => $isChanged,
                              'mergeable' => !isset( $block['mergeable'] ) || $block['mergeable'] !== false );
        }
        return array( 'fallback' => false, 'changed' => $changed, 'unchanged' => count( $pairs ) - $changed, 'pairs' => $pairs );
    }

    /**
     * @param int $rowSourceVersion the source version the draft was made from (0 when not recorded)
     * @param int $currentSourceVersion the source version published now
     * @return array changed (bool: the source was published again), from, to
     */
    public static function sourceChangedNote( $rowSourceVersion, $currentSourceVersion )
    {
        $from = (int) $rowSourceVersion;
        $to = (int) $currentSourceVersion;
        return array( 'changed' => $from > 0 && $to > $from, 'from' => $from, 'to' => $to );
    }

    /**
     * The newest published (or since archived) version in the source language. Not current_version: publishing a
     * translation raises that too, and the source would look changed.
     *
     * @return int 0 when there is none
     */
    public static function sourceVersionNow( eZContentObject $object, $sourceLanguage )
    {
        $newest = 0;
        foreach ( (array) $object->versions() as $version )
            if ( in_array( (int) $version->attribute( 'status' ), array( eZContentObjectVersion::STATUS_PUBLISHED, eZContentObjectVersion::STATUS_ARCHIVED ), true )
                 && $version->initialLanguageCode() === (string) $sourceLanguage )
                $newest = max( $newest, (int) $version->attribute( 'version' ) );
        return $newest;
    }

    /**
     * Whether the review shows, edits and accepts a field: translatable in the class and of a datatype the sync
     * translates. Other fields keep the published value; their storage form (an author list, metadata XML) is no text
     * to review.
     *
     * @param array $value a row of expAiDiff::values() (datatype, can_translate)
     * @param string[]|null $datatypes [TranslationSync] Datatypes[], read from the settings when null
     */
    public static function reviewable( array $value, ?array $datatypes = null )
    {
        if ( $datatypes === null )
            $datatypes = ( new expAiTranslationSync() )->datatypes();
        return !empty( $value['can_translate'] ) && isset( $value['datatype'] ) && in_array( (string) $value['datatype'], $datatypes, true );
    }

    /**
     * The review data of a draft: per translatable attribute the pairs of pair(), plus the source-changed note.
     *
     * @return array attributes (identifier => name, datatype and the result of pair()), source_changed (the note);
     *               empty array when the object is gone
     */
    public static function forRow( expAiTranslationReview $row )
    {
        $object = expAiObjects::fetch( (int) $row->attribute( 'contentobject_id' ) );
        if ( !$object instanceof eZContentObject )
            return array();
        $language = (string) $row->attribute( 'language_code' );
        $sourceLanguage = (string) $object->attribute( 'initial_language_code' );
        $current = (int) $object->attribute( 'current_version' );

        $source = expAiDiff::values( $object, (int) $row->attribute( 'source_version' ) ?: $current, $sourceLanguage );
        $draft = expAiDiff::values( $object, (int) $row->attribute( 'version' ), $language );
        $published = expAiDiff::values( $object, $current, $language );

        $attributes = array();
        $datatypes = ( new expAiTranslationSync() )->datatypes();
        foreach ( $draft as $identifier => $d )
        {
            if ( !self::reviewable( $d, $datatypes ) || !isset( $source[$identifier] ) )
                continue;
            $segmenter = expAiSegmenterRegistry::forDatatype( $d['datatype'] );
            $cut = function ( $value, $lang ) use ( $segmenter ) { return $segmenter->segment( (string) $value, array( 'language' => $lang ) ); };
            $isNew = !isset( $published[$identifier] );
            $attributes[$identifier] = array( 'name' => $d['name'], 'datatype' => $d['datatype'] )
                + self::pair( $cut( $source[$identifier]['value'], $sourceLanguage ), $cut( $d['value'], $language ),
                              $isNew ? array() : $cut( $published[$identifier]['value'], $language ), $isNew );
        }
        return array( 'attributes' => $attributes,
                      'source_changed' => self::sourceChangedNote( (int) $row->attribute( 'source_version' ), self::sourceVersionNow( $object, $sourceLanguage ) ) );
    }
}
