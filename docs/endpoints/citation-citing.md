# Citation — Citing Works (paged)

The next pages of works citing one DOI, from OpenAlex, using its cursor pagination
(200 per page). Used after [`POST /api/v1/citation/batch`](citation-batch.md) or
[`GET /api/v1/citation/doi?limit=0`](citation-doi.md) returned a cursor, so every citing work
of every article can be stored — no cap.

**Method:** `GET`  
**Path:** `/api/v1/citation/citing`  
**Auth:** `X-API-Key` required  
**Timeout:** 120 seconds

---

## Query Parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `doi` | string | Yes | — | DOI of the cited article |
| `openalex_id` | string | No | — | OpenAlex work id (`W…`); skips the DOI lookup |
| `cursor` | string | No | `*` | `citing_next_cursor` / `openalex_next_cursor` / `next_cursor` from a previous call |
| `pages` | int | No | `5` | Pages to fetch in this call (1–25, i.e. up to 5,000 works) |

---

## Response

```json
{
  "status": "success",
  "doi": "10.1234/a",
  "openalex_id": "W2741809807",
  "total": 1840,
  "count": 1000,
  "items": [ { "doi": "10.5678/c-1", "title": "…", "year": 2025, "sources": ["openalex"] } ],
  "next_cursor": "IlsxNjA5MzcyODAwMDAwLCAnaHR0cHM6Ly9vcGVuYWxleC5vcmcvVzI0ODg0OTk5MjInXSI=",
  "complete": false,
  "elapsed_ms": 3120,
  "data_source": "openalex"
}
```

Call again with `cursor = next_cursor` until `complete` is `true` (`next_cursor` null).
If OpenAlex fails after the first page, the pages already fetched are returned with the cursor
to resume from.

---

## Error Responses

| Code | Message | Cause |
|------|---------|-------|
| 400 | `doi is required` | Missing or invalid `doi` |
| 404 | `DOI … not found in OpenAlex` | OpenAlex does not know the DOI |
| 404 | `DOI … not found in OpenAlex` | Only when OpenAlex itself answers 404 |
| 429 | `OpenAlex rate limit or daily budget exceeded (HTTP 429)` | OpenAlex daily budget used up; `retry_after` (seconds) when OpenAlex sends it. The cursor stays valid — call again later |
| 502 | `OpenAlex rejected the API key (HTTP 401/403)` | `OPENALEX_API_KEY` missing or invalid |
| 502 | `OpenAlex answered HTTP …` | Other OpenAlex failure on the first page |
| 504 | `OpenAlex could not be reached (timeout or network error)` | Network or timeout |

Error bodies include `upstream` and `upstream_status` (OpenAlex's own HTTP code).
OpenAlex requires an API key since 13 Feb 2026: set `OPENALEX_API_KEY` in `.env`.
