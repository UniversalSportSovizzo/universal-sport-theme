# Schema JSON Universale — Calcio Universale EISI (`schema_version: "1.0"`)

Documento di riferimento per **Calcio Universale → Importa / Esporta JSON** (`inc/sport/importer.php`).
Lo schema è **100% speculare** tra Esportatore e Importatore e rispecchia il modello snellito v1 (solo i 5 ruoli base `1..5`, nessun cartellino, fallo, tiro o sottovariante Ruolo 1).

---

## 1. Struttura generale

```json
{
  "schema_version": "1.0",
  "seasons": [],
  "competitions": [],
  "venues": [],
  "teams": [],
  "players": [],
  "staff": [],
  "matches": [],
  "manual_standings": []
}
```

- **Obbligatoria:** `"schema_version": "1.0"`.
- **Tutte le altre sezioni sono opzionali** e vengono elaborate in ordine di dipendenza.
- **Riferimenti umani:** ogni campo di collegamento (`season`, `competition`, `parent`, `venue`, `home_team`, `away_team`, `teams[]`, `player`, `staff[]`) accetta:
  - `string` (slug oppure nome leggibile, matching case-insensitive),
  - `int` (ID WordPress), oppure
  - `object` `{ "id"?, "slug"?, "name"? }`.
- **Modalità entità mancanti (selezionabile al Dry-Run):**
  - **Modalità rigorosa (`strict`)**: blocca se un'entità referenziata non esiste né è definita nello stesso JSON.
  - **Crea automaticamente (`auto_create`)**: crea al volo stagioni, competizioni, campi, squadre, giocatori (inferendo il ruolo `1..5` dalla prima cifra della maglia se omesso) e staff mancanti.

---

## 2. Specifiche delle Sezioni

### `seasons`
```json
{ "slug": "2025-2026", "name": "2025/2026" }
```

### `competitions` (padri prima dei gironi figli)
```json
{
  "slug": "1-rassegna-girone-a",
  "name": "Girone A",
  "parent": "1-rassegna-calcio-universale",
  "season": "2025-2026",
  "status": "in_corso",
  "hidden": false,
  "type": "torneo_gironi",
  "standings_mode": "auto",
  "tiebreaker": "h2h_gd_gf",
  "sort_order": 1,
  "adjustments": [
    { "team": "squadra-esempio", "pts_adj": -1, "note": "Penalizzazione regolamento" }
  ]
}
```
- `status`: `"in_corso"` | `"non_iniziata"` | `"finita"`
- `type`: `"campionato"` | `"torneo_gironi"` | `"rassegna_amichevole"`
- `standings_mode`: `"auto"` | `"manual"` | `"none"`
- `tiebreaker`: `"h2h_gd_gf"` (Punti → Scontri diretti → DR → GF) | `"gd_gf_h2h"`

### `venues`
```json
{
  "slug": "palazzetto-sovizzo",
  "name": "Palazzetto di Sovizzo",
  "address": "Via degli Alpini 1, Sovizzo (VI)",
  "lat": "45.5331",
  "lng": "11.4452",
  "map_embed": "<iframe src=\"https://www.google.com/maps/embed?...\"></iframe>",
  "notes": "Ingresso atleti lato est"
}
```
> **Sicurezza:** se valorizzato, `map_embed` accetta **solo** URL/iframe HTTPS `https://www.google.com/maps/embed...`. Qualsiasi altro dominio o URL genera un **errore bloccante**.

### `teams`
```json
{
  "slug": "universal-sport-sovizzo",
  "name": "Universal Sport Sovizzo",
  "short_name": "USS",
  "colors": "Blu / Arancione",
  "competitions": ["1-rassegna-calcio-universale"]
}
```

### `players`
```json
{
  "slug": "mario-rossi",
  "name": "Mario Rossi",
  "role": 2,
  "default_number": "24",
  "teams": ["universal-sport-sovizzo"]
}
```
- `role`: intero `0..5` (`0` non impostato, `1..5` per Ruolo 1..5).

### `staff`
```json
{
  "slug": "luigi-bianchi",
  "name": "Luigi Bianchi",
  "role": "allenatore",
  "teams": ["universal-sport-sovizzo"]
}
```
- `role`: `"allenatore"` | `"vice_allenatore"` | `"primo_dirigente"` | `"secondo_dirigente"` | `"dirigente"`.

### `matches` (singola o multi-partita, upsert idempotente)
Identificazione partita esistente in ordine di priorità:
1. `id`
2. `external_key` (chiave univoca esterna, ideale per aggiornare calendario `scheduled` → `played`)
3. `slug`
4. tupla `(data YYYY-MM-DD + home_team + away_team + competition)`

Campi supportati:
```json
{
  "external_key": "rassegna-2026-g1-uss-vicenza",
  "title": "Universal Sport Sovizzo - Vicenza Universale",
  "date": "2026-04-19 15:30:00",
  "status": "played",
  "round_label": "1ª Giornata",
  "competition": "1-rassegna-girone-a",
  "season": "2025-2026",
  "venue": "palazzetto-sovizzo",
  "home_team": "universal-sport-sovizzo",
  "away_team": "vicenza-universale",
  "score": {
    "home": 7,
    "away": 4,
    "periods": {
      "q1": [2, 1],
      "q2": [1, 1],
      "q3": [2, 1],
      "q4": [2, 1],
      "ot1": null,
      "ot2": null,
      "pens": null
    },
    "decided_by": "regular",
    "own_goals_home": 0,
    "own_goals_away": 0,
    "status_note": ""
  },
  "rosters": {
    "home": [
      {
        "player": "mario-rossi",
        "player_name": "Mario Rossi",
        "number": "24",
        "role": 2,
        "played": true,
        "goals": 2,
        "penalty_goals": 0,
        "captain": true,
        "vice_captain": false
      }
    ],
    "away": []
  },
  "staff": {
    "home": ["luigi-bianchi"],
    "away": []
  },
  "links": {
    "news": "articolo-vittoria-sovizzo",
    "gallery": null,
    "tec_event": null,
    "youtube_url": "",
    "youtube_highlights_url": ""
  },
  "notes": "Gara disputata in clima di grande sportività."
}
```
- `status`: `"scheduled"` | `"played"` | `"postponed"` | `"cancelled"` | `"forfeit"` (6–0 a tavolino).
- `decided_by`: `"regular"` | `"ot"` | `"pens"`.
- `links.youtube_highlights_url`: opzionale (URL YouTube highlights, retrocompatibile con `schema_version: "1.0"`).
- **Aggiornamenti parziali sicuri:** in fase di update di una partita già esistente, i campi o lati distinta omessi dal JSON mantengono il valore già presente nel database.

### `manual_standings`
```json
[
  {
    "competition": "campionato-veneto-2025-26",
    "rows": [
      { "team": "universal-sport-sovizzo", "p": 8, "w": 6, "d": 1, "l": 1, "gf": 42, "gs": 21, "pts": 19 }
    ]
  }
]
```

---

## 3. Validazione a 2 Livelli (Dry-Run → Conferma)

- **Errori bloccanti** (impediscono l'importazione):
  - JSON malformato o `schema_version` diversa da `"1.0"`.
  - Squadra casa uguale a squadra ospite, stato gara o ruolo non valido, data non leggibile.
  - `venues[].map_embed` non Google Maps Embed HTTPS.
  - Entità mancanti in modalità rigorosa (`strict`).
- **Avvisi regolamentari non bloccanti** (segnalati in giallo nel Dry-Run):
  - Somma parziali (`q1..q4` + `ot1..ot2`) diversa dal punteggio finale.
  - Somma gol distinta + `own_goals` diversa dal punteggio della squadra.
  - Numero presenti in distinta fuori dal range ufficiale `6–12` (Regola 5).
  - Singolo giocatore in distinta con più di `12` gol su azione (esclusi rigori) nei 4 tempi regolamentari senza supplementari (Regola 8).
  - Prima cifra del numero di maglia a 2 cifre diversa dal campo `role` `1..5`.
  - Partita `forfeit` con gol individuali in distinta (vengono comunque esclusi dalla classifica marcatori).

---

## 4. Prompt rapido per AI (da referto o dettatura vocale)

Copia questo prompt quando trasformi un referto PDF/foto o una dettatura in JSON da importare:

> Genera esclusivamente un JSON valido conforme allo schema v1.0 di Calcio Universale EISI (`"schema_version": "1.0"`).
> Regole:
> - Usa SOLO i 5 ruoli base (`role`: intero `1..5`, nessuna sottovariante `1T/1C/1CT`, nessun fallo/cartellino/tiro).
> - Numeri di maglia a 2 cifre dove la prima cifra indica il ruolo (es. `"11"` = Ruolo 1, `"24"` = Ruolo 2, `"51"` = Ruolo 5).
> - Imposta `external_key` descrittivo e univoco per ogni partita (es. `"stagione-comp-data-casa-ospite"`).
> - Inserisci i parziali `q1..q4` come `[casa, ospite]` e valorizza `captain`/`vice_captain` se presenti in distinta (`K` / `VK`).
> - Se un gol della squadra è autogol avversario, usa `own_goals_home` / `own_goals_away` invece di assegnarlo a un giocatore.
> - Restituisci solo il blocco JSON pronto da incollare in **Calcio Universale → Importa / Esporta JSON**.
