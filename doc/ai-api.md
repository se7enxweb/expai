# The AI API (feature set ai)

**What this is.** On an Exponential kernel with the API contract's operation catalogue (6.0.15 and later), expai adds
the feature set `ai`: Exponential Intelligence as typed operations of the content REST API and of GraphQL, in the
OpenAPI document and the SDL, generated clients included (`@exponentialcms/api/ai`). This first part reads; generation
(generate, summarize, translate, alt text, tag suggestions, moderation, chat over content) follows behind the same
gate, limits, budgets and usage log as the edit form.

| Operation | REST | GraphQL | Who | What |
|---|---|---|---|---|
| `ai.models` | `GET /api/content/v1/ai/models` | `aiModels` | `expai/model_use` (its Provider limitation filters) | alias, label, provider, ready, default, local, slow, capabilities, context and output limits, prices per million tokens |
| `ai.usage` | `GET /api/content/v1/ai/usage` | `aiUsage` | `expai/write` | the requester's own requests, tokens and estimated cost this month, per model |
| `ai.status` | `GET /api/content/v1/ai/status` | `aiStatus` | `expai/settings` | switched on, configured, default model, providers ready, the site budget (cap, spent, reserved, level, reset) |

All three are internal: never shown to a public request (anonymous or a public read key).

**Off by default.** expai registers the provider; a siteaccess switches the set on:

```ini
# settings/override/rest.ini.append.php
[ApiOperationSettings]
EnabledSetList[]=ai
```

## Examples

```bash
curl -s -H 'Authorization: Bearer expk_...' https://www.example.com/api/content/v1/ai/usage
```

```json
{"from":"2026-12-01T00:00:00+00:00","to":"2027-01-01T00:00:00+00:00","currency":"USD","requests":2,
 "inputTokens":2000,"outputTokens":400,"cost":0.008,
 "models":[{"model":"claude-sonnet-5-5","requests":2,"inputTokens":2000,"outputTokens":400,"cost":0.008}]}
```

```graphql
{ aiModels { enabled items { alias label ready default local prices { currency inputPerMTok outputPerMTok } } } }
```

## What is never answered

A provider's key, address or settings, a model's settings, prompts and answers of the usage log. A model's `prices`
are the model's own or those of the `[Pricing]` table; a model without known prices answers `null` (never the
fallback guess). A usage `cost` is `null` when a model used has no prices.

## Errors

| HTTP | `code` | When |
|---|---|---|
| 401 / 403 | `unauthorized` / `forbidden` | without the policy of the operation |
| 404 | `not_found` | the set is off, or the kernel has no operation catalogue |

## Tests

`php extension/expai/tests/expaiapioperations_test.php` (without the kernel): descriptors and schemas, a model without
its settings, usage per model with an unknown cost staying unknown.
