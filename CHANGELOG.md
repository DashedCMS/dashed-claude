# Changelog

All notable changes to `dashed-claude` will be documented in this file.

## v4.7.0 - 2026-12-02

- Fix: Claude 5-modellen zetten een (leeg) thinking-blok vóór het antwoord, waardoor `vision()` en `text()` `content.0.text` lazen en null teruggaven. Nu worden alle text-blokken samengevoegd (`ClaudeProvider::answerText()`).
- Nieuw: optie `effort` (`low`|`medium`|`high`|...) wordt als `output_config.effort` meegestuurd bij `vision()`, `text()` en `messages()`.

## v4.6.0 - 2026-12-01

- Met de cache aan worden merkregels en tone-of-voice een eigen systeemblok met `cache_control`, vóór de taakprompt van de aanroeper, ook bij tekst-, json- en vision-aanroepen. Cache-tokens worden daar nu ook bijgehouden. Vereist dashed-ai ^4.8.

## v4.6.0 - 2026-10-21

### Added
- **Prompt caching voor losse aanroepen.** `text()`, `json()` en `vision()` zetten met `'cache' => true` het stabiele deel van de system-prompt (huisstijlregels en tone-of-voice brief, zie `AiProvider::systemPromptParts()` in dashed-ai 4.8) als eigen blok met `cache_control` vóór de taak-specifieke `system` van de caller. Het bericht zelf krijgt geen breakpoint: bij een reeks losse aanroepen wisselt het elke keer en zou alleen de schrijfpremie van 1,25x overblijven. Met de brief erin zit het blok ruim boven het cache-minimum van Sonnet 4.6 (1024 tokens); zonder brief komt er geen breakpoint.
- `text()`, `json()` en `vision()` tellen `cache_read_input_tokens` en `cache_creation_input_tokens` nu ook mee in het verbruik (`trackUsage()`), net als `messages()`.

### Changed
- Vereist `dashed/dashed-ai` ^4.8 (voor `systemPromptParts()`).

## v4.5.0 - 2026-10-19

### Added
- **Prompt caching voor het hele gesprek.** `'cache' => true` zet naast de breakpoints op system-prompt en laatste tool nu ook een top-level `cache_control` (automatische caching): het breakpoint schuift mee met het gesprek, zodat elke volgende beurt van een agent-loop ook de eerdere berichten en tool-resultaten uit de cache leest.
- **1 uur-TTL.** `'cache' => '1h'` zet alle breakpoints op de TTL van een uur (schrijven kost 2× in plaats van 1,25×; alleen zinvol als er vaak meer dan 5 minuten tussen twee calls met dezelfde prefix zit).
- **Cache-tellers in het verbruik.** `streamMessages()` geeft `cache_read_input_tokens` en `cache_creation_input_tokens` terug in `usage`, en de dag-/maandtellers (`ai_usage_claude_*`) houden beide bij. `input_tokens` telt alleen de niet-gecachete tokens.

### Fixed
- `messages()` telde zijn verbruik niet mee in de dag-/maandtellers; alleen `streamMessages()` deed dat.

### Changed
- **Elke aanroep in het AI-logboek.** `text()`, `json()`, `vision()`, `messages()` en `streamMessages()` loggen via `AiLogger` (dashed-ai) met model, tokens (ook cache), prompt en antwoord; een mislukte aanroep komt er als fout in. De dag- en maandtellers in `ai_usage_claude_*` blijven bestaan.


## v4.2.0 - 2026-06-24

### Added
- **Prompt caching ondersteuning.** `ClaudeProvider::messages()` en `streamMessages()` accepteren nu `'cache' => true` in de options. Dat zet een `cache_control: {type: ephemeral}` op de system-prompt (een string-prompt wordt automatisch naar het content-block formaat omgezet) en op de laatste tool-definitie. Bedoeld voor herhaalde calls met een stabiele prefix (zoals de livechat-agent-loop); cache-reads kosten ~0,1× t.o.v. de volle inputprijs. Zonder de vlag blijft de payload byte-identiek, dus one-shot calls veranderen niet.

## v4.0.2 - 2026-04-27

### Changed
- `ClaudeProvider::request()` en `vision()` lezen nu `model` en `temperature` uit de options-array door, in plaats van het hardcoded modelconstant en geen temperature.
- `ClaudeProvider::vision()` default `max_tokens` 200 → 1024 zodat rijke image-prompts (60-180 woorden) niet meer afgekapt worden.
