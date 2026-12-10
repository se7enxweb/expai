<?php
/**
 * expAiLayoutChange: the staged change kind "layout". What it stores (the payload of a plan or patch), the preview the
 * Changes tab shows (zone, block, parameter, translations per language, a diff per parameter against the layout
 * draft), the one part the editor accepts or rejects as a whole, and the base a later write is checked against. No
 * database, no model.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaiprovidertesthelpers.php';

class expAiLayoutChangeTest extends expAiProviderTestCase
{
    private static function plan()
    {
        return array( 'plan' => 1, 'name' => 'Landing', 'layout_type' => '2_columns', 'main_language' => 'eng-GB',
                      'zones' => array(
                          'main' => array(
                              array( 'definition' => 'hero', 'view_type' => 'dark', 'parameters' => array( 'title' => 'Welcome', 'level' => 1 ),
                                     'translations' => array( 'ger-DE' => array( 'title' => 'Willkommen' ) ) ),
                              array( 'definition' => 'list', 'collection' => array( 'type' => 'manual', 'items' => array( array( 'object' => 57 ), array( 'object' => 'item:1' ) ) ) ),
                          ),
                          'side' => array(
                              array( 'definition' => 'list', 'collection' => array( 'type' => 'query', 'query' => array( 'type' => 'children', 'parameters' => array( 'parent_node_id' => 2, 'limit' => 3 ) ) ) ),
                          ) ) );
    }

    /** The answer of the service "layout" for a draft with two blocks in main and one in side. */
    private static function layout()
    {
        return array( 'id' => 41, 'identifier' => 'landing', 'name' => 'Landing', 'layout_type' => '2_columns', 'status' => 1, 'main_language' => 'eng-GB',
                      'zones' => array(
                          array( 'identifier' => 'main', 'blocks' => array(
                              array( 'id' => 3, 'definition' => 'hero', 'view_type' => 'dark', 'position' => 0, 'parent_id' => 0,
                                     'parameters' => array( 'title' => 'Welcome', 'level' => '1' ), 'translations' => array( 'ger-DE' => array( 'title' => 'Willkommen' ) ), 'collection' => null ),
                              array( 'id' => 4, 'definition' => 'list', 'view_type' => 'default', 'position' => 1, 'parent_id' => 0, 'parameters' => array(), 'translations' => array(),
                                     'collection' => array( 'type' => 'manual', 'offset' => 0, 'limit' => 0, 'items' => array( array( 'value_type' => 'ez_object', 'value_id' => 57, 'position' => 0 ) ), 'query' => null ) ),
                          ) ),
                          array( 'identifier' => 'side', 'blocks' => array(
                              array( 'id' => 5, 'definition' => 'text', 'view_type' => 'default', 'position' => 0, 'parent_id' => 0, 'parameters' => array( 'body' => 'Side' ),
                                     'translations' => array(), 'collection' => null ),
                          ) ) ),
                      'rules' => array( array( 'id' => 7, 'layout_id' => 41, 'priority' => 0, 'enabled' => false, 'activate_with_layout' => 'landing',
                                               'targets' => array( array( 'type' => 'node', 'value' => '99' ) ), 'conditions' => array() ) ),
                      'translation_status' => array() );
    }

    public function testCreatePreviewListsTheBlocksPerZoneParameterByParameter(): void
    {
        $preview = expAiLayoutChange::createPreview( self::plan(), 99 );
        $this->assertSame( array( 'create', 0, 99, 'Landing', '2_columns', 'eng-GB' ),
                           array( $preview['action'], $preview['layout_id'], $preview['node_id'], $preview['name'], $preview['layout_type'], $preview['main_language'] ) );
        $this->assertSame( array( 'main', 'side' ), array_column( $preview['zones'], 'zone' ) );
        $hero = $preview['zones'][0]['blocks'][0];
        $this->assertSame( array( 'zones.main.0', 0, 'hero', 'dark', 'insert' ), array( $hero['path'], $hero['id'], $hero['definition'], $hero['view_type'], $hero['op'] ) );
        $this->assertSame( array( array( 'name' => 'title', 'base' => null, 'prop' => 'Welcome' ), array( 'name' => 'level', 'base' => null, 'prop' => '1' ) ),
                           $hero['parameters'], 'every parameter with its value, as text' );
        $this->assertSame( array( array( 'language' => 'ger-DE', 'name' => 'title', 'base' => null, 'prop' => 'Willkommen' ) ), $hero['translations'] );
        $this->assertNull( $hero['collection'] );
        $this->assertSame( array( 'base' => null, 'prop' => 'manual: object 57, item:1' ), $preview['zones'][0]['blocks'][1]['collection'] );
        $this->assertSame( array( 'base' => null, 'prop' => 'query children (parent_node_id=2, limit=3)' ), $preview['zones'][1]['blocks'][0]['collection'] );
        $this->assertSame( 'default', $preview['zones'][0]['blocks'][1]['view_type'], 'the default view type' );
        $this->assertSame( 3, expAiLayoutChange::blockCount( $preview ) );
    }

    public function testUpdatePreviewDiffsEachParameterAgainstTheDraft(): void
    {
        $patch = array( 'blocks' => array(
            '3' => array( 'parameters' => array( 'title' => 'Hello', 'level' => '1' ), 'translations' => array( 'ger-DE' => array( 'title' => 'Hallo' ), 'fre-FR' => array( 'title' => 'Bonjour' ) ) ),
            '5' => array( 'position' => 2 ),
            '4' => array( 'collection' => array( 'type' => 'manual', 'items' => array( array( 'object' => 57 ), array( 'object' => 58 ) ) ) ),
        ) );
        $preview = expAiLayoutChange::updatePreview( self::layout(), $patch );
        $this->assertSame( array( 'update', 41, 99, 'Landing' ), array( $preview['action'], $preview['layout_id'], $preview['node_id'], $preview['name'] ),
                           'the node the layout is attached to' );
        $this->assertSame( array( 'main', 'side' ), array_column( $preview['zones'], 'zone' ), 'blocks in the order of the layout' );
        $hero = $preview['zones'][0]['blocks'][0];
        $this->assertSame( array( 'block 3', 3, 'change' ), array( $hero['path'], $hero['id'], $hero['op'] ) );
        $this->assertSame( array( array( 'name' => 'title', 'base' => 'Welcome', 'prop' => 'Hello' ) ), $hero['parameters'], 'an unchanged parameter is left out' );
        $this->assertSame( array( array( 'language' => 'ger-DE', 'name' => 'title', 'base' => 'Willkommen', 'prop' => 'Hallo' ),
                                  array( 'language' => 'fre-FR', 'name' => 'title', 'base' => null, 'prop' => 'Bonjour' ) ), $hero['translations'] );
        $this->assertSame( array( 'base' => 'manual: object 57', 'prop' => 'manual: object 57, object 58' ), $preview['zones'][0]['blocks'][1]['collection'] );
        $this->assertSame( array( 'base' => 0, 'prop' => 2 ), $preview['zones'][1]['blocks'][0]['position'] );

        $same = expAiLayoutChange::updatePreview( self::layout(), array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Welcome' ) ) ) ) );
        $this->assertSame( array(), $same['zones'], 'nothing differs: nothing to review' );
        $this->assertSame( 0, expAiLayoutChange::blockCount( $same ) );
    }

    public function testTheBaseCoversThePatchedBlocksOnly(): void
    {
        $patch = array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) );
        $base = expAiLayoutChange::baseValue( self::layout(), $patch );
        $layout = self::layout();
        $layout['zones'][1]['blocks'][0]['parameters']['body'] = 'Changed elsewhere';
        $this->assertSame( $base, expAiLayoutChange::baseValue( $layout, $patch ), 'another block changed: the same base' );
        $layout['zones'][0]['blocks'][0]['translations']['ger-DE']['title'] = 'Servus';
        $this->assertNotSame( $base, expAiLayoutChange::baseValue( $layout, $patch ), 'the patched block changed' );
    }

    public function testOneHunkForTheWholeLayout(): void
    {
        $preview = expAiLayoutChange::createPreview( self::plan(), 99 );
        $proposed = expAiLayoutChange::encode( expAiLayoutChange::createPayload( self::plan(), array( 'item:1' => 58 ), 99 ) );
        $hunks = expAiLayoutChange::hunks( $preview, $proposed );
        $this->assertCount( 1, $hunks, 'the layout is accepted or rejected as a whole' );
        $hunk = $hunks[0];
        $this->assertMatchesRegularExpression( '/^layout-[a-f0-9]{12}$/', $hunk['id'] );
        $this->assertSame( array( 'insert', 'pending', '' ), array( $hunk['op'], $hunk['decision'], $hunk['base_text'] ) );
        $this->assertSame( $preview, $hunk['layout'] );
        $this->assertStringContainsString( 'main · hero 1 · title: Welcome', $hunk['prop_text'] );
        $this->assertStringContainsString( 'main · hero 1 · title (ger-DE): Willkommen', $hunk['prop_text'] );
        $this->assertSame( array(), $hunk['loses'] );

        $hunks[0]['decision'] = 'accepted';
        $this->assertSame( 'accepted', expAiLayoutChange::hunks( $preview, $proposed, $hunks )[0]['decision'], 'the same proposal keeps the decision' );
        $other = expAiLayoutChange::encode( expAiLayoutChange::createPayload( self::plan(), array(), 99 ) );
        $this->assertSame( 'pending', expAiLayoutChange::hunks( $preview, $other, $hunks )[0]['decision'], 'another proposal is reviewed again' );

        $update = expAiLayoutChange::updatePreview( self::layout(), array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) ) );
        $hunk = expAiLayoutChange::hunks( $update, 'x' )[0];
        $this->assertSame( array( 'replace', 'main · hero 1 · title: Welcome', 'main · hero 1 · title: Hello' ), array( $hunk['op'], $hunk['base_text'], $hunk['prop_text'] ) );
    }

    public function testPayloadsAndTheirLanguages(): void
    {
        $create = expAiLayoutChange::createPayload( self::plan(), array( 'item:1' => 58 ), 99 );
        $this->assertSame( array( 'action' => 'create', 'plan' => self::plan(), 'refs' => array( 'item:1' => 58 ), 'node_id' => 99 ), $create );
        $this->assertSame( array( 'eng-GB', 'ger-DE' ), expAiLayoutChange::languages( $create, 'eng-GB' ) );
        $update = expAiLayoutChange::updatePayload( 41, array( 'blocks' => array( '3' => array( 'translations' => array( 'fre-FR' => array( 'title' => 'x' ) ) ) ) ) );
        $this->assertSame( array( 'fre-FR' ), expAiLayoutChange::languages( $update, 'eng-GB' ), 'a translation only: the main language is not written' );
        $update['patch']['blocks']['3']['position'] = 1;
        $this->assertSame( array( 'eng-GB', 'fre-FR' ), expAiLayoutChange::languages( $update, 'eng-GB' ) );

        $change = new expAiChange( array( 'datatype' => expAiLayoutChange::KIND, 'attribute_identifier' => expAiLayoutChange::KIND, 'new_key' => 'abcdef0123456789',
                                          'proposed' => expAiLayoutChange::encode( $create ) ) );
        $this->assertTrue( expAiLayoutChange::isLayout( $change ) );
        $this->assertSame( $create, expAiLayoutChange::payload( $change ) );
        $this->assertSame( 'Labcdef0123456789', $change->targetKey(), 'a layout is a target of its own' );
        $this->assertFalse( expAiLayoutChange::isLayout( new expAiChange( array( 'datatype' => 'ezstring', 'attribute_identifier' => 'title' ) ) ) );

        $this->assertSame( 'layout-41', expAiLayoutChange::updateKey( 41 ) );
        $this->assertTrue( expAiLayoutChange::isCreateKey( 'abcdef0123456789' ) );
        $this->assertFalse( expAiLayoutChange::isCreateKey( 'layout-41' ) );

        $broken = new expAiChange( array( 'datatype' => expAiLayoutChange::KIND, 'proposed' => '{"action":"publish"}' ) );
        try
        {
            expAiLayoutChange::payload( $broken );
            $this->fail( 'an unknown action was read' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'cannot be read', $e->getMessage() );
        }
    }

    public function testTheChangesTabGetsThePreviewAndDecidesTheWholeLayout(): void
    {
        $preview = expAiLayoutChange::createPreview( self::plan(), 99 );
        $proposed = expAiLayoutChange::encode( expAiLayoutChange::createPayload( self::plan(), array(), 99 ) );
        $change = new expAiChange( array( 'id' => 5, 'datatype' => expAiLayoutChange::KIND, 'attribute_identifier' => expAiLayoutChange::KIND,
                                          'new_key' => 'abcdef0123456789', 'proposed' => $proposed, 'decision' => 'pending' ) );
        $change->setHunks( expAiLayoutChange::hunks( $preview, $proposed ) );
        $row = $change->present();
        $this->assertSame( 'layout', $row['kind'] );
        $this->assertSame( $preview, $row['hunks'][0]['layout'] );
        $this->assertFalse( $row['hunks'][0]['editable'], 'a layout is not edited in the review' );
        $this->assertSame( 'field', ( new expAiChange( array( 'datatype' => 'ezstring' ) ) )->present()['kind'] );

        $this->assertSame( 1, $change->decide( '', 'accepted', 14 ) );
        $this->assertSame( 'accepted', $change->attribute( 'decision' ) );
        $change->decide( '', 'rejected', 14 );
        $this->assertSame( 'rejected', $change->attribute( 'decision' ) );
    }
}
