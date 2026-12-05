<?php
/**
 * The feature set ai (classes/api/expaiapioperations.php): complete descriptors pointing at their schemas, every
 * operation internal and behind an expai policy, a model answered without its settings, usage summed per model with
 * an unknown cost staying unknown. Runs without the kernel (the interface is stubbed when it is not there):
 *   php extension/expai/tests/expaiapioperations_test.php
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
require dirname( __DIR__ ) . '/classes/api/expaiapioperations.php';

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

$provider = new expAiApiOperations();
$operations = $provider->operations();
$schemas = $provider->schemas();
$check( 'the set is ai', $provider->set(), 'ai' );
$check( 'six operations', array_column( $operations, 'id' ), array( 'ai.models', 'ai.usage', 'ai.status', 'ai.fieldActions', 'ai.fieldAction', 'ai.fill' ) );
$check( 'all internal, behind an expai policy',
        count( array_filter( $operations, function ( $o ) { return !empty( $o['internal'] ) && $o['policy'][0] === 'expai'; } ) ), 6 );
$byId = array_column( $operations, null, 'id' );
$check( 'the reads are GET, the generations POST mutations with the edit scope and expai/write',
        array_map( function ( $o ) { return array( $o['http'][0], $o['kind'] ?? 'query', $o['scope'] ?? '', $o['policy'][1] ); }, array( $byId['ai.fieldActions'], $byId['ai.fieldAction'], $byId['ai.fill'] ) ),
        array( array( 'GET', 'query', '', 'write' ), array( 'POST', 'mutation', 'edit', 'write' ), array( 'POST', 'mutation', 'edit', 'write' ) ) );
$check( 'the generations work on a draft by object, version (and field)',
        array( $byId['ai.fieldAction']['http'][1], $byId['ai.fill']['http'][1] ),
        array( '/drafts/{objectId}/{version}/fields/{attributeId}/action', '/drafts/{objectId}/{version}/fill' ) );
$check( 'the provider version is 2', $provider->version(), '2' );
$check( 'schemas named Ai*', count( array_filter( array_keys( $schemas ), function ( $n ) { return strpos( $n, 'Ai' ) === 0; } ) ), count( $schemas ) );
$refs = array();
array_walk_recursive( $operations, function ( $v, $k ) use ( &$refs ) { if ( $k === '$ref' ) $refs[] = $v; } );
array_walk_recursive( $schemas, function ( $v, $k ) use ( &$refs ) { if ( $k === '$ref' ) $refs[] = $v; } );
$check( 'every $ref names a schema of the set',
        array_values( array_filter( array_unique( $refs ), function ( $r ) use ( $schemas ) { return !isset( $schemas[substr( $r, 21 )] ); } ) ), array() );

$model = expAiApiOperations::modelAnswer( 'anthropic.sonnet', array( 'provider' => 'anthropic', 'label' => 'Sonnet', 'capabilities' => array( 'vision', 'secret-thing' ),
    'context_tokens' => 200000, 'max_output' => 0, 'prices' => array( 'input' => 3, 'output' => '15' ), 'price_currency' => '',
    'settings' => array( 'Id' => 'claude-x', 'ApiKey' => 'sk-NEVER' ), 'slow' => false ), true, true, false, 'EUR' );
$check( 'a model has no settings or key', strpos( json_encode( $model ), 'NEVER' ), false );
$check( 'only known capabilities', $model['capabilities'], array( 'vision' ) );
$check( 'prices in the site currency', $model['prices'], array( 'currency' => 'EUR', 'inputPerMTok' => 3.0, 'outputPerMTok' => 15.0 ) );
$check( 'no max output is null', $model['maxOutput'], null );
$check( 'no prices is null', expAiApiOperations::modelAnswer( 'local.x', array( 'provider' => 'local' ), true, false, true, 'EUR' )['prices'], null );

$usage = expAiApiOperations::usageOf( array(
    array( 'model' => 'a', 'input' => 100, 'output' => 10, 'cost' => 0.5 ),
    array( 'model' => 'b', 'input' => 5, 'output' => 5, 'cost' => null ),
    array( 'model' => 'a', 'input' => 50, 'output' => 20, 'cost' => 0.25 ),
), 0, 86400, 'USD' );
$check( 'totals', array( $usage['requests'], $usage['inputTokens'], $usage['outputTokens'] ), array( 3, 155, 35 ) );
$check( 'an unknown cost makes the total unknown', $usage['cost'], null );
$check( 'per model, most requests first', array_column( $usage['models'], 'model' ), array( 'a', 'b' ) );
$check( 'the cost of a model with prices', $usage['models'][0]['cost'], 0.75 );
$check( 'a fallback without its labels and notice', expAiApiOperations::fallbackAnswer( array( 'requested' => 'a.x', 'requested_label' => 'X', 'used' => 'b.y', 'used_label' => 'Y', 'reason' => 'busy', 'notice' => 'n' ) ),
        array( 'requested' => 'a.x', 'used' => 'b.y', 'reason' => 'busy' ) );
$check( 'no fallback is null', expAiApiOperations::fallbackAnswer( null ), null );
$check( 'the usage row of a record', array( expAiApiOperations::usageId( array( 'usage_id' => 12, 'log' => 'expai/log/(request)/12' ) ), expAiApiOperations::usageId( null ) ), array( 12, null ) );
$fill = expAiApiOperations::fillAnswer( array( 'fields' => array( array( 'identifier' => 'title', 'attribute_id' => 5, 'datatype' => 'ezstring', 'value' => 'T' ),
                                                                  array( 'identifier' => 'secret_note', 'attribute_id' => 6, 'datatype' => 'eztext', 'value' => 'S' ) ),
                                               'kept' => array( array( 'identifier' => 'intro', 'name' => 'Intro' ), array( 'identifier' => 'secret_note', 'name' => 'Secret' ) ),
                                               'note' => 'ok', 'fallback' => null, 'record' => array( 'usage_id' => 3 ) ),
                                        function ( $identifier ) { return $identifier !== 'secret_note'; } );
$check( 'fill answers only the fields the API may show', array( array_column( $fill['fields'], 'identifier' ), array_column( $fill['kept'], 'identifier' ), $fill['usageId'] ),
        array( array( 'title' ), array( 'intro' ), 3 ) );
$check( 'no rows: zero', expAiApiOperations::usageOf( array(), 0, 1, 'USD' )['cost'], 0.0 );

echo ( $failures ? "FAIL $failures of $checks checks\n" : "PASS $checks checks\n" );
exit( $failures ? 1 : 0 );
