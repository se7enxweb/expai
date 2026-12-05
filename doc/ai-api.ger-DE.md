# Die KI-API (Bereich ai)

**Worum es geht.** Auf einem Exponential-Kernel mit dem Operationskatalog des API-Vertrags (6.0.15 und später) fügt
expai den Bereich `ai` hinzu: Exponential Intelligence als typisierte Operationen der Content-REST-API und von GraphQL,
im OpenAPI-Dokument und im SDL, generierte Clients eingeschlossen (`@exponentialcms/api/ai`). Er liest die Modelle, die
eigene Nutzung und den Zustand, und er erzeugt für Headless-Editoren: die Feldaktionen des Bearbeitungsformulars und
„Ausfüllen aus einer Vorgabe“, hinter derselben Schranke, denselben Limits, Budgets, demselben Modell-Rückfall,
denselben Herkunftsmarken und demselben Nutzungsprotokoll wie im Bearbeitungsformular. Die maschinelle Übersetzung
ganzer Übersetzungen ist der Bereich `translation` ([translation-api.ger-DE.md](translation-api.ger-DE.md)).

| Operation | REST | GraphQL | Wer | Was |
|---|---|---|---|---|
| `ai.models` | `GET /api/content/v1/ai/models` | `aiModels` | `expai/model_use` (gefiltert nach der Provider-Einschränkung) | Alias, Bezeichnung, Anbieter, bereit, Standard, lokal, langsam, Fähigkeiten, Kontext- und Ausgabegrenzen, Preise pro Million Tokens |
| `ai.usage` | `GET /api/content/v1/ai/usage` | `aiUsage` | `expai/write` | die eigenen Anfragen, Tokens und geschätzten Kosten in diesem Monat, pro Modell |
| `ai.status` | `GET /api/content/v1/ai/status` | `aiStatus` | `expai/settings` | eingeschaltet, eingerichtet, Standardmodell, bereite Anbieter, das Budget der Site |
| `ai.fieldActions` | `GET /api/content/v1/ai/field-actions` | `aiFieldActions` | `expai/write` | die Feldaktionen (write, rewrite, shorten, translate, suggest, alt_text ...): Name, Bezeichnung, was sie nehmen (`none`, `instruction`, `optional_instruction`, `language`), die Datentypen |
| `ai.fieldAction` | `POST /api/content/v1/ai/drafts/{objectId}/{version}/fields/{attributeId}/action` | `aiFieldAction(...)` | `expai/write`, Scope `edit` | führt eine Aktion auf einem Feld des **eigenen Entwurfs** aus; antwortet mit dem vorgeschlagenen `value` (im Format des Feldes), `note`, `fallback`, `usageId` |
| `ai.fill` | `POST /api/content/v1/ai/drafts/{objectId}/{version}/fill` | `aiFill(...)` | `expai/write`, Scope `edit` | vorgeschlagene Werte für die beschreibbaren Felder des eigenen Entwurfs aus einer Vorgabe `brief`; Felder, die eine Person geschrieben oder bestätigt hat, stehen in `kept` |

Alle sechs sind intern: einer öffentlichen Anfrage (anonym oder öffentlicher Leseschlüssel) nie gezeigt.

**Erzeugen schlägt vor, es schreibt nie.** `ai.fieldAction` und `ai.fill` antworten mit Vorschlägen; der Client schreibt
den Wert in den Entwurf (Content-API oder der Entwurf des Bereichs editorial), wie das Bearbeitungsformular. Sie
arbeiten nur auf einem Entwurf, den der Anfragende angelegt hat und bearbeiten darf (sonst 404 `draft_not_found`), und
nur auf Feldern, die die API zeigen darf: ein Feld aus `graphql.ini [GraphQLSettings] HiddenFieldList[]` oder eines
verborgenen Datentyps ergibt 404 `field_not_found` und fehlt in `ai.fill` und im Kontext einer Feldaktion. Der Vorschlag
wird für die Herkunftsmarke gemerkt: ein Wert, den der Editor behält, wird „von KI geschrieben“. Die Zeile im
Nutzungsprotokoll ist `usageId`.

**Standardmäßig aus.** expai registriert den Anbieter; ein Siteaccess schaltet den Bereich ein:

```ini
# settings/override/rest.ini.append.php
[ApiOperationSettings]
EnabledSetList[]=ai
```

## Was nie geliefert wird

Schlüssel, Adresse oder Einstellungen eines Anbieters, Einstellungen eines Modells, Prompts und Antworten des
Nutzungsprotokolls. `prices` eines Modells sind seine eigenen oder die der Tabelle `[Pricing]`; ohne bekannte Preise
`null` (nie die geschätzte Rückfallpreisangabe). Die `cost` der Nutzung ist `null`, wenn ein benutztes Modell keine
Preise hat.

## Fehler

| HTTP | `code` | Wann |
|---|---|---|
| 401 / 403 | `unauthorized` / `forbidden` | ohne die Richtlinie der Operation |
| 404 | `not_found` | der Bereich ist aus, oder der Kernel hat keinen Operationskatalog |
| 404 | `draft_not_found` / `field_not_found` | kein eigener, bearbeitbarer Entwurf; ein Feld, das die API nicht zeigen darf oder das nicht im Entwurf ist |
| 409 | `ai_switched_off` | der Hauptschalter ist für den Siteaccess aus |
| 409 | `ai_refused` | von den Regeln des Bearbeitungsformulars abgelehnt (unbekannte Aktion, Datentyp, Datenrichtlinie, Limits, Budget, Fehler des Anbieters); `usageId`, wenn eine Anfrage gesendet wurde |
| 503 | `ai_not_configured` | kein Modell oder Schlüssel |

## Tests

`php extension/expai/tests/expaiapioperations_test.php` (ohne Kernel).
