<?php
/**
 * The feature set ai (doc/ai-api.md) of the Exponential API contract: Exponential Intelligence for front ends and
 * dashboards. This first part reads; generation follows behind the same gate, limits, budgets and usage log as the
 * edit form.
 *
 *   GET /api/content/v1/ai/models   aiModels   the models the requester may use (expai/model_use, its Provider limitation)
 *   GET /api/content/v1/ai/usage    aiUsage    the requester's own requests, tokens and cost this month (expai/write)
 *   GET /api/content/v1/ai/status   aiStatus   switched on, configured, providers ready, the site budget (expai/settings)
 *
 * Never a key, a provider address or a setting value: a model is answered by its alias, label, provider and what it
 * can do. Only on an Exponential kernel with the operation catalogue (the interface expApiOperationProvider); elsewhere
 * this file defines nothing. Off until a siteaccess sets rest.ini [ApiOperationSettings] EnabledSetList[]=ai.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

if ( interface_exists( 'expApiOperationProvider' ) )
{

class expAiApiOperations implements expApiOperationProvider
{
    /** The capabilities a model may list in the answer (others are left out). */
    const CAPABILITIES = array( 'json_schema', 'tool_choice_none', 'prompt_cache', 'vision', 'tools', 'streaming', 'reasoning' );

    public function set()
    {
        return 'ai';
    }

    public function description()
    {
        return 'Exponential Intelligence: the models a requester may use, the own usage and cost, the state and budget.';
    }

    public function version()
    {
        return '1';
    }

    public function isAvailable()
    {
        return class_exists( 'expAiConfig' ) && class_exists( 'expAiProviderRegistry' );
    }

    public function schemas()
    {
        $string = array( 'type' => 'string' );
        $int = array( 'type' => 'integer' );
        $nullableInt = array( 'type' => array( 'integer', 'null' ) );
        $nullableNumber = array( 'type' => array( 'number', 'null' ) );
        return array(
            'AiModel' => array( 'type' => 'object',
                                'required' => array( 'alias', 'label', 'provider', 'ready', 'default', 'local', 'slow', 'capabilities', 'contextTokens', 'maxOutput', 'prices' ),
                                'properties' => array(
                                    'alias' => array( 'type' => 'string', 'description' => '<provider>.<name>: what a request names.' ),
                                    'label' => $string, 'provider' => $string,
                                    'ready' => array( 'type' => 'boolean', 'description' => 'Its provider has a key, or needs none.' ),
                                    'default' => array( 'type' => 'boolean' ),
                                    'local' => array( 'type' => 'boolean', 'description' => 'Runs on a server of the site (no data leaves).' ),
                                    'slow' => array( 'type' => 'boolean' ),
                                    'capabilities' => array( 'type' => 'array', 'items' => $string ),
                                    'contextTokens' => $nullableInt, 'maxOutput' => $nullableInt,
                                    'prices' => array( 'oneOf' => array( array( '$ref' => '#/components/schemas/AiPrices' ), array( 'type' => 'null' ) ) ),
                                ) ),
            'AiPrices' => array( 'type' => 'object', 'required' => array( 'currency', 'inputPerMTok', 'outputPerMTok' ),
                                 'properties' => array( 'currency' => $string, 'inputPerMTok' => $nullableNumber, 'outputPerMTok' => $nullableNumber ) ),
            'AiModels' => array( 'type' => 'object', 'required' => array( 'enabled', 'items' ),
                                 'properties' => array( 'enabled' => array( 'type' => 'boolean', 'description' => 'The assistant is switched on for this siteaccess.' ),
                                                        'items' => array( 'type' => 'array', 'items' => array( '$ref' => '#/components/schemas/AiModel' ) ) ) ),
            'AiUsageModel' => array( 'type' => 'object', 'required' => array( 'model', 'requests', 'inputTokens', 'outputTokens', 'cost' ),
                                     'properties' => array( 'model' => $string, 'requests' => $int, 'inputTokens' => $int, 'outputTokens' => $int, 'cost' => $nullableNumber ) ),
            'AiUsage' => array( 'type' => 'object', 'required' => array( 'from', 'to', 'currency', 'requests', 'inputTokens', 'outputTokens', 'cost', 'models' ),
                                'properties' => array(
                                    'from' => array( 'type' => 'string', 'description' => 'ISO 8601: the start of the month.' ),
                                    'to' => array( 'type' => 'string', 'description' => 'ISO 8601: the start of the next month.' ),
                                    'currency' => $string, 'requests' => $int, 'inputTokens' => $int, 'outputTokens' => $int,
                                    'cost' => $nullableNumber + array( 'description' => 'Estimated; null when a model used has no prices.' ),
                                    'models' => array( 'type' => 'array', 'items' => array( '$ref' => '#/components/schemas/AiUsageModel' ) ),
                                ) ),
            'AiProviderState' => array( 'type' => 'object', 'required' => array( 'id', 'label', 'ready' ),
                                        'properties' => array( 'id' => $string, 'label' => $string, 'ready' => array( 'type' => 'boolean' ) ) ),
            'AiStatus' => array( 'type' => 'object', 'required' => array( 'enabled', 'configured', 'defaultModel', 'providers', 'budget' ),
                                 'properties' => array(
                                     'enabled' => array( 'type' => 'boolean' ), 'configured' => array( 'type' => 'boolean' ),
                                     'defaultModel' => array( 'type' => array( 'string', 'null' ) ),
                                     'providers' => array( 'type' => 'array', 'items' => array( '$ref' => '#/components/schemas/AiProviderState' ) ),
                                     'budget' => array( 'type' => 'object', 'required' => array( 'currency', 'cap', 'spent', 'reserved', 'level', 'resets' ),
                                                        'properties' => array( 'currency' => $string,
                                                                               'cap' => $nullableNumber + array( 'description' => 'The site budget this month; null: none.' ),
                                                                               'spent' => array( 'type' => 'number' ), 'reserved' => array( 'type' => 'number' ),
                                                                               'level' => array( 'type' => 'string', 'enum' => array( 'none', 'ok', 'warn', 'high', 'over' ) ),
                                                                               'resets' => array( 'type' => array( 'string', 'null' ) ) ) ),
                                 ) ),
        );
    }

    public function operations()
    {
        $empty = array( 'type' => 'object', 'properties' => array() );
        return array(
            array( 'id' => 'ai.models', 'http' => array( 'GET', '/models' ), 'summary' => 'The models the requester may use, what they can do and cost.',
                   'input' => $empty, 'output' => array( '$ref' => '#/components/schemas/AiModels' ), 'policy' => array( 'expai', 'model_use' ),
                   'internal' => true, 'handler' => array( __CLASS__, 'models' ) ),
            array( 'id' => 'ai.usage', 'http' => array( 'GET', '/usage' ), 'summary' => 'The requester\'s own requests, tokens and estimated cost this month.',
                   'input' => $empty, 'output' => array( '$ref' => '#/components/schemas/AiUsage' ), 'policy' => array( 'expai', 'write' ),
                   'internal' => true, 'handler' => array( __CLASS__, 'usage' ) ),
            array( 'id' => 'ai.status', 'http' => array( 'GET', '/status' ), 'summary' => 'Whether the assistant is on and configured, providers ready, the site budget.',
                   'input' => $empty, 'output' => array( '$ref' => '#/components/schemas/AiStatus' ), 'policy' => array( 'expai', 'settings' ),
                   'internal' => true, 'handler' => array( __CLASS__, 'status' ) ),
        );
    }

    // ------------------------------------------------------------------ handlers

    public static function models( array $input, expApiOperationCall $call )
    {
        $config = expAiConfig::instance();
        $registry = $config->registry();
        $allowed = expAiPolicy::limitationValues( 'model_use', 'Provider', $call->user );
        $default = (string)$registry->defaultAlias();
        $providers = (array)$config->ini()->groups();
        $items = array();
        foreach ( (array)$registry->models() as $alias => $model )
        {
            if ( $allowed === false || ( is_array( $allowed ) && !in_array( (string)$model['provider'], $allowed, true ) ) )
                continue;
            $region = isset( $providers['Provider_' . $model['provider']]['Region'] ) ? (string)$providers['Provider_' . $model['provider']]['Region'] : '';
            // the prices the usage log is costed with: the model's own, else the price table of [Pricing] (never the fallback guess)
            $own = isset( $model['prices'] ) && is_array( $model['prices'] ) ? array_filter( $model['prices'], 'is_numeric' ) : array();
            if ( !$own && $region !== 'local' && class_exists( 'expAiCost' ) )
            {
                $table = expAiCost::aliasPrices( (string)$alias ) ?: expAiCost::prices( (string)( $model['id'] ?? '' ) );
                if ( is_array( $table ) && empty( $table['approx'] ) )
                    $model['prices'] = array( 'input' => $table['input'] ?? null, 'output' => $table['output'] ?? null );
            }
            $items[] = self::modelAnswer( (string)$alias, $model, (bool)$registry->providerReady( (string)$model['provider'] ), $alias === $default, $region === 'local',
                                          strtoupper( (string)$config->get( 'Pricing', 'Currency', 'USD' ) ) );
        }
        return array( 'enabled' => (bool)$config->isEnabled(), 'items' => $items );
    }

    /**
     * @param string $alias
     * @param array $model expAiProviderRegistry::models() entry
     * @param bool $ready
     * @param bool $default
     * @param bool $local
     * @param string $siteCurrency
     * @return array AiModel: never the model's settings, the provider's key or address
     */
    public static function modelAnswer( $alias, array $model, $ready, $default, $local, $siteCurrency )
    {
        $prices = isset( $model['prices'] ) && is_array( $model['prices'] ) ? $model['prices'] : array();
        $input = isset( $prices['input'] ) && is_numeric( $prices['input'] ) ? (float)$prices['input'] : null;
        $output = isset( $prices['output'] ) && is_numeric( $prices['output'] ) ? (float)$prices['output'] : null;
        $currency = isset( $model['price_currency'] ) && $model['price_currency'] !== '' ? (string)$model['price_currency'] : (string)$siteCurrency;
        return array(
            'alias' => (string)$alias, 'label' => (string)( $model['label'] ?? $alias ), 'provider' => (string)( $model['provider'] ?? '' ),
            'ready' => (bool)$ready, 'default' => (bool)$default, 'local' => (bool)$local, 'slow' => !empty( $model['slow'] ),
            'capabilities' => array_values( array_intersect( self::CAPABILITIES, array_map( 'strval', (array)( $model['capabilities'] ?? array() ) ) ) ),
            'contextTokens' => !empty( $model['context_tokens'] ) ? (int)$model['context_tokens'] : null,
            'maxOutput' => !empty( $model['max_output'] ) ? (int)$model['max_output'] : null,
            'prices' => $input === null && $output === null ? null : array( 'currency' => $currency, 'inputPerMTok' => $input, 'outputPerMTok' => $output ),
        );
    }

    public static function usage( array $input, expApiOperationCall $call )
    {
        $from = expAiLimits::periodStart( 'month' );
        $to = expAiLimits::periodEnd( 'month' );
        $rows = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( expAiUsageLog::definition(), null,
                     array( 'user_id' => (int)$call->user->attribute( 'contentobject_id' ), 'created' => array( '>=', $from ) ), null, null, true ) as $row )
        {
            if ( $row instanceof expAiUsageLog )
                $rows[] = array( 'model' => (string)$row->attribute( 'model' ), 'input' => (int)$row->attribute( 'input_tokens' ) + (int)$row->attribute( 'cache_write_tokens' ) + (int)$row->attribute( 'cache_read_tokens' ),
                                 'output' => (int)$row->attribute( 'output_tokens' ), 'cost' => $row->cost() );
        }
        return self::usageOf( $rows, $from, $to, strtoupper( (string)expAiConfig::instance()->get( 'Pricing', 'Currency', 'USD' ) ) );
    }

    /**
     * @param array[] $rows model, input, output (tokens), cost (float or null)
     * @return array AiUsage: totals and per model (most requests first); a cost is null when one of its rows has none
     */
    public static function usageOf( array $rows, $from, $to, $currency )
    {
        $models = array();
        $total = array( 'requests' => 0, 'input' => 0, 'output' => 0, 'cost' => 0.0 );
        foreach ( $rows as $row )
        {
            $name = (string)$row['model'];
            if ( !isset( $models[$name] ) )
                $models[$name] = array( 'model' => $name, 'requests' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0 );
            $models[$name]['requests']++;
            $models[$name]['inputTokens'] += (int)$row['input'];
            $models[$name]['outputTokens'] += (int)$row['output'];
            $models[$name]['cost'] = ( $models[$name]['cost'] === null || $row['cost'] === null ) ? null : $models[$name]['cost'] + (float)$row['cost'];
            $total['requests']++;
            $total['input'] += (int)$row['input'];
            $total['output'] += (int)$row['output'];
            $total['cost'] = ( $total['cost'] === null || $row['cost'] === null ) ? null : $total['cost'] + (float)$row['cost'];
        }
        usort( $models, function ( $a, $b ) { return $b['requests'] - $a['requests'] ?: strcmp( $a['model'], $b['model'] ); } );
        foreach ( $models as $i => $model )
            $models[$i]['cost'] = $model['cost'] === null ? null : round( $model['cost'], 6 );
        return array( 'from' => gmdate( 'c', (int)$from ), 'to' => gmdate( 'c', (int)$to ), 'currency' => (string)$currency,
                      'requests' => $total['requests'], 'inputTokens' => $total['input'], 'outputTokens' => $total['output'],
                      'cost' => $total['cost'] === null ? null : round( $total['cost'], 6 ), 'models' => array_values( $models ) );
    }

    public static function status( array $input, expApiOperationCall $call )
    {
        $config = expAiConfig::instance();
        $registry = $config->registry();
        $providers = array();
        foreach ( (array)$registry->providerIds() as $id )
            $providers[] = array( 'id' => (string)$id, 'label' => (string)$config->get( 'Provider_' . $id, 'Label', $id ), 'ready' => (bool)$registry->providerReady( (string)$id ) );
        $budget = array( 'currency' => strtoupper( (string)$config->get( 'Pricing', 'Currency', 'USD' ) ), 'cap' => null, 'spent' => 0.0, 'reserved' => 0.0,
                         'level' => 'none', 'resets' => null );
        if ( class_exists( 'expAiBudget' ) )
        {
            $state = ( new expAiBudget( $config ) )->status( 0 );
            $site = isset( $state['site'] ) ? $state['site'] : array();
            $budget['cap'] = !empty( $site['cap'] ) ? (float)$site['cap'] / 1000000 : null;
            $budget['spent'] = isset( $site['spent'] ) ? (float)$site['spent'] / 1000000 : 0.0;
            $budget['reserved'] = isset( $site['reserved'] ) ? (float)$site['reserved'] / 1000000 : 0.0;
            $budget['level'] = isset( $site['level'] ) && in_array( $site['level'], array( 'none', 'ok', 'warn', 'high', 'over' ), true ) ? $site['level'] : 'none';
            $budget['resets'] = !empty( $site['resets'] ) ? gmdate( 'c', (int)$site['resets'] ) : null;
        }
        $default = (string)$registry->defaultAlias();
        return array( 'enabled' => (bool)$config->isEnabled(), 'configured' => (bool)$config->isConfigured(),
                      'defaultModel' => $default !== '' ? $default : null, 'providers' => $providers, 'budget' => $budget );
    }
}

}

?>
