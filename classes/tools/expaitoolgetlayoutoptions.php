<?php
/**
 * File containing the expAiToolGetLayoutOptions class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * get_layout_options: the layout types with their zones, the block definitions and the page plan format, read
 * through the services types and blockDefinitions of explayouts. Needs only explayouts/read.
 */
class expAiToolGetLayoutOptions extends expAiLayoutTool
{
    /** The page plan format, for the model. */
    const PLAN_FORMAT = 'A page plan is a JSON object: {"plan": 1, "name": "<layout name>", "layout_type": "<type identifier>", '
        . '"main_language": "<language code, e.g. eng-GB>", "zones": {"<zone>": [<block>, ...]}}. A block is {"definition": "<block identifier>", '
        . '"view_type": "<one of its view types>", "parameters": {"<name>": "<value in the main language>"}, '
        . '"translations": {"<other language>": {"<translatable name>": "<value>"}}, "collection": {"type": "manual", "items": [{"object": <object id or "item:<n>">}]} '
        . 'or {"type": "query", "query": {...}}}. Only translatable parameters take translations. An "item:<n>" names an object of the accepted plan; '
        . 'give its object id in refs {"item:<n>": <object id>}. '
        . 'Images: a block with an image takes the parameter image_node, the node id of an image of the media library found with search_content '
        . '(images=true); never write image_url for a media-library image and never use an image from the web. Leave image_alt empty unless this '
        . 'page needs a different text than the image\'s own alternative text. When no suitable image exists, leave the image parameters empty '
        . 'and report an open point (open_points of the plan, and in your answer).';

    public function description()
    {
        return 'Lists the layout types (with their zones) and the block definitions (parameters, view types, translatable fields) of the site, '
             . 'and the format of a page plan for create_layout_draft. Without blocks each definition is short; give blocks (identifiers) for the '
             . 'full definitions with labels and options.';
    }

    public function inputSchema()
    {
        return array( 'type' => 'object', 'properties' => array(
            'blocks' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                               'description' => 'Block definition identifiers to return in full (default: all, short)' ),
        ), 'additionalProperties' => false );
    }

    public function execute( array $input, expAiToolContext $context )
    {
        $this->requireRights( $context, false );
        $types = $this->data( $this->callService( 'types' ), 'types' );
        $definitions = $this->data( $this->callService( 'blockDefinitions' ), 'blockDefinitions' );
        $wanted = isset( $input['blocks'] ) && is_array( $input['blocks'] ) ? array_values( array_unique( array_map( 'strval', $input['blocks'] ) ) ) : array();

        $out = array();
        $known = array();
        foreach ( is_array( $definitions ) ? $definitions : array() as $definition )
        {
            if ( !is_array( $definition ) || !isset( $definition['identifier'] ) )
                continue;
            $known[] = (string) $definition['identifier'];
            if ( $wanted )
            {
                if ( in_array( (string) $definition['identifier'], $wanted, true ) )
                    $out[] = $definition;
                continue;
            }
            $parameters = array();
            foreach ( isset( $definition['parameters'] ) && is_array( $definition['parameters'] ) ? $definition['parameters'] : array() as $parameter )
                if ( is_array( $parameter ) && isset( $parameter['name'] ) )
                    $parameters[(string) $parameter['name']] = ( isset( $parameter['type'] ) ? (string) $parameter['type'] : 'text' )
                                                             . ( !empty( $parameter['translatable'] ) ? ', translatable' : '' );
            $short = array();
            foreach ( array( 'identifier', 'name', 'category', 'view_types', 'has_collection', 'is_container' ) as $key )
                if ( array_key_exists( $key, $definition ) )
                    $short[$key] = $definition[$key];
            $short['parameters'] = $parameters;
            $short['translatable_fields'] = isset( $definition['translatable_fields'] ) ? $definition['translatable_fields'] : array();
            $out[] = $short;
        }

        $result = array( 'types' => is_array( $types ) ? $types : array(), 'block_definitions' => $out, 'plan_format' => self::PLAN_FORMAT );
        if ( $wanted )
            $result['unknown_blocks'] = array_values( array_diff( $wanted, $known ) );
        return $result;
    }

    public function stepText( array $input )
    {
        return 'Read the layout types and block definitions';
    }
}
