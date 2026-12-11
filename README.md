# diff. base module

## Installation

```
composer require "digitaldiff/diffbase" -w && php craft plugin/install diffbase
```

- Go to plugin settings and generate a API key
- Test the API Key by going to ```yourdomain.com/api/info?key=```
- Copy the API key to smart.diff.ch/admin and make a new entry with the API key and the site url 

## Queue über das Monitoring ausführen

`actions/diffbase/update/queue-run` (API-Key via `key`-Parameter oder `X-API-Key`-Header) führt
`php craft queue/run --verbose` aus und wartet, bis die Queue leer ist. Gedacht, damit smart.diff.ch
die Queues der Installationen nacheinander abarbeitet, statt dass ein Cron auf jeder Installation
gleichzeitig startet.

- `timeout` (Sekunden, 60–3600, Standard 600): danach wird der Runner gestoppt, die übrigen Jobs
  laufen beim nächsten Aufruf.
- Antwort: `success`, `ran` (`false`, wenn keine Jobs warteten), `timed_out`, `exit_code`,
  `before`/`after` (`waiting`, `reserved`, `failed`), `output` (letzte 20 KB).
- `409`, wenn die Queue der Installation schon läuft; `401` bei falschem Key; `500` bei Fehlern.

Empfohlen in jeder Installation: `CRAFT_RUN_QUEUE_AUTOMATICALLY=false`, damit CP-Aufrufe keine
eigenen Runner starten.

## Compatibility
Only works/tested with Craft CMS 5.x

## roadmap / ideas
- domain check
- spf check
- ~~licence infos~~
- ~~history (uptime)~~
- default dashboard widgets
  - ~~contact~~
  - ~~techradar~~
  - ~~urgent informations~~
  - ~~diff.blog~~
- start que from dashboard
- empty cache from dashboard
- ~~go directly to /admin~~
- 
