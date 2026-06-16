# Mida product-docs knowledge base

Official Real Vida Seguros reference documents that feed Mida's `search_product_docs`
tool: **IPC** (Informações Pré-Contratuais) and **CG** (Condições Gerais) for each product.

## Filename convention

```
<IPC|CG>_<PRODUCT_CODE>_V<version>_<date>.pdf
```

e.g. `CG_RS_SAUDE_V10_2025_09_08.pdf`, `IPC_RSVPLENO_V16_12_01_2026.pdf`.

The ingest command parses the type, product code and version from the filename
(`app/Console/Commands/MidaIngestDocs.php` → `parseFilename`). Product codes map
to friendly names via `PRODUCT_MAP` in that command — add new codes there.

## Two steps: extract (local) → ingest (any environment)

PDF text extraction needs `pdftotext` (poppler-utils), which is **not** available
on prod (Bluehost shared hosting). So extraction is decoupled from ingestion:

1. **`mida:extract-docs`** — runs `pdftotext` + chunking and writes committed JSON
   sidecars to `extracted/<pdf-name>.json`. **Requires pdftotext; run it locally.**
2. **`mida:ingest-docs`** — embeds the chunks and stores them. Prefers the committed
   sidecar (no pdftotext), falling back to live extraction only where pdftotext
   exists. **Runs on any environment, including Bluehost.**

```bash
# Local, when adding/updating docs — regenerates sidecars (needs pdftotext):
php artisan mida:extract-docs

# Anywhere (dev/prod), after deploy — embeds + stores:
php artisan mida:ingest-docs              # ingest changed/new docs (uses sidecars)
php artisan mida:ingest-docs --force      # re-embed everything
php artisan mida:ingest-docs --dry-run    # show chunk counts, no embeddings/DB
```

Ingestion is idempotent: a document is re-embedded only when its file checksum
changes or `--force` is passed. Requires the Azure `text-embedding-3-small`
deployment (`MIDA_AZURE_EMBEDDING_DEPLOYMENT`, default already correct).

## Updating to a new version

1. Drop the new PDF here (keep the convention, bump the `V` number) and remove the
   superseded file **and its `extracted/*.json` sidecar**.
2. Run `php artisan mida:extract-docs` locally to regenerate the sidecars.
3. Commit the new PDF + regenerated sidecars.
4. After deploy, run `php artisan mida:ingest-docs`. The slug is keyed on type +
   product code, so a new version replaces the old document and its chunks.

> Note: `pdftotext` is deliberately absent from the Docker image (parity with
> Bluehost). The committed sidecars are what make ingestion work without it.
