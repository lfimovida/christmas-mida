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

## Ingesting

```bash
php artisan mida:ingest-docs              # ingest changed/new docs
php artisan mida:ingest-docs --force      # re-embed everything
php artisan mida:ingest-docs --dry-run    # parse + chunk only, no embeddings/DB
```

Ingestion is idempotent: a document is re-embedded only when its file checksum
changes (RVS ships a new version) or `--force` is passed. Requires the Azure
`text-embedding-3-small` deployment (`MIDA_AZURE_EMBEDDING_DEPLOYMENT`).

## Updating to a new version

Drop the new PDF in here (keep the convention, bump the `V` number), remove the
superseded file, then run `php artisan mida:ingest-docs`. The slug is keyed on
type + product code, so a new version replaces the old document and its chunks.
