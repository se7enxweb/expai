<?php
/**
 * File containing the expAiLayoutPlan class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The page plan of a Vector plan: a plan item of the action "layout" carries the layout plan of the layouts domain
 * ("page"), and objects to create can sit below other objects of the plan ("parent": "item:<n>", the number of an
 * earlier item that creates an object, or the id of a node). Plan-level fields name the languages, the sources used
 * and the open points.
 *
 * The functions here read no database and call no service: what depends on the installation (the languages of the
 * site, the validation of a layout plan, which parameters of a block are translatable) comes in as arguments or
 * callables, so the rules can be tested alone. Nothing is written by a plan.
 */
class expAiLayoutPlan
{
    /** The action of a plan item that carries a layout plan. */
    const ACTION = 'layout';

    /** @var int sources kept in a plan */
    const MAX_SOURCES = 30;

    /** @var int open points kept in a plan */
    const MAX_OPEN_POINTS = 20;

    /** @var string[] parameter names that hold no text to write or translate */
    protected static $nonText = array( 'view_type', 'image_node', 'image_url', 'url', 'link', 'target', 'class', 'css_class', 'anchor', 'limit', 'offset', 'sort' );

    /**
     * Reads the "parent" of an item.
     * @param mixed $raw "item:<n>" (n counts from 1), a node id (integer or digits), or nothing
     * @return array|null array( 'item' => index from 0 ) or array( 'node' => id ); null when there is none or it is not valid
     */
    public static function parseParent( $raw )
    {
        if ( is_string( $raw ) && preg_match( '/^item:([1-9]\d*)$/', trim( $raw ), $m ) )
            return array( 'item' => (int) $m[1] - 1 );
        if ( ( is_int( $raw ) && $raw > 0 ) || ( is_string( $raw ) && ctype_digit( trim( $raw ) ) && (int) trim( $raw ) > 0 ) )
            return array( 'node' => (int) $raw );
        return null;
    }

    /** @return bool the items hold a layout item */
    public static function hasLayoutItem( array $items )
    {
        foreach ( $items as $item )
            if ( isset( $item['action'] ) && $item['action'] === self::ACTION )
                return true;
        return false;
    }

    /**
     * The page plan of an input item: an object, as the layouts domain reads it.
     * @return array|null
     */
    public static function pagePlan( array $in )
    {
        return isset( $in['page'] ) && is_array( $in['page'] ) ? $in['page'] : null;
    }

    /**
     * Takes the references to objects of this plan ("item:<n>" in a manual collection) out of a page plan: the
     * objects do not exist yet, so the layouts domain cannot check them while planning (it does when the layout is
     * written, with the objects that were created).
     * @param array $page the page plan
     * @param int[] $found gets the numbers (from 1) of the items the page refers to
     * @return array the page plan without those entries
     */
    public static function withoutItemRefs( array $page, ?array &$found = null )
    {
        $found = array();
        if ( !isset( $page['zones'] ) || !is_array( $page['zones'] ) )
            return $page;
        foreach ( $page['zones'] as $zone => $blocks )
        {
            if ( !is_array( $blocks ) )
                continue;
            foreach ( $blocks as $i => $block )
            {
                if ( !is_array( $block ) || !isset( $block['collection']['items'] ) || !is_array( $block['collection']['items'] ) )
                    continue;
                $keep = array();
                foreach ( $block['collection']['items'] as $entry )
                {
                    $object = is_array( $entry ) && isset( $entry['object'] ) ? $entry['object'] : null;
                    if ( is_string( $object ) && preg_match( '/^item:([1-9]\d*)$/', $object, $m ) )
                        $found[] = (int) $m[1];
                    else
                        $keep[] = $entry;
                }
                $page['zones'][$zone][$i]['collection']['items'] = $keep;
            }
        }
        $found = array_values( array_unique( $found ) );
        sort( $found );
        return $page;
    }

    /**
     * Why the references of a page plan to other items of the plan do not hold: each must name an item before the
     * layout item that creates an object and can run.
     * @param int[] $refs numbers (from 1) of the referenced items
     * @param int $index index (from 0) of the layout item
     * @param array $items the items so far (index => item with 'action', 'refused')
     * @return string[] the problems, empty when all hold
     */
    public static function refProblems( array $refs, $index, array $items )
    {
        $out = array();
        foreach ( $refs as $n )
            if ( $n < 1 || $n - 1 >= $index || !isset( $items[$n - 1] ) || $items[$n - 1]['action'] !== 'create' || !empty( $items[$n - 1]['refused'] ) )
                $out[] = 'item:' . (int) $n;
        return $out;
    }

    /**
     * Why the parent of an item does not hold, as a key of the planner's texts.
     * @param array|null $parent parseParent() of the item
     * @param int $index index (from 0) of the item
     * @param array $items the items before it (index => item with 'action', 'refused')
     * @return string '' when it holds; 'not_create' (no earlier item that creates an object), 'refused' (that item cannot run)
     */
    public static function parentProblem( $parent, $index, array $items )
    {
        if ( !is_array( $parent ) || !isset( $parent['item'] ) )
            return '';
        $at = (int) $parent['item'];
        if ( $at < 0 || $at >= $index || !isset( $items[$at] ) || $items[$at]['action'] !== 'create' )
            return 'not_create';
        return !empty( $items[$at]['refused'] ) ? 'refused' : '';
    }

    /**
     * The languages of a plan against those of the site: unknown ones are dropped, never created.
     * @param mixed $requested language codes from the plan, in order (the first is the main language)
     * @param string[] $siteLanguages the locales of the site's content languages
     * @return array array( 'kept' => string[], 'dropped' => string[] )
     */
    public static function languages( $requested, array $siteLanguages )
    {
        $kept = array();
        $dropped = array();
        foreach ( is_array( $requested ) ? $requested : array() as $language )
        {
            if ( !is_string( $language ) || preg_match( '/^[a-z]{3}-[A-Z]{2}$/', $language ) !== 1 )
                continue;
            if ( in_array( $language, $siteLanguages, true ) )
                $kept[$language] = $language;
            else
                $dropped[$language] = $language;
        }
        return array( 'kept' => array_values( $kept ), 'dropped' => array_values( $dropped ) );
    }

    /**
     * Applies the site's languages to a plan with a page: the languages of the plan and of its items are cut to the
     * languages the site has (the rest is reported, never created), and an item that creates an object or carries a
     * layout without languages gets those of the plan.
     * @param array $items the items of the tool input
     * @param mixed $planLanguages the plan-level languages (else those of the items in the order they are named)
     * @param string[] $siteLanguages
     * @return array array( 'items' => the input items, 'languages' => string[], 'dropped' => string[] )
     */
    public static function applyLanguages( array $items, $planLanguages, array $siteLanguages )
    {
        $requested = is_array( $planLanguages ) ? array_values( $planLanguages ) : array();
        if ( !$requested )
            foreach ( $items as $item )
                if ( is_array( $item ) && isset( $item['languages'] ) && is_array( $item['languages'] ) )
                    $requested = array_merge( $requested, array_values( $item['languages'] ) );
        $plan = self::languages( $requested, $siteLanguages );
        $dropped = $plan['dropped'];
        foreach ( $items as $i => $item )
        {
            if ( !is_array( $item ) )
                continue;
            $own = self::languages( isset( $item['languages'] ) ? $item['languages'] : array(), $siteLanguages );
            $dropped = array_merge( $dropped, $own['dropped'] );
            $action = isset( $item['action'] ) ? $item['action'] : '';
            $items[$i]['languages'] = $own['kept'] || !in_array( $action, array( 'create', self::ACTION ), true ) ? $own['kept'] : $plan['kept'];
        }
        return array( 'items' => $items, 'languages' => $plan['kept'], 'dropped' => array_values( array_unique( $dropped ) ) );
    }

    /**
     * The sources of a plan: web pages used for facts, each with what it was used for.
     * @param mixed $raw list of array( url, title, used_for )
     * @return array[] list of array( url, title, used_for ); entries without an http(s) address are dropped
     */
    public static function sources( $raw )
    {
        $out = array();
        foreach ( is_array( $raw ) ? $raw : array() as $entry )
        {
            if ( !is_array( $entry ) || !isset( $entry['url'] ) || !is_string( $entry['url'] ) )
                continue;
            $url = trim( $entry['url'] );
            if ( preg_match( '#^https?://[^\s<>"]+$#i', $url ) !== 1 )
                continue;
            $out[$url] = array( 'url' => mb_substr( $url, 0, 500, 'UTF-8' ),
                                'title' => self::line( isset( $entry['title'] ) ? $entry['title'] : '', 200 ),
                                'used_for' => self::line( isset( $entry['used_for'] ) ? $entry['used_for'] : '', 300 ) );
        }
        return array_slice( array_values( $out ), 0, self::MAX_SOURCES );
    }

    /**
     * A list of short texts (open points).
     * @return string[]
     */
    public static function textList( $raw, $limit = self::MAX_OPEN_POINTS )
    {
        $out = array();
        foreach ( is_array( $raw ) ? $raw : array() as $value )
        {
            $text = self::line( $value, 400 );
            if ( $text !== '' )
                $out[$text] = $text;
        }
        return array_slice( array_values( $out ), 0, $limit );
    }

    /**
     * The items that create an object at the root of the object tree (no parent item) and have no location: no
     * node id given, and none the planner could take from the thread's scope. A plan with such an item cannot be
     * accepted.
     * @param array $items the items as stored
     * @return int[] their indexes
     */
    public static function itemsWithoutLocation( array $items )
    {
        if ( !self::hasLayoutItem( $items ) )
            return array();
        $out = array();
        foreach ( $items as $item )
            if ( $item['action'] === 'create' && ( !isset( $item['parent_item'] ) || $item['parent_item'] === null ) && empty( $item['target']['parent_node_id'] ) )
                $out[] = (int) $item['index'];
        return $out;
    }

    /**
     * The plan-level fields stored with the plan (its "meta"): languages, the languages left out, sources, open
     * points, and whether the plan can be accepted.
     * @param array $input the tool input
     * @param array $items the checked items
     * @param string[] $languages the languages of the plan (the first is the main language)
     * @param string[] $dropped the languages left out
     * @param array $openPoints the planner's own open points (location, languages left out)
     * @return array languages, dropped_languages, sources, open_points, acceptable
     */
    public static function meta( array $input, array $items, array $languages, array $dropped, array $openPoints )
    {
        $points = self::textList( array_merge( isset( $input['open_points'] ) && is_array( $input['open_points'] ) ? $input['open_points'] : array(), $openPoints ) );
        return array( 'languages' => array_values( $languages ), 'dropped_languages' => array_values( $dropped ),
                      'sources' => self::sources( isset( $input['sources'] ) ? $input['sources'] : array() ), 'open_points' => $points,
                      'acceptable' => !self::itemsWithoutLocation( $items ) );
    }

    /**
     * Characters of text a page plan holds in its main language, for the estimate: the translatable parameters of
     * its blocks (a list holds several texts).
     * @param array $page the page plan
     * @param callable|null $translatable definition => string[] names of its translatable parameters, or null when
     *                                    unknown (then every parameter that is not an address, view or number counts)
     * @return int
     */
    public static function textChars( array $page, ?callable $translatable = null )
    {
        $chars = 0;
        foreach ( isset( $page['zones'] ) && is_array( $page['zones'] ) ? $page['zones'] : array() as $blocks )
        {
            foreach ( is_array( $blocks ) ? $blocks : array() as $block )
            {
                if ( !is_array( $block ) || !isset( $block['parameters'] ) || !is_array( $block['parameters'] ) )
                    continue;
                $names = null;
                if ( $translatable && isset( $block['definition'] ) && is_string( $block['definition'] ) )
                {
                    $names = $translatable( $block['definition'] );
                    $names = is_array( $names ) ? $names : null;
                }
                foreach ( $block['parameters'] as $name => $value )
                {
                    if ( $names !== null ? !in_array( (string) $name, $names, true ) : in_array( (string) $name, self::$nonText, true ) )
                        continue;
                    $chars += self::charsOf( $value );
                }
            }
        }
        return $chars;
    }

    /**
     * @return callable|null definition => names of the translatable parameters of the block (the layouts domain
     * knows them); null without the layouts domain
     */
    public static function translatableParameters()
    {
        if ( !class_exists( 'expLayoutsBlockHandlerFactory' ) )
            return null;
        return function ( $definition )
        {
            try
            {
                $info = expLayoutsBlockHandlerFactory::getBlockInfo( $definition );
            }
            catch ( Throwable $e )
            {
                return null;
            }
            return is_array( $info ) && isset( $info['translatable_parameters'] ) ? array_map( 'strval', (array) $info['translatable_parameters'] ) : null;
        };
    }

    /** @return int characters of the strings in a value (a string, or a list of strings and lists) */
    protected static function charsOf( $value )
    {
        if ( is_string( $value ) )
            return is_numeric( $value ) ? 0 : mb_strlen( $value, 'UTF-8' );
        $chars = 0;
        if ( is_array( $value ) )
            foreach ( $value as $part )
                $chars += self::charsOf( $part );
        return $chars;
    }

    /** @return string a text on one line, cut */
    protected static function line( $value, $length )
    {
        if ( !is_scalar( $value ) )
            return '';
        return expAiText::cut( expAiText::oneLine( (string) $value ), $length );
    }
}
