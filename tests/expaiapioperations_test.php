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
$check( 'three operations', array_column( $operations, 'id' ), array( 'ai.models', 'ai.usage', 'ai.status' ) );
$check( 'all internal, GET, behind an expai policy',
        count( array_filter( $operations, function ( $o ) { return !empty( $o['internal'] ) && $o['http'][0] === 'GET' && $o['policy'][0] === 'expai'; } ) ), 3 );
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
$check( 'no rows: zero', expAiApiOperations::usageOf( array(), 0, 1, 'USD' )['cost'], 0.0 );

echo ( $failures ? "FAIL $failures of $checks checks\n" : "PASS $checks checks\n" );
exit( $failures ? 1 : 0 );
