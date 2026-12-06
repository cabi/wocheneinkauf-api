# API documentation

This directory is the specification of the shopping-list API. It describes
the existing Python implementation at `/home/carsten/Projects/wocheneinkauf-api-docker/`
and the planned PHP port at `/home/carsten/Projects/wocheneinkauf/`.

Read in order:

| File | Content | Status |
|---|---|---|
| `01-spec.md` | The normative API specification: all endpoints with auth, request fields, limits, errors, side effects and tests; cross-cutting semantics (configuration, codes, duplicates, revisions, photos, transfers, bundles, rate limits, privacy, web serving); portability notes; the error catalogue | Verified against the Python source, December 2026 |
| `02-openapi.yaml` | Machine-readable OpenAPI 3.1 version of the spec | Consistent with `01-spec.md`; lints clean with `docs/redocly.yaml` |
| `03-c4.md` | Architecture diagrams: context, container, components, and the message flows | Diagrams render; rules match `01-spec.md` |
| `04-state.md` | State diagrams for lists, items, photos, transfers, bundles, waiters and rate limits | Diagrams render; rules match `01-spec.md` |
| `05-glossary.md` | Every term used in the spec, with its source | All citations within the real file bounds |
| `06-open-questions.md` | Decisions to make in the PHP port | Kept current |

How the spec is used:

- Every claim in the spec cites the Python file and line range it comes from.
  Check the cited range before changing the claim.
- The pytest names listed under each endpoint and in the error catalogue are
  the acceptance map: each of them becomes a Pest test in the port.
- The wire format (statuses, `detail` strings, JSON shapes, headers) is
  normative. The portability notes name the implementation choices of the
  target stack; the open questions name what still needs a decision.
- The spec does not modify the Python implementation. All changes stay in
  this repository's `docs/` directory.

Regenerate checks:

```bash
npx -y @redocly/cli lint docs/02-openapi.yaml --config docs/redocly.yaml
```

The Mermaid diagrams in `03-c4.md` and `04-state.md` render with
`npx -y @mermaid-js/mermaid-cli` (see the task runbook for the Playwright
Chromium setup).
