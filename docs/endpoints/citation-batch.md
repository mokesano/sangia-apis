# Citation Batch

Citation counts, outgoing references and citing works for up to **50 DOIs per request**, from
OpenAlex and Crossref only. There is no cap: every reference is resolved, and citing works come
in pages of 200 with a `citing_next_cursor` to fetch the rest through
[`GET /api/v1/citation/citing`](citation-citing.md). Built for background crawling: Sangia Sciecola's app cron calls it
for every article in its database and stores the results (no caching on either side).

**Method:** `POST`  
**Path:** `/api/v1/citation/batch`  
**Auth:** `X-API-Key` required  
**Timeout:** 90 seconds (typically a few seconds to ~20 s for 50 DOIs)

The full multi-source citing list for one article (OpenCitations, Semantic Scholar, PubMed as
well) stays on [`GET /api/v1/citation/doi`](citation-doi.md).

---

## How it works

| Round | Request | Purpose |
|-------|---------|---------|
| 1 | OpenAlex `GET /works?filter=doi:A\|B\|…` (one request) | id, `cited_by_count`, `counts_by_year`, `referenced_works` |
| 1 | Crossref `GET /works?filter=doi:A,doi:B,…` (one request) | `is-referenced-by-count`, `reference` |
| 2 | OpenAlex `GET /works?filter=openalex:W1\|W2\|…` (100 ids per request, all of them, 8 at a time) | DOIs of referenced works |
| 2 | OpenAlex `GET /works?filter=cites:W…&cursor=*` (one per work with citations, 8 at a time) | First page (200) of citing works |

If a combined request is rejected (one malformed DOI makes the source answer 400), it is retried
per DOI, concurrently, so the other DOIs are still returned. Set `OPENALEX_MAILTO` in `.env` for
OpenAlex's polite pool.

---

## Request Body

```json
{
  "dois": ["10.1234/a", "10.5678/b"],
  "references": true,
  "citing": true
}
```

| Field | Type | Required | Default | Description |
|-------|------|----------|---------|-------------|
| `dois` | string[] | Yes | — | 1–50 DOIs (`10.xxxx/…`, `https://doi.org/…` accepted) |
| `references` | bool | No | `true` | Include outgoing references |
| `citing` | bool | No | `true` | Include citing works |

---

## Response

```json
{
  "status": "success",
  "count": 2,
  "items": [
    {
      "doi": "10.1234/a",
      "found": true,
      "openalex_id": "W2741809807",
      "title": "Solar Panel Adoption in Rural Java",
      "year": 2023,
      "citation_counts": { "openalex": 45, "crossref": 42, "best": 45 },
      "counts_by_year": { "2023": 10, "2024": 22, "2025": 13 },
      "references": [ { "doi": "10.9999/ref-1", "title": "…", "year": 2021, "sources": ["crossref", "openalex"] } ],
      "references_count": 38,
      "citing": [ { "doi": "10.5678/c-1", "title": "…", "year": 2025, "sources": ["openalex"] } ],
      "citing_total": 45,
      "citing_next_cursor": null
    }
  ],
  "invalid": [],
  "sources": { "openalex": "ok", "crossref": "ok" },
  "elapsed_ms": 4210,
  "api_version": "v1.1-batch",
  "data_source": "external_apis",
  "fetched_at": "2026-12-24T18:00:00+07:00"
}
```

- `found: false` — neither OpenAlex nor Crossref knows the DOI.
- A count is missing from `citation_counts` when that source was unavailable or did not know the DOI.
- `citing_next_cursor` — not null when the work has more than 200 citing works: pass it to
  `GET /api/v1/citation/citing?doi=…&cursor=…` until it comes back null.

---

## Error Responses

| Code | Message | Cause |
|------|---------|-------|
| 400 | `dois is required …` / `at most 50 DOIs per request` | Missing, empty, or too many DOIs |
| 400 | `dois must contain 1–50 valid DOIs` | None of the values is a DOI |
| 502 | `OpenAlex and Crossref could not be reached` | Both sources failed; nothing was returned |
