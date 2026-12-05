# Die Übersetzungs-API (Funktionsbereich translation)

**Was das ist.** Auf einem Exponential-Kernel mit dem Operationskatalog des API-Vertrags (6.0.15 und später) fügt
expai den Funktionsbereich `translation` hinzu: den Übersetzungsabgleich von Exponential Intelligence
([translation-sync.md](translation-sync.md)) als typisierte Operationen der Content-REST-API und von GraphQL, im
OpenAPI-Dokument und im SDL, generierte Clients eingeschlossen (`@exponentialcms/api/translation`). Ein Headless-Editor
oder ein Dashboard sieht, welche Übersetzungen einer Seite hinter ihrer Quelle zurückliegen, fordert eine maschinelle
Übersetzung in einen Entwurf an, verfolgt den Job und markiert eine Übersetzung als aktuell. Es ist das, was der
Abschnitt „Übersetzungen“ des Intelligence-Reiters tut.

| Operation | REST | GraphQL | Wer | Was |
|---|---|---|---|---|
| `translation.status` | `GET /api/content/v1/translation/nodes/{nodeId}` | `translationStatus(nodeId)` | `expai/write` | die Quellsprache und je Übersetzung: Zustand, Entscheidung, Modus, Änderungsanteil, Einheiten, Schätzung, Übersetzungsdienst, Versionen, Job-ID und -Zustand, Entwurfsversion, Fehler, `canEdit` |
| `translation.request` | `POST /api/content/v1/translation/nodes/{nodeId}/request` | `translationRequest(nodeId, language, mode)` | `expai/translation_sync` und `expai/write` sowie Bearbeitungsrecht in der Sprache | stellt die maschinelle Übersetzung einer Sprache in einen Entwurf in die Warteschlange; antwortet mit der Zeile der Sprache samt Job-ID |
| `translation.skip` | `POST /api/content/v1/translation/nodes/{nodeId}/skip` | `translationSkip(nodeId, language)` | wie `request` | die Übersetzung gilt als aktuell zur jetzigen Quelle; eine wartende Übersetzung wird abgebrochen |

Alle drei sind intern: nie für eine öffentliche Anfrage sichtbar (anonym oder ein öffentlicher Leseschlüssel). Die
schreibenden brauchen den API-Schlüssel-Scope `edit`. `mode` ist `decision` (Vorgabe: was der Abgleich entscheidet),
`patch` (nur die geänderten Blöcke) oder `full` (alles neu).

**Derselbe Weg wie im Bearbeitungsformular.** `translation.request` ruft `expAiTranslationSync::approve()` auf, den Code
der Schaltfläche des Reiters: Datenrichtlinie, Hauptschalter und Veto (`expAiGate`), Budgets, Spuren, Grenzen und das
Nutzungsprotokoll gelten unverändert. Die Übersetzung wird in einen **Entwurf** der Zielsprache geschrieben und nie
veröffentlicht. Den Job verfolgt man mit dem Bereich `jobs` von expqueue (`jobs.get`) oder mit den Ereignissen unten.

**Standardmäßig aus.** expai registriert den Anbieter; ein Siteaccess schaltet den Bereich ein (und der
Übersetzungsabgleich, der Hauptschalter und ein Übersetzungsdienst müssen an sein, siehe
[translation-providers.md](translation-providers.md)):

```ini
# settings/override/rest.ini.append.php
[ApiOperationSettings]
EnabledSetList[]=translation
```

## Beispiele

```bash
curl -s -X POST -H 'Authorization: Bearer expk_...' -H 'Content-Type: application/json' \
     -d '{"language":"ger-DE","mode":"full"}' https://www.example.com/api/content/v1/translation/nodes/81/request
```

Die Antwort ist die Zeile der Sprache mit `"state":"queued"` und `"jobId"`. Nach dem Lauf des Jobs antwortet
`translation.status` mit `"state":"draft","draftVersion":2,"jobState":"done"`.

```graphql
{ translationStatus(nodeId: 81) { source languages { language state draftVersion jobId provider } } }
```

## Ereignisse

| Art | Wann | Felder |
|---|---|---|
| `translation.requested` | eine Übersetzung wurde eingereiht (`translation.request`) | `language`, `source`, `mode`, `jobId`, `state` (queued oder held), `draftVersion` 0 |
| `translation.ready` | die Übersetzung wurde in einen Entwurf geschrieben (vom Job, gleich wer ihn eingereiht hat: die API, der Reiter oder die Prüfung nach einer Veröffentlichung) | dieselben, `state` draft, `draftVersion` |

Beide sind an das Objekt und an `expai/write` gebunden: nur wer das Objekt lesen darf und die Richtlinie hat, erhält
sie (Webhooks, GraphQL-Subscriptions, `events.feed`). Sie werden dort ins Journal geschrieben, wo der Bereich
angeboten wird.

## Was nie geantwortet wird

Feldwerte, die an einen Übersetzungsdienst gesendeten Texte, Prompts, Schlüssel, Adresse oder Einstellungen eines
Dienstes. Eine Statuszeile enthält Zustände, Sprachcodes, Zahlen, die Dienst-ID und die Job-ID; `reason` und `error`
sind auf 300 Zeichen gekürzt.

## Fehler

| HTTP | `code` | Wann |
|---|---|---|
| 401 / 403 | `unauthorized` / `forbidden` | ohne die Richtlinien oder ohne Bearbeitungsrecht in der Sprache |
| 404 | `not_found` | der Knoten existiert nicht oder ist nicht lesbar; der Bereich ist aus |
| 409 | `translation_sync_off` | `[TranslationSync] Enabled` ist aus |
| 409 | `translation_refused` | vom Abgleich abgelehnt: expai ausgeschaltet, kein Übersetzungsdienst für das Paar, die Datenrichtlinie, ein Patch über eine Übersetzung ohne die Struktur ihrer Basis, nichts zu übersetzen |
| 422 | `unknown_language` | die Sprache ist keine Übersetzung des Objekts, die der Quelle folgt |

## Tests

`php extension/expai/tests/expaitranslationapioperations_test.php` (ohne Kernel): Deskriptoren, Richtlinien,
Ereignisarten und eine Statuszeile ohne jeden Text.
