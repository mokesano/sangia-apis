# Citation by DOI

Retrieve incoming citations (papers that cite the article) and outgoing references for a single
article from several independent sources, deduplicated by DOI.

**Method:** `GET`  
**Path:** `/api/v1/citation/doi`  
**Auth:** `X-API-Key` required  
**Timeout:** 90 seconds. Sources are called **concurrently** (curl_multi) in three rounds, so a
request normally takes as long as the slowest source (a few seconds), not the sum of all calls.

Use this endpoint for one article (e.g. when its detail page is opened). For many DOIs at once
(citation counts, references and citing works for background crawling) use
[`POST /api/v1/citation/batch`](citation-batch.md).

---

## Data Sources

| Round | Source | What it provides |
|-------|--------|-----------------|
| 1 | **Crossref** | Metadata, citation count (`is-referenced-by-count`), reference list |
| 1 | **OpenAlex** | Work id, total citation count, citations per year, referenced works |
| 1 | **OpenCitations** | Citing DOIs and referenced DOIs |
| 1 | **Semantic Scholar** | Citing papers and references (DOI, title, year) |
| 1 | **PubMed** | DOI → PMID |
| 2 | **OpenAlex** | Citing works (titles, years, authors) and DOIs of referenced works |
| 2 | **PubMed** | Cited-by PMIDs (PMC) |
| 3 | **PubMed** | Summaries of the citing PMIDs |

No caching: results are returned directly; Sangia Sciecola stores them in its database.

---

## Query Parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `doi` | string | Yes | — | DOI of the article (e.g. `10.1234/example`) |
| `limit` | int | No | `15` | Citing papers per source (1–200), or `0` for **all**: OpenAlex (cursor) and Semantic Scholar (offset) are paged until done or ~45 s; whatever OpenAlex has left is returned as `openalex_next_cursor` |

---

## Response

```json
{
  "status": "success",
  "doi": "10.1234/example",
  "article_metadata": {
    "title": "Solar Panel Adoption in Rural Java",
    "authors": ["Budi Santoso", "Ani Wijaya"],
    "publication_year": 2023,
    "journal": "Renewable Energy",
    "issn": "0960-1481",
    "volume": "210", "issue": "3", "pages": "120-135",
    "abstract": "This study examines...",
    "publisher": "Elsevier",
    "type": "journal-article",
    "is_referenced_by": 42,
    "references_count": 38
  },
  "citation_counts": { "opencitations": 12, "semantic_scholar": 9, "openalex": 45, "pubmed": 0, "crossref": 42, "best": 45 },
  "counts_by_year": { "2023": 10, "2024": 22, "2025": 13 },
  "consolidated": [
    { "doi": "10.5678/citing-1", "title": "Rural electrification analysis", "year": 2024,
      "authors": ["..."], "citation_count": 3, "sources": ["openalex", "opencitations"] }
  ],
  "total_unique": 28,
  "references": [
    { "doi": "10.9999/ref-1", "title": "An energy transition study", "year": 2021,
      "sources": ["crossref", "openalex"] }
  ],
  "references_count": 38,
  "openalex_id": "W2741809807",
  "openalex_next_cursor": null,
  "complete": true,
  "per_source": { "opencitations": [], "semantic_scholar": [], "openalex": [], "pubmed": [] },
  "api_version": "v2.2-parallel",
  "data_source": "external_apis",
  "raw_data": { "doi": "10.1234/example", "metadata": {}, "counts": {}, "fetched_at": "2026-12-24T00:00:00+07:00" }
}
```

- `citation_counts.openalex` is OpenAlex's total `cited_by_count`, not only the returned page.
- `consolidated` lists each citing paper once (by DOI) with every source that found it; entries
  without a DOI follow at the end, unmerged.
- `references` lists each referenced DOI once (all of them); references without a DOI are omitted.
- With `limit=0`, `complete` is `false` when paging stopped at the time budget; continue the
  OpenAlex list with [`GET /api/v1/citation/citing`](citation-citing.md) and `openalex_next_cursor`.

---

## Error Responses

| Code | Message | Cause |
|------|---------|-------|
| 400 | `doi is required` | Missing or invalid `doi` (must start with `10.`) |
| 404 | `No metadata or citations found for DOI …` | DOI unknown to every source, or all sources unreachable |
