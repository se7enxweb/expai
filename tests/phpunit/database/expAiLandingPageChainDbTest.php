<?php
/**
 * The chain landing_page on a throwaway database, every step answered by a fake provider (no model is called): its
 * subject is an accepted page plan, so a run starts from the objects the plan created, review and SEO go through every
 * object of the hidden tree, and the run then waits at the checkpoint with the link to the layout preview of the draft.
 * Nothing has been translated when it waits. After the checkpoint the step translate writes the translations of the
 * objects of the tree (new versions, published while the page stays hidden) and the step layout_translate those of the
 * layout draft, both through a fake translation service (no model, no web, no translation service is called).
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/../support/expaifaketranslationprovider.php';

#[Group( 'database' )]
class expAiLandingPageChainDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;
    const ALIAS = 'xtc.m';
    const PROVIDER = 'xtc';

    private ?eZUser $previousUser = null;
    private static int $counter = 0;
    private array $iniBackup = array();
    private ?array $accessExtensions = null;
    private array $queueBackup = array();

    protected function setUp(): void
    {
        parent::setUp();
        foreach ( array( 'expServiceBase', 'expLayoutsServices', 'expLayoutsCoreLayoutService', 'expLayoutsInstall', 'expQueue' ) as $class )
            if ( !class_exists( $class ) )
                $this->markTestSkipped( "needs $class (expservices, explayouts, explayouts_core, expqueue)" );
        $db = eZDB::instance();
        if ( !expLayoutsSchemaUpgrade::tableExists( $db, 'explayouts_layout' ) )
        {
            $result = expLayoutsInstall::runSqlFile( 'extension/explayouts/sql/mysql/schema.sql' );
            if ( isset( $result['error'] ) )
                $this->fail( $result['error'] );
        }
        expLayoutsSchemaUpgrade::forgetPending();
        if ( expAiSchema::missingTables( $db ) )
        {
            list( , $errors ) = expAiSchema::ensure( $db );
            $this->assertSame( array(), $errors, 'the expai tables could not be created' );
        }
        if ( expQueueSchema::missingTables( $db ) )
        {
            expQueueSchema::ensure( $db );
            $this->assertSame( array(), expQueueSchema::missingTables( $db ), 'the expqueue tables could not be created' );
        }
        eZContentLanguage::fetchByLocale( 'eng-GB', true );
        eZContentLanguage::fetchByLocale( 'ger-DE', true );
        eZContentLanguage::fetchByLocale( 'fre-FR', true );
        eZContentLanguage::expireCache();
        // expqueue belongs to the administration siteaccess of the installation; the test siteaccess activates it here
        $site = eZINI::instance();
        $this->accessExtensions = (array)$site->variable( 'ExtensionSettings', 'ActiveAccessExtensions' );
        $site->setVariable( 'ExtensionSettings', 'ActiveAccessExtensions', array_merge( $this->accessExtensions, array( 'expqueue' ) ) );
        $this->useSettings();
        $this->previousUser = eZUser::currentUser();
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
    }

    protected function tearDown(): void
    {
        expAiFakeTranslationProvider::reset();
        $ini = eZINI::instance( 'expai.ini' );
        foreach ( array_reverse( $this->iniBackup ) as $entry )
        {
            list( $group, $name, $had, $old ) = $entry;
            if ( $had )
                $ini->setVariable( $group, $name, $old );
            else
                $ini->removeSetting( $group, $name );
        }
        $this->iniBackup = array();
        $queue = eZINI::instance( 'expqueue.ini' );
        foreach ( array_reverse( $this->queueBackup ) as $entry )
        {
            list( $group, $name, $had, $old ) = $entry;
            if ( $had )
                $queue->setVariable( $group, $name, $old );
            else
                $queue->removeSetting( $group, $name );
        }
        $this->queueBackup = array();
        expQueueConfig::reset();
        if ( $this->accessExtensions !== null )
            eZINI::instance()->setVariable( 'ExtensionSettings', 'ActiveAccessExtensions', $this->accessExtensions );
        if ( $this->previousUser instanceof eZUser )
            $this->actAs( $this->previousUser );
        parent::tearDown();
    }

    /** @internal for the closure of a test: the monthly cost limit of the site */
    public function setLimit( string $value ): void
    {
        $this->set( 'Limits', 'MaxCostPerSitePerMonth', $value );
    }

    private function set( string $group, string $name, $value ): void
    {
        $ini = eZINI::instance( 'expai.ini' );
        $had = $ini->hasVariable( $group, $name );
        $this->iniBackup[] = array( $group, $name, $had, $had ? $ini->variable( $group, $name ) : null );
        $ini->setVariable( $group, $name, $value );
    }

    /** The fake provider, the writable datatypes of the package and the shipped chain landing_page with the fake model. */
    private function useSettings(): void
    {
        $shipped = eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' );
        $this->set( 'ToolSettings', 'WritableDatatypes', $shipped->variable( 'ToolSettings', 'WritableDatatypes' ) );
        $this->set( 'AISettings', 'Enabled', 'true' );
        $this->set( 'ProviderSettings', 'Providers', array( self::PROVIDER ) );
        $this->set( 'ProviderSettings', 'DefaultModel', self::ALIAS );
        $this->set( 'ProviderSettings', 'ProvidersWithoutPolicy', array( self::PROVIDER ) );
        foreach ( array( 'Type' => 'custom', 'Class' => 'expAiContentStubProvider', 'Label' => 'Stub (tests)', 'Region' => 'eu', 'Retention' => 'zdr', 'ApiKey' => 'stub-key' ) as $key => $value )
            $this->set( 'Provider_' . self::PROVIDER, $key, $value );
        foreach ( array( 'Provider' => self::PROVIDER, 'Id' => 'stub-model', 'Label' => 'Stub model', 'ToolUse' => 'native',
                         'Capabilities' => array( 'json_schema' ), 'InputPerMTok' => '1', 'OutputPerMTok' => '5' ) as $key => $value )
            $this->set( 'Model_' . self::ALIAS, $key, $value );
        foreach ( array( 'MaxCostPerSitePerMonth' => '', 'MaxCostPerUserPerDay' => '', 'MaxRequestsPerUserPerHour' => '' ) as $key => $value )
            $this->set( 'Limits', $key, $value );
        $this->set( 'Budgets', 'SiteMonthly', '' );
        $this->set( 'RequestVeto', 'Rules', array() );
        $this->set( 'ChainSettings', 'Chains', array( 'landing_page' ) );
        foreach ( $shipped->group( 'Chain_landing_page' ) as $key => $value )
            $this->set( 'Chain_landing_page', $key, $value );
        foreach ( array( 'review', 'seo', 'checkpoint', 'translate', 'layout_translate' ) as $step )
            foreach ( $shipped->group( 'ChainStep_landing_page.' . $step ) as $key => $value )
                $this->set( 'ChainStep_landing_page.' . $step, $key, $key === 'Model' ? self::ALIAS : $value );
        $this->set( 'ChainSettings', 'TranslateHandler', 'expAiChainTranslateSync' );
        // the translation service: a fake that prefixes the target's code, and no model fallback
        expAiFakeTranslationProvider::reset();
        $this->set( 'TranslationSettings', 'Provider', 'fake' );
        $this->set( 'TranslationSettings', 'Fallback', 'none' );
        foreach ( array( 'Class' => 'expAiFakeTranslationProvider', 'Label' => 'Fake MT', 'Region' => 'eu', 'Retention' => 'none', 'PricePerMChars' => '10',
                         'Languages' => array( 'de', 'en', 'fr' ) ) as $key => $value )
            $this->set( 'TranslationProvider_fake', $key, $value );
        $this->set( 'QueueSettings', 'Appliers', array( 'chain' => 'expAiChainApplier' ) );
        // the job types, classes and lanes expai registers for the queue (the test siteaccess does not load the package settings)
        $queue = eZINI::instance( 'expqueue.ini' );
        $shippedQueue = eZINI::fetchFromFile( 'extension/expai/settings/expqueue.ini.append.php' );
        foreach ( $shippedQueue->groups() as $group => $values )
            foreach ( $values as $key => $value )
            {
                $had = $queue->hasVariable( $group, $key );
                $this->queueBackup[] = array( $group, $key, $had, $had ? $queue->variable( $group, $key ) : null );
                $queue->setVariable( $group, $key, $value );
            }
        expQueueConfig::reset();
        expAiProviderHealth::reset();
        expQueue::pause( 'resource', self::PROVIDER . ':standard' );
    }

    private function actAs( eZUser $user ): void
    {
        eZContentObject::clearCache();
        eZUser::setCurrentlyLoggedInUser( $user, (int)$user->attribute( 'contentobject_id' ) );
    }

    private function location(): int
    {
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => 'Chain location ' . ++self::$counter ) ) );
        $this->assertInstanceOf( 'eZContentObject', $object );
        return (int)$object->attribute( 'main_node_id' );
    }

    /** The page, an FAQ container and five entries, as the plan of the page tree test describes it. */
    private function tree( int $parentNodeId ): array
    {
        $entries = array();
        for ( $i = 1; $i <= 5; $i++ )
            $entries[] = array( 'class' => 'folder', 'ref' => 'item:' . ( $i + 2 ), 'fields' => array( 'name' => "Question $i" ) );
        return array( 'parent_node_id' => $parentNodeId, 'language' => 'eng-GB', 'class' => 'folder', 'ref' => 'item:1',
                      'fields' => array( 'name' => 'Landing page ' . ++self::$counter ),
                      'children' => array( array( 'class' => 'folder', 'ref' => 'item:2', 'fields' => array( 'name' => 'FAQ' ), 'children' => $entries ) ) );
    }

    /** @return array the result of applying an accepted page plan: pages, layouts; and the thread */
    private function writtenPage( int $locationNodeId ): array
    {
        $thread = expAiThread::create( array( 'user_id' => (int)eZUser::currentUserID(), 'title' => 'Chain page ' . self::$counter,
                                              'run_mode' => 'write', 'review_policy' => 'staged' ) );
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        $context = new expAiToolContext( $config, $locationNodeId, $thread->conversation() );
        $context->staged = true;
        $items = array();
        for ( $i = 3; $i <= 7; $i++ )
            $items[] = array( 'object' => "item:$i" );
        $plan = array( 'plan' => 1, 'name' => 'Chain landing ' . self::$counter, 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                       'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ) ),
                                                          array( 'definition' => 'list', 'collection' => array( 'type' => 'manual', 'items' => $items ) ) ) ) );
        $payload = expAiLayoutChange::createPayload( $plan, array(), 0, $this->tree( $locationNodeId ), array() );
        $staged = ( new expAiChangeStager( $context, $thread ) )->stageLayout( $payload, expAiLayoutChange::createPreview( $plan, 0 ), 'eng-GB', 0, 0, '' );
        $change = expAiChange::fetchByID( $staged['change_ids'][0] );
        $change->decide( '', 'accepted', (int)eZUser::currentUserID() );
        $change->store();
        $thread = expAiThread::fetchByID( (int)$thread->attribute( 'id' ) );
        $result = ( new expAiChangeApplier( $thread ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $this->assertCount( 1, $result['pages'] );
        $this->assertCount( 1, $result['layouts'] );
        return array( $result, expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) );
    }

    /** The answer a step's job would have stored: a review that passes, SEO meta without issues. */
    private function answerFor( string $stepType ): array
    {
        $value = $stepType === 'review'
            ? array( 'score' => 92, 'summary' => 'Fine.', 'issues' => array(), 'checklist' => array(
                array( 'item' => 'No invented facts, figures, names or quotes', 'ok' => true ),
                array( 'item' => 'The text fits the place it has on the page', 'ok' => true ),
                array( 'item' => 'Clear structure and readable sentences', 'ok' => true ) ) )
            : array( 'fields' => new stdClass(), 'meta' => array( 'title' => 'A title', 'description' => 'A description', 'keywords' => array( 'one', 'two' ) ), 'issues' => array() );
        return array( 'value' => $value, 'text' => json_encode( $value ), 'stop_reason' => 'end_turn',
                      'tokens' => array( 'input' => 100, 'output' => 20, 'cache_write' => 0, 'cache_read' => 0 ), 'cost_micros' => 1000, 'lane' => 'standard' );
    }

    /**
     * Answers the queued step of the run until it no longer waits for a job (the fake provider's answers go through the
     * same applier a worker runs).
     * @return string[] the steps answered, in order, as "step:object"
     */
    private function drive( expAiChainEngine $engine, int $runID ): array
    {
        $answered = array();
        for ( $i = 0; $i < 40; $i++ )
        {
            $run = expAiChainRun::fetch( $runID );
            if ( $run->attribute( 'state' ) !== expAiChainRun::STATE_RUNNING )
                break;
            $row = null;
            foreach ( $run->steps() as $candidate )
                if ( $candidate->attribute( 'state' ) === 'queued' && $candidate->attribute( 'job_uuid' ) !== '' )
                    $row = $candidate;
            $this->assertNotNull( $row, 'a running run has a queued step' );
            $job = expQueue::fetch( (string)$row->attribute( 'job_uuid' ) );
            $params = $job->payloadArray()['apply_params'];
            $drafts = expAiChainPageSubject::drafts( $run );
            $answered[] = $row->attribute( 'step' ) . ':' . $drafts[(int)$params['draft']]['object_id'];
            $engine->onAnswer( $job, $this->answerFor( (string)$row->attribute( 'step_type' ) ), $params );
        }
        return $answered;
    }

    /** @return array object id => array( languages, version count ) of every object of the tree */
    private function treeState( array $objects ): array
    {
        $out = array();
        eZContentObject::clearCache();
        foreach ( $objects as $row )
        {
            $object = eZContentObject::fetch( (int)$row['object_id'] );
            $languages = array_keys( $object->allLanguages() );
            sort( $languages );
            $out[(int)$row['object_id']] = array( $languages, count( $object->versions() ) );
        }
        return $out;
    }

    public function testRunWaitsAtTheCheckpointWithTheLayoutPreviewAndTranslatesNothing(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        list( $result, $thread ) = $this->writtenPage( $this->location() );
        $page = $result['pages'][0];
        $layout = $result['layouts'][0];
        $this->assertCount( 7, $page['objects'] );
        $before = $this->treeState( $page['objects'] );

        $engine = new expAiChainEngine( new expAiConfig() );
        $run = $engine->startForPage( 'landing_page', $page, $layout, array( 'thread_id' => (int)$thread->attribute( 'id' ) ) );
        $this->assertSame( expAiChainRun::STATE_RUNNING, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( 'review', $run->attribute( 'current_step' ) );
        $this->assertSame( (int)$page['page']['object_id'], (int)$run->attribute( 'object_id' ) );

        $answered = $this->drive( $engine, (int)$run->attribute( 'id' ) );

        // review and SEO went through every object of the tree, the page first
        $objects = array_column( $page['objects'], 'object_id' );
        $this->assertSame( array_merge( array_map( function ( $id ) { return "review:$id"; }, $objects ),
                                         array_map( function ( $id ) { return "seo:$id"; }, $objects ) ), $answered );

        // the run waits for an editor at the checkpoint
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_WAITING, $run->attribute( 'state' ) );
        $this->assertSame( 'checkpoint', $run->attribute( 'current_step' ) );
        $steps = array();
        foreach ( $run->steps() as $row )
            $steps[$row->attribute( 'step' )][] = $row->attribute( 'state' );
        $this->assertSame( array_fill( 0, 7, 'done' ), $steps['review'] );
        $this->assertSame( array_fill( 0, 7, 'done' ), $steps['seo'] );
        $this->assertSame( array( 'waiting' ), $steps['checkpoint'] );
        $this->assertArrayNotHasKey( 'translate', $steps, 'the translation step has not run' );

        // the link to the layout preview of the draft: in the run and in the thread, which needs the editor
        $url = 'explayouts/layout_preview/' . (int)$layout['layout_id'] . '/';
        $data = $run->dataArray();
        $this->assertStringStartsWith( $url, $data['checkpoint']['url'] );
        $this->assertSame( $layout['preview'], $data['checkpoint']['url'] );
        $thread = expAiThread::fetchByID( (int)$thread->attribute( 'id' ) );
        $this->assertSame( 'waiting_input', $thread->attribute( 'state' ) );
        $events = array_values( array_filter( eZPersistentObject::fetchObjectList( expAiThreadEvent::definition(), null, array( 'thread_id' => (int)$thread->attribute( 'id' ), 'kind' => 'checkpoint' ) ),
                                              function ( $event ) use ( $run ) { return (int)json_decode( $event->attribute( 'payload' ), true )['run_id'] === (int)$run->attribute( 'id' ); } ) );
        $this->assertCount( 1, $events );
        $this->assertSame( $layout['preview'], json_decode( $events[0]->attribute( 'payload' ), true )['url'] );

        // no translation has been made: the objects have the languages and versions they had, the layout none
        $this->assertSame( $before, $this->treeState( $page['objects'] ) );
        $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_block_parameter_translation' );
        $this->assertSame( 0, (int)$rows[0]['n'], 'no translation row of the layout' );
    }

    /** @return array run, result: a run of the written page that waits at the checkpoint */
    private function runAtCheckpoint( expAiChainEngine $engine, array $options = array() ): array
    {
        list( $result, $thread ) = $this->writtenPage( $this->location() );
        $run = $engine->startForPage( 'landing_page', $result['pages'][0], $result['layouts'][0], array( 'thread_id' => (int)$thread->attribute( 'id' ) ) + $options );
        $this->drive( $engine, (int)$run->attribute( 'id' ) );
        return array( expAiChainRun::fetch( (int)$run->attribute( 'id' ) ), $result );
    }

    /** @return array language => the layout draft's translation status in it */
    private function layoutStatus( int $layoutId, array $languages ): array
    {
        $layout = expLayoutsLayout::fetch( $layoutId );
        $out = array();
        foreach ( $languages as $language )
            $out[$language] = expLayoutsTranslationStatus::layoutStatus( $layout, (int)$layout->attribute( 'status' ), $language )['status'];
        return $out;
    }

    private function stepRows( expAiChainRun $run, string $step ): array
    {
        return array_values( array_filter( $run->steps(), function ( $row ) use ( $step ) { return $row->attribute( 'step' ) === $step; } ) );
    }

    /** @return array object id => its languages, sorted */
    private function objectLanguages( array $objects ): array
    {
        $out = array();
        foreach ( $this->treeState( $objects ) as $id => $state )
            $out[$id] = $state[0];
        return $out;
    }

    /** Every node of the tree is still invisible and the page node itself hidden: nothing went live. */
    private function assertTreeHidden( array $result ): void
    {
        foreach ( $result['pages'][0]['objects'] as $row )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$row['node_id'] );
            $this->assertInstanceOf( 'eZContentObjectTreeNode', $node );
            $this->assertSame( 1, (int)$node->attribute( 'is_invisible' ), 'node ' . $row['node_id'] . ' stays invisible' );
        }
        $page = eZContentObjectTreeNode::fetch( (int)$result['pages'][0]['page']['node_id'] );
        $this->assertSame( 1, (int)$page->attribute( 'is_hidden' ), 'the page node stays hidden' );
    }

    /** @return string[] the target codes of the batches whose texts contain $text */
    private function batchTargetsWith( string $text ): array
    {
        $out = array();
        foreach ( expAiFakeTranslationProvider::$batches as $batch )
            foreach ( (array)$batch[0] as $sent )
                if ( strpos( (string)$sent, $text ) !== false )
                {
                    $out[] = strtolower( (string)$batch[4] );
                    break;
                }
        return $out;
    }

    /** @return string[] the texts the thread of the run got as text events */
    private function threadTexts( expAiChainRun $run ): array
    {
        $texts = array();
        $threadId = (int)expAiChainPageSubject::of( $run )['thread_id'];
        foreach ( eZPersistentObject::fetchObjectList( expAiThreadEvent::definition(), null, array( 'thread_id' => $threadId, 'kind' => 'text' ) ) as $event )
            $texts[] = (string)json_decode( $event->attribute( 'payload' ), true )['text'];
        return $texts;
    }

    /** Scenario "Translation into English and French": the objects of the tree get both translations, still hidden. */
    public function testTranslationIntoTwoLanguagesTranslatesTheObjectsOfTheTreeHidden(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $objects = $result['pages'][0]['objects'];
        $before = $this->treeState( $objects );
        $this->assertSame( array_fill_keys( array_keys( $before ), array( 'eng-GB' ) ), $this->objectLanguages( $objects ) );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );

        // every object of the tree has both translations, one new version each, with the text of the fake service
        $this->assertSame( array_fill_keys( array_keys( $before ), array( 'eng-GB', 'fre-FR', 'ger-DE' ) ), $this->objectLanguages( $objects ),
                           json_encode( array( $this->stepRows( $run, 'translate' )[0]->outputArray(), $run->dataArray()['flags'] ?? null ) ) );
        foreach ( $this->treeState( $objects ) as $id => $state )
            $this->assertSame( $before[$id][1] + 2, $state[1], "object $id: one new version per language" );
        eZContentObject::clearCache();
        $page = eZContentObject::fetch( (int)$result['pages'][0]['page']['object_id'] );
        $this->assertStringStartsWith( '[fr-FR] Landing page', (string)$page->name( false, 'fre-FR' ) );
        $this->assertStringStartsWith( '[de-DE] Landing page', (string)$page->name( false, 'ger-DE' ) );
        $this->assertSame( 'Landing page', substr( (string)$page->name( false, 'eng-GB' ), 0, 12 ), 'the main language is unchanged' );

        // nothing went live
        $this->assertTreeHidden( $result );

        // the translate row is done and priced, per language and object
        $step = $this->stepRows( $run, 'translate' );
        $this->assertCount( 1, $step );
        $this->assertSame( 'done', $step[0]->attribute( 'state' ) );
        $this->assertSame( 'fake', $step[0]->attribute( 'provider' ) );
        $this->assertGreaterThan( 0, (int)$step[0]->attribute( 'cost_micros' ) );
        $output = $step[0]->outputArray();
        foreach ( array( 'ger-DE', 'fre-FR' ) as $language )
        {
            $this->assertSame( 'written', $output['languages'][$language]['state'] );
            $this->assertSame( count( $objects ), (int)$output['languages'][$language]['written'] );
        }
        // each object was sent once per language
        $this->assertSame( array( 'de-de', 'fr-fr' ), $this->sortedTargets( $this->batchTargetsWith( 'Landing page' ) ) );
        // the layout step ran after it
        $this->assertSame( 'done', $this->stepRows( $run, 'layout_translate' )[0]->attribute( 'state' ) );
    }

    /** @return array run, result, thread events of kind handover: a run that went through the whole chain */
    private function finishedRun( array $languages = array( 'ger-DE', 'fre-FR' ) ): array
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => $languages ) );
        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $events = eZPersistentObject::fetchObjectList( expAiThreadEvent::definition(), null,
                                                       array( 'thread_id' => (int)expAiChainPageSubject::of( $run )['thread_id'], 'kind' => 'handover' ) );
        return array( $run, $result, $events );
    }

    /** Scenario "Hand-over lists the tree": the end of the chain tells the thread, the summary lists tree, previews and actions. */
    public function testTheEndOfTheChainPostsTheHandOverWithTreePreviewsAndActions(): void
    {
        list( $run, $result, $events ) = $this->finishedRun();
        $this->assertCount( 1, $events, 'one hand-over event' );
        $payload = json_decode( $events[0]->attribute( 'payload' ), true );
        $this->assertSame( (int)$run->attribute( 'id' ), (int)$payload['run_id'] );
        $this->assertSame( 7, (int)$payload['objects'] );
        $thread = expAiThread::fetchByID( (int)expAiChainPageSubject::of( $run )['thread_id'] );
        $this->assertSame( 'waiting_input', $thread->attribute( 'state' ) );

        $summary = expAiHandOver::summary( $run );
        $this->assertTrue( $summary['hidden'] );
        $this->assertSame( array_column( $result['pages'][0]['objects'], 'object_id' ), array_column( $summary['tree'], 'object_id' ) );
        $this->assertSame( 'page', $summary['tree'][0]['role'] );
        $this->assertContains( 'container', array_column( $summary['tree'], 'role' ) );
        foreach ( $summary['tree'] as $row )
        {
            $this->assertSame( 'content/edit/' . $row['object_id'], $row['edit'] );
            $this->assertSame( 'content/view/full/' . $row['node_id'], $row['preview'] );
        }
        $languages = array_column( $summary['layout']['previews'], 'language' );
        $this->assertContains( 'fre-FR', $languages );
        $this->assertContains( 'ger-DE', $languages );
        $this->assertSame( $result['layouts'][0]['preview'], $summary['layout']['previews'][0]['url'] );
        $this->assertSame( array( 'release', 'discard' ), array_column( $summary['actions'], 'action' ) );
    }

    public function testReleaseFromTheHandOverShowsThePageAndTellsTheThread(): void
    {
        list( $run, , ) = $this->finishedRun();
        $decision = expAiHandOver::decide( $run, 'release' );
        $this->assertSame( 'released', $decision['state'] );
        $this->assertFalse( expAiHandOver::summary( $run )['hidden'] );
        $this->assertSame( array(), expAiHandOver::summary( $run )['actions'], 'nothing to decide any more' );
        $this->assertContains( 'The page is released.', $this->threadTexts( $run ) );
        $thread = expAiThread::fetchByID( (int)expAiChainPageSubject::of( $run )['thread_id'] );
        $this->assertNotSame( 'waiting_input', $thread->attribute( 'state' ) );
        try
        {
            expAiHandOver::decide( $run, 'discard' );
            $this->fail( 'a released page is not discarded' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'already visible', $e->getMessage() );
        }
    }

    public function testDiscardFromTheHandOverTrashesTheTree(): void
    {
        list( $run, $result, ) = $this->finishedRun();
        $decision = expAiHandOver::decide( $run, 'discard' );
        $this->assertSame( 'discarded', $decision['state'] );
        $this->assertContains( 'The page is discarded: the tree is in the trash.', $this->threadTexts( $run ) );
        eZContentObject::clearCache();
        $page = eZContentObject::fetch( (int)$result['pages'][0]['page']['object_id'] );
        $this->assertSame( eZContentObject::STATUS_ARCHIVED, (int)$page->attribute( 'status' ), 'the page is in the trash' );
    }

    /** The accept flow starts the chain for a written page with its layout. */
    public function testTheAcceptFlowStartsTheChainForAWrittenPage(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        list( $result, $thread ) = $this->writtenPage( $this->location() );
        $started = expAiHandOver::startChains( $thread, $result, new expAiChainEngine( new expAiConfig() ) );
        $this->assertCount( 1, $started );
        $this->assertArrayHasKey( 'run_id', $started[0], json_encode( $started ) );
        $run = expAiChainRun::fetch( (int)$started[0]['run_id'] );
        $this->assertSame( 'landing_page', $run->attribute( 'chain' ) );
        $this->assertSame( (int)$thread->attribute( 'id' ), (int)expAiChainPageSubject::of( $run )['thread_id'] );
        $this->assertSame( array(), expAiHandOver::startChains( $thread, array( 'pages' => array(), 'layouts' => array() ) ) );
    }

    /** A failure that is not an expAiException while a chain starts is reported for the page; the acceptance goes on. */
    public function testAnEngineThatThrowsAnErrorDoesNotFailTheAcceptance(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        list( $result, $thread ) = $this->writtenPage( $this->location() );
        foreach ( array( new TypeError( 'bad argument' ), new RuntimeException( 'boom' ) ) as $failure )
        {
            $engine = new class( new expAiConfig(), $failure ) extends expAiChainEngine
            {
                private $failure;

                public function __construct( $config, Throwable $failure )
                {
                    parent::__construct( $config );
                    $this->failure = $failure;
                }

                public function startForPage( $chainID, array $page, array $layout, array $options = array() )
                {
                    throw $this->failure;
                }
            };
            $started = expAiHandOver::startChains( $thread, $result, $engine );
            $this->assertCount( 1, $started );
            $this->assertArrayNotHasKey( 'run_id', $started[0] );
            $this->assertNotSame( '', (string)$started[0]['error'] );
            $this->assertStringNotContainsString( $failure->getMessage(), (string)$started[0]['error'], 'the editor gets a generic text' );
        }
    }

    /** A user who may read the thread of a page (approver of a version it wrote) but does not own it may not release or discard the page. */
    public function testAReadOnlyApproverMayNotReleaseOrDiscardAPage(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        list( $result, $thread ) = $this->writtenPage( $this->location() );
        $approver = $this->userLimitedTo( array( 'eng-GB' ), array( array( 'expai', 'write', array() ), array( 'expai', 'vector', array() ),
                                                                   array( 'content', 'read', array() ), array( 'collaboration', '*', array() ) ) );
        $objectID = (int)$result['pages'][0]['page']['object_id'];
        ( new expAiDraftLog( array( 'contentobject_id' => $objectID, 'version' => 1, 'thread_id' => (int)$thread->attribute( 'id' ), 'user_id' => self::ADMIN_ID,
                                    'node_id' => (int)$result['pages'][0]['page']['node_id'], 'model' => 'unit', 'created' => time(), 'modified' => time() ) ) )->store();
        $item = eZCollaborationItem::create( 'ezapprove', self::ADMIN_ID );
        $item->setAttribute( 'data_int1', $objectID );
        $item->setAttribute( 'data_int2', 1 );
        $item->setAttribute( 'data_int3', false );
        $item->store();
        foreach ( array( array( self::ADMIN_ID, eZCollaborationItemParticipantLink::ROLE_AUTHOR ),
                         array( (int)$approver->attribute( 'contentobject_id' ), eZCollaborationItemParticipantLink::ROLE_APPROVER ) ) as $participant )
        {
            eZCollaborationItemParticipantLink::create( (int)$item->attribute( 'id' ), $participant[0], $participant[1], eZCollaborationItemParticipantLink::TYPE_USER )->store();
            eZCollaborationItemGroupLink::addItem( eZCollaborationProfile::instance( $participant[0] )->attribute( 'main_group' ), (int)$item->attribute( 'id' ), $participant[0] );
        }
        $this->actAs( $approver );
        $this->assertTrue( expAiThreadAccess::canRead( $thread ), 'the approver reads the thread' );
        $this->assertFalse( expAiThreadAccess::canWrite( $thread ), 'but does not own it' );

        $savedPost = $_POST;
        $savedMethod = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
        try
        {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $token = class_exists( 'ezxFormToken' ) ? ezxFormToken::getToken() : '';
            $call = function ( $function, $run ) use ( $thread, $token )
            {
                $_POST = array( 'thread' => $thread->attribute( 'uuid' ), 'run' => (string)$run, 'ezxform_token' => $token );
                try
                {
                    expAiVectorServerFunctions::$function( array() );
                }
                catch ( expAiException $e )
                {
                    return strtr( $e->getMessage(), $e->arguments() );
                }
                return '';
            };
            foreach ( array( 'page_release', 'page_discard' ) as $function )
                $this->assertStringContainsString( 'does not exist or you may not open it', $call( $function, 1 ), $function );
            // reading the hand-over is allowed: it gets past the thread and stops at the run
            $this->assertStringContainsString( 'This page does not exist', $call( 'handover', 0 ) );
        }
        finally
        {
            $_POST = $savedPost;
            if ( $savedMethod === null )
                unset( $_SERVER['REQUEST_METHOD'] );
            else
                $_SERVER['REQUEST_METHOD'] = $savedMethod;
        }
    }

    private function sortedTargets( array $targets ): array
    {
        sort( $targets );
        return $targets;
    }

    public function testTranslationIntoTwoLanguagesMakesTheLayoutStatusComplete(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        $this->assertSame( array( 'ger-DE' => 'missing', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'complete' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );

        // the rows carry the text of the fake service and the hash of the main text
        $layout = expLayoutsLayout::fetch( $layoutId );
        $rows = expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'fre-FR' );
        $this->assertNotEmpty( $rows );
        foreach ( $rows as $blockId => $byName )
            foreach ( $byName as $name => $row )
            {
                $this->assertStringStartsWith( '[fr-FR] ', (string)$row->attribute( 'value' ) );
                $this->assertSame( expLayoutsTranslationStatus::hashOf( expLayoutsTranslationStatus::mainValue( $blockId, $name ) ), $row->attribute( 'source_hash' ) );
            }
        $this->assertNotEmpty( expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'ger-DE' ) );

        // the step is done and priced (the objects of the tree are translated by the translate step before it)
        $step = $this->stepRows( $run, 'layout_translate' );
        $this->assertCount( 1, $step );
        $this->assertSame( 'done', $step[0]->attribute( 'state' ) );
        $this->assertSame( 'fake', $step[0]->attribute( 'provider' ) );
        $output = $step[0]->outputArray();
        $languages = array_keys( $output['languages'] );
        sort( $languages );
        $this->assertSame( array( 'fre-FR', 'ger-DE' ), $languages );
        $this->assertSame( 'complete', $output['languages']['fre-FR']['status'] );
        $this->assertSame( 'done', $this->stepRows( $run, 'translate' )[0]->attribute( 'state' ) );
        $this->assertNotEmpty( expAiFakeTranslationProvider::$batches );
    }

    /**
     * A user of its own (no groups) whose role is the layout edit policy limited to $languages, plus $extra policies
     * (array( module, function, limitations )).
     */
    private function userLimitedTo( array $languages, array $extra = array() ): eZUser
    {
        $class = eZContentClass::fetchByIdentifier( 'user' );
        if ( !$class instanceof eZContentClass )
            $this->markTestSkipped( 'needs the user class' );
        $object = $class->instantiate( self::ADMIN_ID );
        $userId = (int)$object->attribute( 'id' );
        $user = eZUser::create( $userId );
        $user->setAttribute( 'login', 'lp-' . ++self::$counter . '-' . bin2hex( random_bytes( 3 ) ) );
        $user->setAttribute( 'email', $user->attribute( 'login' ) . '@example.invalid' );
        $user->store();
        $role = eZRole::create( 'Layout languages ' . $user->attribute( 'login' ) );
        $role->store();
        $role->appendPolicy( 'explayouts', 'edit', array( 'Language' => $languages ) );
        foreach ( $extra as $policy )
            $role->appendPolicy( $policy[0], $policy[1], $policy[2] );
        $role->assignToUser( $userId );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userId );
        return eZUser::fetch( $userId );
    }

    public function testALanguageTheOwnerMayNotEditIsNeitherSentNorWritten(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        $before = $this->treeState( $result['pages'][0]['objects'] );
        // the run belongs to an editor who may edit layouts in German only, and continues in that editor's request
        $owner = $this->userLimitedTo( array( 'ger-DE' ) );
        $run->setAttribute( 'user_id', (int)$owner->attribute( 'contentobject_id' ) );
        $run->store();
        $this->actAs( $owner );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), 'not held: continuing would change nothing' );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $layout = expLayoutsLayout::fetch( $layoutId );
        $this->assertSame( array(), expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'fre-FR' ), 'nothing written in French' );

        // one batch, the German one: the French text never reached the service
        $targets = array_map( function ( $batch ) { return strtolower( (string)$batch[4] ); }, expAiFakeTranslationProvider::$batches );
        $this->assertNotEmpty( $targets );
        foreach ( $targets as $target )
            $this->assertStringStartsWith( 'de', $target, 'only German was sent' );

        $step = $this->stepRows( $run, 'layout_translate' );
        $this->assertCount( 1, $step );
        $this->assertSame( 'failed', $step[0]->attribute( 'state' ) );
        $this->assertStringContainsString( 'fre-FR', (string)$step[0]->attribute( 'note' ) );
        $output = $step[0]->outputArray();
        $this->assertSame( 'written', $output['languages']['ger-DE']['state'] );
        $this->assertSame( 'failed', $output['languages']['fre-FR']['state'] );
        $this->assertSame( 'no edit right in this language', $output['languages']['fre-FR']['error'] );
        $flags = (array)( $run->dataArray()['flags'] ?? array() );
        $this->assertContains( 'Layout translation into fre-FR was not written: no edit right in this language.', $flags );

        // the owner may edit no object of the tree: no object was sent or translated, the translate row failed, once per language flagged
        $this->assertSame( $before, $this->treeState( $result['pages'][0]['objects'] ) );
        $this->assertSame( array(), $this->batchTargetsWith( 'Landing page' ) );
        $translate = $this->stepRows( $run, 'translate' )[0];
        $this->assertSame( 'failed', $translate->attribute( 'state' ) );
        $count = count( $result['pages'][0]['objects'] );
        foreach ( array( 'ger-DE', 'fre-FR' ) as $language )
        {
            $this->assertSame( 'failed', $translate->outputArray()['languages'][$language]['state'] );
            $this->assertContains( "Translation of the page into $language was not written for $count objects: no edit right in this language.", $flags );
        }
    }

    /** Who is checked: the owner, even when an editor with every language continues the run. */
    public function testAnAdminApprovingDoesNotLendTheOwnerALanguage(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        $before = $this->treeState( $result['pages'][0]['objects'] );
        $owner = $this->userLimitedTo( array( 'ger-DE' ) );
        $run->setAttribute( 'user_id', (int)$owner->attribute( 'contentobject_id' ) );
        $run->store();
        // the admin (every language) approves in this request
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $layout = expLayoutsLayout::fetch( $layoutId );
        $this->assertSame( array(), expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'fre-FR' ), 'nothing written in French' );
        $this->assertNotEmpty( expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'ger-DE' ) );
        $targets = array_map( function ( $batch ) { return strtolower( (string)$batch[4] ); }, expAiFakeTranslationProvider::$batches );
        $this->assertNotEmpty( $targets );
        foreach ( $targets as $target )
            $this->assertStringStartsWith( 'de', $target, 'only German was sent' );
        $output = $this->stepRows( $run, 'layout_translate' )[0]->outputArray();
        $this->assertSame( 'written', $output['languages']['ger-DE']['state'] );
        $this->assertSame( 'no edit right in this language', $output['languages']['fre-FR']['error'] );
        // the owner may edit no object of the tree: the admin's rights do not translate them either
        $this->assertSame( $before, $this->treeState( $result['pages'][0]['objects'] ) );
        $this->assertSame( array(), $this->batchTargetsWith( 'Landing page' ) );
        $this->assertSame( 'failed', $this->stepRows( $run, 'translate' )[0]->attribute( 'state' ) );
    }

    /** Who is checked: also the editor who continues the run, when that editor is not the owner. */
    public function testAnEditorLimitedToGermanApprovingARunOfAnAdminDoesNotTranslateIntoFrench(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        $this->assertSame( self::ADMIN_ID, (int)$run->attribute( 'user_id' ), 'the run belongs to the admin' );
        // a second editor who may act on the run (expai/chain, edit of the page) but edit layouts in German only, and
        // content in the main language and German only
        $editor = $this->userLimitedTo( array( 'ger-DE' ), array( array( 'expai', 'chain', array() ), array( 'content', 'read', array() ),
            array( 'content', 'edit', array( 'Language' => array( 'eng-GB', 'ger-DE' ) ) ) ) );
        $this->assertTrue( expAiChainPolicy::mayAct( $run, $editor ), 'the editor may act on the run' );
        $this->actAs( $editor );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $layout = expLayoutsLayout::fetch( $layoutId );
        $this->assertSame( array(), expLayoutsBlockParameterTranslation::fetchByLayout( $layoutId, (int)$layout->attribute( 'status' ), 'fre-FR' ), 'nothing written in French' );
        $targets = array_map( function ( $batch ) { return strtolower( (string)$batch[4] ); }, expAiFakeTranslationProvider::$batches );
        $this->assertNotEmpty( $targets );
        foreach ( $targets as $target )
            $this->assertStringStartsWith( 'de', $target, 'only German was sent' );
        $step = $this->stepRows( $run, 'layout_translate' )[0];
        $this->assertSame( 'failed', $step->attribute( 'state' ), 'refused for good, not held' );
        $output = $step->outputArray();
        $this->assertSame( 'written', $output['languages']['ger-DE']['state'] );
        $this->assertSame( 'no edit right in this language', $output['languages']['fre-FR']['error'] );

        // the objects: German written by the editor, French refused although the owner (the admin) may edit it
        $objects = $result['pages'][0]['objects'];
        $this->assertSame( array_fill_keys( array_column( $objects, 'object_id' ), array( 'eng-GB', 'ger-DE' ) ), $this->objectLanguages( $objects ) );
        $translate = $this->stepRows( $run, 'translate' )[0];
        $this->assertSame( 'failed', $translate->attribute( 'state' ) );
        $this->assertSame( 'written', $translate->outputArray()['languages']['ger-DE']['state'] );
        $this->assertSame( 'failed', $translate->outputArray()['languages']['fre-FR']['state'] );
        $this->assertTreeHidden( $result );
    }

    public function testWithoutAServiceTheRunIsHeldWritesNothingAndContinuesWhenOneIsThere(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        $before = $this->treeState( $result['pages'][0]['objects'] );
        // no service takes the pair: the step holds the run (the translation service rules, [TranslationSettings])
        $this->set( 'TranslationSettings', 'Provider', 'none' );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ) );
        $this->assertStringContainsString( 'No translation service', (string)$run->attribute( 'last_error' ) );
        // the objects are translated first: that step holds, the layout step has not started
        $this->assertSame( array( 'held' ), array_map( function ( $row ) { return $row->attribute( 'state' ); }, $this->stepRows( $run, 'translate' ) ) );
        $this->assertSame( array(), $this->stepRows( $run, 'layout_translate' ) );
        $this->assertSame( array( 'ger-DE' => 'missing', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $this->assertSame( array(), expAiFakeTranslationProvider::$batches, 'nothing was sent' );
        $this->assertSame( $before, $this->treeState( $result['pages'][0]['objects'] ) );
        $this->assertCount( 1, $this->threadTexts( $run ) );
        $this->assertStringContainsString( 'No translation service', $this->threadTexts( $run )[0] );

        // the service is there again: the run continues with the same step and ends
        $this->set( 'TranslationSettings', 'Provider', 'fake' );
        $engine->resume( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'complete' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $this->assertCount( 1, $this->stepRows( $run, 'translate' ) );
        $this->assertSame( 'done', $this->stepRows( $run, 'translate' )[0]->attribute( 'state' ) );
        $this->assertCount( 1, $this->stepRows( $run, 'layout_translate' ) );
        $objects = $result['pages'][0]['objects'];
        $this->assertSame( array_fill_keys( array_column( $objects, 'object_id' ), array( 'eng-GB', 'fre-FR', 'ger-DE' ) ), $this->objectLanguages( $objects ) );
    }

    public function testMonthlyLimitReachedDuringTranslationHoldsTheRunKeepsWhatIsWrittenAndNamesTheMissingLanguage(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        // the monthly limit of the site is reached by the first language of the layout (the objects are translated before)
        $self = $this;
        expAiFakeTranslationProvider::$answer = function ( array $texts, string $format ) use ( $self ) {
            if ( in_array( 'Welcome', $texts, true ) )
                $self->setLimit( '0.0000001' );
            return array_map( function ( $text ) { return '[x] ' . $text; }, $texts );
        };

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ), 'held, not failed' );
        $this->assertStringContainsString( 'limit', (string)$run->attribute( 'last_error' ) );
        $status = $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) );
        $done = array_keys( array_filter( $status, function ( $s ) { return $s === 'complete'; } ) );
        $missing = array_keys( array_filter( $status, function ( $s ) { return $s === 'missing'; } ) );
        $this->assertCount( 1, $done, 'the language written before the limit is kept' );
        $this->assertCount( 1, $missing );
        $this->assertSame( array( 'held' ), array_map( function ( $row ) { return $row->attribute( 'state' ); }, $this->stepRows( $run, 'layout_translate' ) ) );
        $objects = $result['pages'][0]['objects'];
        $this->assertSame( array_fill_keys( array_column( $objects, 'object_id' ), array( 'eng-GB', 'fre-FR', 'ger-DE' ) ), $this->objectLanguages( $objects ),
                           'the object translations written before stay' );
        $this->assertTreeHidden( $result );

        // the thread says which language is missing
        $texts = $this->threadTexts( $run );
        $this->assertCount( 1, $texts );
        $this->assertStringContainsString( 'still missing: ' . $missing[0] . '.', $texts[0] );
        $this->assertStringNotContainsString( $done[0] . '.', $texts[0] );

        // the limit is lifted: the run continues with the missing language only
        $this->setLimit( '' );
        expAiFakeTranslationProvider::$answer = null;
        $sent = count( expAiFakeTranslationProvider::$batches );
        $engine->resume( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'complete' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $this->assertSame( $sent + 1, count( expAiFakeTranslationProvider::$batches ), 'the written language was not paid twice' );
    }

    /** Scenario "Monthly limit reached during translation", reached while the objects of the tree are translated. */
    public function testMonthlyLimitReachedDuringTheObjectTranslationKeepsWhatIsWrittenHiddenAndNamesTheMissingLanguages(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'ger-DE', 'fre-FR' ) ) );
        $objects = $result['pages'][0]['objects'];
        $layoutId = (int)$result['layouts'][0]['layout_id'];
        // the first object's first translation reaches the monthly limit of the site
        $self = $this;
        expAiFakeTranslationProvider::$answer = function ( array $texts, string $format ) use ( $self ) {
            $self->setLimit( '0.0000001' );
            return array_map( function ( $text ) { return '[x] ' . $text; }, $texts );
        };

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ), 'held, not failed' );
        $this->assertStringContainsString( 'limit', (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array( 'held' ), array_map( function ( $row ) { return $row->attribute( 'state' ); }, $this->stepRows( $run, 'translate' ) ) );
        $this->assertSame( array(), $this->stepRows( $run, 'layout_translate' ), 'the layout waits for the objects' );
        $this->assertSame( array( 'ger-DE' => 'missing', 'fre-FR' => 'missing' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );

        // the one translation written before the limit is kept, still hidden
        $translated = array_filter( $this->objectLanguages( $objects ), function ( $languages ) { return count( $languages ) > 1; } );
        $this->assertCount( 1, $translated );
        $this->assertSame( (int)$result['pages'][0]['page']['object_id'], (int)key( $translated ), 'the page object comes first' );
        $this->assertCount( 2, current( $translated ) );
        $this->assertTreeHidden( $result );

        // the thread names both languages as missing (the first is not complete for the other objects)
        $texts = $this->threadTexts( $run );
        $this->assertCount( 1, $texts );
        $this->assertStringContainsString( 'limit', $texts[0] );
        $this->assertStringContainsString( 'ger-DE', $texts[0] );
        $this->assertStringContainsString( 'fre-FR', $texts[0] );

        // the limit is lifted: the run continues, the written translation is not sent again
        $this->setLimit( '' );
        expAiFakeTranslationProvider::$answer = null;
        $engine->resume( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array_fill_keys( array_column( $objects, 'object_id' ), array( 'eng-GB', 'fre-FR', 'ger-DE' ) ), $this->objectLanguages( $objects ) );
        $this->assertSame( array( 'ger-DE' => 'complete', 'fre-FR' => 'complete' ), $this->layoutStatus( $layoutId, array( 'ger-DE', 'fre-FR' ) ) );
        $pageTargets = $this->batchTargetsWith( 'Landing page' );
        $this->assertCount( 2, $pageTargets, 'the page object was sent once per language' );
        $this->assertTreeHidden( $result );
    }

    public function testWithoutThePageObjectNothingIsTranslated(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'fre-FR' ) ) );
        // the data policy is decided on the page object: without it the step holds instead of sending the text
        $run->setAttribute( 'object_id', 2147483000 );
        $run->store();

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ) );
        $this->assertStringContainsString( 'page object', (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array(), expAiFakeTranslationProvider::$batches, 'nothing was sent' );
        $this->assertSame( array( 'fre-FR' => 'missing' ), $this->layoutStatus( (int)$result['layouts'][0]['layout_id'], array( 'fre-FR' ) ) );
    }

    public function testTheDataPolicyKeepsThePageAwayFromAServiceInAnotherRegion(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'fre-FR' ) ) );
        $this->set( 'DataPolicy', 'DefaultRegions', array( 'us' ) );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ) );
        $this->assertStringContainsString( 'data policy', (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array(), expAiFakeTranslationProvider::$batches, 'the text never reached the service' );
        // Scenario "Data policy forbids a provider": the step pauses and the thread names the policy
        $this->assertSame( 'held', $this->stepRows( $run, 'translate' )[0]->attribute( 'state' ) );
        $texts = $this->threadTexts( $run );
        $this->assertCount( 1, $texts );
        $this->assertStringContainsString( 'data policy', $texts[0] );
        $this->assertSame( array( 'fre-FR' => 'missing' ), $this->layoutStatus( (int)$result['layouts'][0]['layout_id'], array( 'fre-FR' ) ) );
    }

    public function testTheRunBudgetHoldsTheStepBeforeAnyTextIsSent(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine, array( 'languages' => array( 'fre-FR' ) ) );
        // the run has spent more than the cap allows for anything more
        $run->setAttribute( 'cost_micros', 3000000 );
        $run->touch();
        $this->set( 'TranslationProvider_fake', 'PricePerMChars', '1000000' );

        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_HELD, $run->attribute( 'state' ) );
        $this->assertStringContainsString( 'run budget', (string)$run->attribute( 'last_error' ) );
        $this->assertSame( array(), expAiFakeTranslationProvider::$batches );
        $this->assertSame( array( 'fre-FR' => 'missing' ), $this->layoutStatus( (int)$result['layouts'][0]['layout_id'], array( 'fre-FR' ) ) );
    }

    public function testWithoutPlannedLanguagesTheObjectsGetEveryOtherContentLanguageAndNoChangesCanBeRequested(): void
    {
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $engine = new expAiChainEngine( new expAiConfig() );
        list( $run, $result ) = $this->runAtCheckpoint( $engine );
        $engine->approve( $run );
        $run = expAiChainRun::fetch( (int)$run->attribute( 'id' ) );
        $this->assertSame( expAiChainRun::STATE_DONE, $run->attribute( 'state' ), (string)$run->attribute( 'last_error' ) );
        $translate = $this->stepRows( $run, 'translate' );
        $this->assertCount( 1, $translate );
        $this->assertSame( 'done', $translate[0]->attribute( 'state' ) );
        $languages = eZContentLanguage::fetchLocaleList();
        sort( $languages );
        $objects = $result['pages'][0]['objects'];
        $this->assertSame( array_fill_keys( array_column( $objects, 'object_id' ), $languages ), $this->objectLanguages( $objects ) );
        $this->assertTreeHidden( $result );
        $this->expectException( expAiException::class );
        $engine->requestChanges( $run, 'Change something' );
    }

    public function testAChainOfAPagePlanIsNotStartedFromABrief(): void
    {
        $engine = new expAiChainEngine( new expAiConfig() );
        try
        {
            $engine->start( 'landing_page', $this->location(), 'A brief' );
            $this->fail( 'a brief must be refused' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'accepted page plan', $e->getMessage() );
        }
        $this->assertArrayNotHasKey( 'landing_page', expAiChain::available( eZUser::fetch( self::ADMIN_ID ), new expAiConfig() ), 'not offered in the panel' );
    }
}
