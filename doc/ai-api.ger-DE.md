# Die KI-API (Bereich ai)

**Worum es geht.** Auf einem Exponential-Kernel mit dem Operationskatalog des API-Vertrags (6.0.15 und später) fügt
expai den Bereich `ai` hinzu: Exponential Intelligence als typisierte Operationen der Content-REST-API und von GraphQL,
im OpenAPI-Dokument und im SDL, generierte Clients eingeschlossen (`@exponentialcms/api/ai`). Dieser erste Teil liest;
das Erzeugen (Text, Zusammenfassung, Übersetzung, Alternativtext, Tag-Vorschläge, Moderation, Chat über Inhalte) folgt
hinter derselben Schranke, denselben Limits, Budgets und demselben Nutzungsprotokoll wie im Bearbeitungsformular.

| Operation | REST | GraphQL | Wer | Was |
|---|---|---|---|---|
| `ai.models` | `GET /api/content/v1/ai/models` | `aiModels` | `expai/model_use` (gefiltert nach der Provider-Einschränkung) | Alias, Bezeichnung, Anbieter, bereit, Standard, lokal, langsam, Fähigkeiten, Kontext- und Ausgabegrenzen, Preise pro Million Tokens |
| `ai.usage` | `GET /api/content/v1/ai/usage` | `aiUsage` | `expai/write` | die eigenen Anfragen, Tokens und geschätzten Kosten in diesem Monat, pro Modell |
| `ai.status` | `GET /api/content/v1/ai/status` | `aiStatus` | `expai/settings` | eingeschaltet, eingerichtet, Standardmodell, bereite Anbieter, das Budget der Site |

Alle drei sind intern: einer öffentlichen Anfrage (anonym oder öffentlicher Leseschlüssel) nie gezeigt.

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

## Tests

`php extension/expai/tests/expaiapioperations_test.php` (ohne Kernel).
