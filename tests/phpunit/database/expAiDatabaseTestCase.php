<?php
/**
 * File containing the expAiDatabaseTestCase class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Base of the expai tests that write to a database: the throwaway database of ezpDatabaseTestCase, run as an
 * installation that has expqueue and expai active. Nothing is written to the database of a site.
 *
 * The test siteaccess need not activate the extensions. Without them their settings and listeners are not read and
 * the database lacks their tables, so the extensions are loaded before the database is chosen (loading one re-reads
 * every settings file, which parent::setUp() then points to the throwaway database again), and the expai tables are
 * created in it.
 */
abstract class expAiDatabaseTestCase extends ezpDatabaseTestCase
{
    /** Loaded in this order: expai reads the settings of expqueue. */
    const EXTENSIONS = array( 'expqueue', 'expai' );

    protected function setUp(): void
    {
        self::activateExtensions();
        parent::setUp();
        $db = eZDB::instance();
        list( , $errors ) = expAiSchema::ensure( $db );
        if ( $errors )
            self::fail( 'the expai tables could not be made in the test database: ' . implode( '; ', $errors ) );
    }

    /**
     * Activates the extensions for the rest of the run and registers their kernel event listeners.
     */
    public static function activateExtensions()
    {
        $loaded = false;
        foreach ( self::EXTENSIONS as $extension )
            $loaded = ezpExtensionHelper::load( $extension ) || $loaded;
        if ( !$loaded )
            return;
        // the listeners were read from the settings before the extensions were active
        ezpEvent::resetInstance();
        ezpEvent::getInstance()->registerEventListeners();
    }

    /** An approval workflow before content/publish for every section and version; the approver is $approverID. */
    protected function approvalWorkflow( $approverID )
    {
        $workflow = eZWorkflow::create( $approverID );
        $workflow->setAttribute( 'name', 'expai review accept approval' );
        $workflow->store();
        $workflowID = (int) $workflow->attribute( 'id' );
        $link = eZWorkflowGroupLink::create( $workflowID, $workflow->attribute( 'version' ), 1, 'Standard' );
        $link->store();
        $event = eZWorkflowEvent::create( $workflowID, 'event_ezapprove' );
        $event->eventType()->initializeEvent( $event );
        $event->setAttribute( 'data_text1', '-1' );
        $event->setAttribute( 'data_int2', 0 );
        $event->setAttribute( 'data_int3', eZApproveType::VERSION_OPTION_ALL );
        $event->setAttribute( 'data_text3', (string) $approverID );
        $event->store();
        $events = array( $event );
        $workflow->store( $events );
        eZWorkflowGroupLink::removeWorkflowMembers( $workflowID, 0 );
        foreach ( eZWorkflowGroupLink::fetchGroupList( $workflowID, 1 ) as $group )
        {
            $group->setAttribute( 'workflow_version', 0 );
            $group->store();
        }
        eZWorkflowGroupLink::removeWorkflowMembers( $workflowID, 1 );
        eZWorkflow::removeEvents( false, $workflowID, 0 );
        $workflow->setVersion( 0, $events );
        $workflow->adjustEventPlacements( $events );
        $workflow->storeDefined( $events );
        $workflow->cleanupWorkFlowProcess();
        $workflow->store( $events );
        eZTrigger::createNew( 'content', 'publish', 'b', $workflowID );
        return $workflow;
    }
}
