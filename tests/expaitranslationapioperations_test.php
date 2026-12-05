<?php
/**
 * The feature set translation (classes/api/expaitranslationapioperations.php): three internal operations behind the
 * expai policies, the writes also behind expai/write, schemas named Translation*, the two event kinds bound to the
 * object, and a language answered from the sync's status row with states, codes and numbers only (no text of the
 * content, a cut error, an unknown state as unchecked, the draft version only while it is a draft). Runs without the
 * kernel (the interface is stubbed when it is not there):
 *   php extension/expai/tests/expaitranslationapioperations_test.php
 * It prints one line per check and ends with PASS or FAIL (exit code 0 or 1).
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

if ( !interface_exists( 'expApiOperationProvider' ) )
{
    interface expApiOperationProvider
    {
    }
}
require dirname( __DIR__ ) . '/classes/api/expaitranslationapioperations.php';

$failures = 0;
$checks = 0;
$check = function ( $label, $actual, $expected ) use ( &$failures, &$checks )
{
    ++$checks;
    $ok = $actual === $expected;
    if ( !$ok )
        ++$failures;
    echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . ( $ok ? '' : ' => ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' ) . "\n";
};

$provider = new expAiTranslationApiOperations();
$operations = $provider->operations();
$schemas = $provider->schemas();
$byId = array_column( $operations, null, 'id' );
$check( 'the set is translation', $provider->set(), 'translation' );
$check( 'three operations', array_keys( $byId ), array( 'translation.status', 'translation.request', 'translation.skip' ) );
$check( 'all internal, behind an expai policy',
        count( array_filter( $operations, function ( $o ) { return !empty( $o['internal'] ) && $o['policy'][0] === 'expai'; } ) ), 3 );
$check( 'status reads with expai/write', array( $byId['translation.status']['http'][0], $byId['translation.status']['policy'][1] ), array( 'GET', 'write' ) );
$check( 'request and skip are mutations, need expai/translation_sync, the edit scope and an access check',
        array_map( function ( $o ) { return array( $o['kind'], $o['http'][0], $o['policy'][1], $o['scope'], is_callable( $o['access'] ) ); },
                   array( $byId['translation.request'], $byId['translation.skip'] ) ),
        array( array( 'mutation', 'POST', 'translation_sync', 'edit', true ), array( 'mutation', 'POST', 'translation_sync', 'edit', true ) ) );
$check( 'the request emits requested and ready', $byId['translation.request']['events'], array( 'translation.requested', 'translation.ready' ) );
$check( 'schemas named Translation*', count( array_filter( array_keys( $schemas ), function ( $n ) { return strpos( $n, 'Translation' ) === 0; } ) ), count( $schemas ) );
$refs = array();
array_walk_recursive( $operations, function ( $v, $k ) use ( &$refs ) { if ( $k === '$ref' ) $refs[] = $v; } );
array_walk_recursive( $schemas, function ( $v, $k ) use ( &$refs ) { if ( $k === '$ref' ) $refs[] = $v; } );
$check( 'every $ref names a schema of the set',
        array_values( array_filter( array_unique( $refs ), function ( $r ) use ( $schemas ) { return !isset( $schemas[substr( $r, 21 )] ); } ) ), array() );
$check( 'every required property is described',
        array_values( array_filter( $schemas, function ( $s ) { return array_diff( $s['required'], array_keys( $s['properties'] ) ) !== array(); } ) ), array() );

$kinds = $provider->eventKinds();
$check( 'two event kinds, bound to the object, policy expai/write',
        array_map( function ( $k ) { return array( $k['object'], $k['policy'] ); }, $kinds ),
        array( 'translation.requested' => array( true, array( 'expai', 'write' ) ), 'translation.ready' => array( true, array( 'expai', 'write' ) ) ) );
$check( 'the event fields are the declared ones',
        array_keys( expAiTranslationApiOperations::eventFields( 'ger-DE', 'eng-GB', 'patch', 'u1', 'queued' ) ), array_keys( $kinds['translation.ready']['fields'] ) );

$row = array( 'name' => 'German', 'state' => 'queued', 'decision' => 'patch', 'mode' => 'patch', 'reason' => str_repeat( 'x', 400 ), 'stale' => false,
              'change_ratio' => 0.126, 'units' => 4, 'estimate' => '0.01 USD', 'provider' => 'deepl', 'provider_kind' => 'mt', 'from_version' => 3, 'to_version' => 5,
              'job_uuid' => 'a1b2', 'job_state' => 'ready', 'draft_version' => 7, 'error' => '',
              // what the answer never carries
              'texts' => array( 'Secret body text' ), 'request' => array( 'prompt' => 'Translate ...' ), 'apply_params' => array( 'object_id' => 1 ) );
$answer = expAiTranslationApiOperations::languageAnswer( 'ger-DE', $row, true );
$check( 'the answer has exactly the schema\'s properties', array_keys( $answer ), array_keys( $schemas['TranslationLanguage']['properties'] ) );
$check( 'a queued patch', array( $answer['state'], $answer['mode'], $answer['changeRatio'], $answer['jobId'], $answer['provider'] ), array( 'queued', 'patch', 13, 'a1b2', 'deepl' ) );
$check( 'no draft version while not a draft', $answer['draftVersion'], null );
$check( 'the reason is cut to 300', strlen( $answer['reason'] ), 300 );
$check( 'no text, prompt or job parameters in the answer', strpos( json_encode( $answer ), 'Secret' ) === false && strpos( json_encode( $answer ), 'prompt' ) === false, true );
$draft = expAiTranslationApiOperations::languageAnswer( 'fre-FR', array( 'state' => 'draft', 'draft_version' => 9 ), false );
$check( 'a draft names its version', array( $draft['state'], $draft['draftVersion'], $draft['canEdit'], $draft['jobId'], $draft['changeRatio'] ), array( 'draft', 9, false, null, null ) );
$check( 'an unknown state is unchecked', expAiTranslationApiOperations::languageAnswer( 'x', array( 'state' => 'weird' ), false )['state'], 'unchecked' );
$check( 'no user has nothing', expAiTranslationApiOperations::userHas( null, 'write' ), false );

echo "\n" . ( $failures ? "FAIL: $failures of $checks checks\n" : "PASS: $checks checks\n" );
exit( $failures ? 1 : 0 );
