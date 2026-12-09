# Seite beschreiben: das Eingabefeld im Layout-Editor

Der Layout-Editor von Exponential Layouts (`/explayouts_ui_api/app`) kann ein Seitenfeld bekommen, in dem eine
Redakteurin eine Seite in eigenen Worten beschreibt, zum Beispiel *„eine Landingpage mit einem Hero-Bereich, drei
Vorteilen und einem Kontaktformular“*. Exponential Intelligence schlägt die Blöcke vor, der Layout-Spec-Dienst von
Exponential Layouts prüft den Vorschlag, das Feld zeigt, was sich im Entwurf des Layouts ändern würde, und **Als
Entwurf übernehmen** schreibt es dorthin. Danach prüft die Redaktion den Entwurf und veröffentlicht ihn wie immer.

Das Feld ist optional. Der Layout-Editor, der Layout-Spec-Dienst und seine Konsolenbefehle (`exp:layouts:*`)
funktionieren ohne Exponential Intelligence und ohne KI-Anbieter genauso. Ist expai ausgeschaltet oder kein Anbieter
eingerichtet, lädt die Editorseite nichts von expai.

## So wird es benutzt

1. Öffnen Sie ein Layout im Layout-Editor. Unten rechts erscheint die Schaltfläche **Seite beschreiben**.
2. Schreiben Sie, was die Seite enthalten soll, und wählen Sie **Vorschlag erstellen**. Nennen Sie, worauf es
   ankommt: Abschnitte, ihre Reihenfolge, Überschriften, Handlungsaufforderungen, den Ton. Die Texte kommen in der
   Sprache Ihrer Beschreibung.
3. Das Feld listet die Änderungen Zone für Zone: hinzugefügte (+), entfernte (−), geänderte (~, mit den Feldern, die
   sich unterscheiden) und unveränderte (=) Blöcke, dazu eine Notiz des Modells und die Hinweise der Prüfung (zum
   Beispiel bereinigter Rich Text).
4. **Als Entwurf übernehmen** schreibt den Vorschlag in den Entwurf des Layouts (aus dem veröffentlichten Layout
   erstellt, wenn es keinen gibt). Der Editor lädt das Layout neu; prüfen Sie es, ändern Sie, was Sie möchten, und
   veröffentlichen Sie wie gewohnt. **Verwerfen** vergisst den Vorschlag.

Das Feld veröffentlicht nichts. Zonen, die der Vorschlag nicht nennt, behalten ihre Blöcke; mit einem geteilten Layout
verknüpfte Zonen bleiben verknüpft, solange Sie nichts anderes verlangen. Eine Übernahme lässt sich wie jede Änderung
des Layout-Spec-Dienstes rückgängig machen (`./console exp:layouts:revert <layout> undo`).

## Was geprüft wird

Jeder Vorschlag läuft durch den Layout-Spec-Dienst von explayouts_core (`expLayoutsCoreSpecService`, Kanal `expai`),
zuerst als Probelauf, beim Übernehmen noch einmal:

- nur die Blocktypen, Ansichtstypen, Platzhalter und Parameter der Installation, für die Gruppe des Layouts;
- reiner Text ohne Auszeichnung in Textparametern, Rich Text über die Positivliste bereinigt, rohes HTML abgelehnt,
  `javascript:` und andere unsichere Links abgelehnt, Knoten- und Objektverweise, die existieren und die Sie lesen
  dürfen;
- die Grenzen aus `[SpecSettings]` (Größe, Blöcke, Tiefe, Einträge einer Sammlung);
- das Layout selbst ändert sich über das Feld nie: Bezeichner, Name, Typ und Freigabe werden nicht vom Modell
  übernommen;
- **nur Entwürfe**, in einer Transaktion, mit Verlauf und Audit (`data.explayouts_core.spec.change`, Kanal `expai`);
- der Fingerabdruck des Layouts, für das der Vorschlag erstellt wurde: Hat jemand den Entwurf inzwischen geändert,
  wird die Übernahme abgelehnt und das Feld bittet um einen neuen Vorschlag.

Ein Vorschlag mit Fehlern geht einmal mit den Fehlern an das Modell zurück (`RepairAttempts`). Scheitert er weiter,
wird er abgelehnt; das Feld listet die Probleme, und nichts wird geschrieben. **Als Entwurf übernehmen** schreibt nur
den Vorschlag, den das Feld gezeigt hat; er wird eine Stunde in Ihrer Sitzung gehalten, und der Browser kann keine
eigene Spec senden.

## Berechtigungen

| Nötig | Wofür |
|---|---|
| `expai/layouts` | das Feld und seine zwei Funktionen (`expailayouts::generate`, `expailayouts::apply`) |
| `explayouts_ui_api/edit` | Layouts ändern, wie im Editor (von expai und noch einmal vom Layout-Spec-Dienst geprüft) |
| `ezjscore/call` | die Funktionsliste `expai` (oder unbeschränkt) |

`expai/layouts` braucht kein `expai/write`. Die Rolle Administrator hat alle Richtlinien. Wem eine davon fehlt, bekommt
das Feld nicht angezeigt.

## Voraussetzungen

- explayouts_core mit dem Layout-Spec-Dienst und seiner Verlaufstabelle (`./console exp:upgrade --apply`); das Feld
  nutzt den Diff von explayouts_core 1.0.16 oder neuer und funktioniert ohne ihn (nur Zeilen).
- explayouts_ui_api 1.3.45 oder neuer (Erweiterungen des Editors, `[App] AddOns[]`). Ein älterer Editor ignoriert die
  Einstellung.
- Exponential Intelligence eingeschaltet (`[AISettings] Enabled`) für den Siteaccess des Editors und ein erreichbarer
  Anbieter. Jeder Anbieter von expai funktioniert: Anthropic, OpenAI-kompatible Dienste, lokale Modelle; Modelle mit
  strukturierter Ausgabe liefern die zuverlässigsten Vorschläge.

## Einstellungen

`expai.ini`, `[LayoutSettings]` (überschreiben in `settings/override/expai.ini.append.php`):

| Einstellung | Standard | Bedeutung |
|---|---|---|
| `Enabled` | `true` | das Feld; `false` blendet es überall aus |
| `MaxPromptLength` | `2000` | die längste Beschreibung in Zeichen |
| `MaxTokens` | `8000` | das Ausgabebudget einer Antwort |
| `RepairAttempts` | `1` | wie oft ein Vorschlag mit Fehlern an das Modell zurückgeht (0-3) |
| `RateLimitRequests` | `20` | Modellanfragen des Feldes je Benutzer in `RateLimitWindow`; `0` schaltet die Grenze ab |
| `RateLimitWindow` | `600` | Sekunden |
| `LogPrompts` | `enabled` | speichert Beschreibung, Ergebnis und vorgeschlagene Spec in der Zeile der Anfrage im Nutzungsprotokoll |
| `MaxCatalogBytes` | `60000` | die längste Liste der Blocktypen an das Modell (gekürzt auf Inhaltsparameter, dann auf Namen) |
| `MaxCurrentBytes` | `40000` | das längste aktuelle Layout an das Modell |
| `ExtraInstructions` | leer | Hausregeln für die Anweisungen an das Modell, eine Zeile |

Die Erweiterung selbst ist in expais `settings/explayouts_ui_api.ini.append.php` eingetragen
(`[App] AddOns[]=expAiLayoutsPanel`).

Die Grenzen aus `[Limits]` (Tokens und Kosten je Benutzer, Website und Anbieter), die Budgets, der Hauptschalter, das
Veto, die Datenrichtlinie (ihre Regeln für Inhalte ohne Abschnitt und Klasse) und der Modell-Fallback gelten für die
Anfragen des Feldes wie für jede andere Anfrage.

## Was protokolliert wird

Jede Modellanfrage ist eine Zeile im Nutzungsprotokoll (`expai/log`, Aktion `layouts:generate`) mit Tokens, Kosten,
Modell und Laufzeit sowie ein Audit-Ereignis (`system.expai.request`). Mit `LogPrompts=enabled` hält die Zeile im Feld
`request_debug` zusätzlich einen JSON-Eintrag: den Bezeichner des Layouts, Ihre Beschreibung, das Ergebnis (`valid`,
`invalid`, `refused`), die Fehlercodes, die vorgeschlagene Spec und nach der Übernahme Revision und Verlaufs-ID der
Entwurfsänderung. Er enthält nie einen Schlüssel, ein Passwort oder die Anweisungen an das Modell. Jede übernommene
Änderung steht im Verlauf des Layout-Spec-Dienstes (`./console exp:layouts:history <layout>`) mit Ihrem Benutzer und
dem Kanal `expai`.

## Fehlersuche

| Sie sehen | Warum |
|---|---|
| Keine Schaltfläche **Seite beschreiben** | eine Voraussetzung fehlt: expai aus oder ohne Anbieter, `[LayoutSettings] Enabled=false`, eine Richtlinie fehlt, explayouts_ui_api älter als 1.3.45 oder der Layout-Spec-Dienst nicht installiert. Das Debug-Protokoll nennt eine Erweiterung, die gescheitert ist. |
| „Sie haben in kurzer Zeit viele Layout-Vorschläge angefordert.“ | die Anfragegrenze; warten Sie die genannten Minuten |
| „Das Layout wurde inzwischen geändert.“ | der Entwurf hat sich nach dem Vorschlag geändert; erstellen Sie den Vorschlag neu |
| „Der Vorschlag ... hat die Prüfung ... nicht bestanden“ mit einer Liste | das Modell schlug weiter etwas vor, das das Layout nicht erlaubt; formulieren Sie um (nennen Sie die gewünschten Blöcke) oder nutzen Sie ein Modell mit strukturierter Ausgabe |
| „Layouts dieser Art können nicht aus einer Beschreibung geändert werden.“ | die Gruppe des Layouts steht nicht in `[SpecSettings] AllowedGroups[]` von explayouts_core (standardmäßig site und mail) |

## Für Entwickler

| Klasse | Aufgabe |
|---|---|
| `expAiLayoutsPanel` | die Erweiterung der Editorseite (`editorAddOn()`), die Prüfung der Voraussetzungen |
| `expAiLayoutsServerFunctions` | `expailayouts::generate` und `expailayouts::apply` (ezjscore, POST, Formular-Token) |
| `expAiLayoutsGenerator` | die Anfrage, das Lesen der Antwort, der Probelauf, die Reparatur, der Protokolleintrag |
| `expAiLayoutsProposals` | die Vorschläge der Sitzung |
| `expAiLayoutsRateLimit` | die Anfragegrenze je Benutzer |
| `design/standard/javascript/expai_layouts.js`, `design/standard/stylesheets/expai_layouts.css` | das Feld (ohne jQuery, ohne Inline-Code; die `--exled-*`-Tokens des Editors) |

Das Modell antwortet `{"spec": "<die Spec als JSON-Text>", "note": "..."}`; das Format der Spec ist das von
explayouts_core (`doc/SPEC.ger-DE.md` dort). Tests: `tests/phpunit/unit/layouts/expAiLayoutsTest.php` (Modell und
Dienst sind Platzhalter; echter Validator und Diff von explayouts_core, `EXPAI_TEST_EXPLAYOUTS_CORE=<Checkout>`).

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public
License v2.0 (or any later version).
