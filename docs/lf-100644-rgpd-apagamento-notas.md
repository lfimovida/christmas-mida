# LF-100644 — apagamento RGPD de leads: notas

Decisões do André (TalkBawt #61, 10/11/2026): não há procedimento de revisão nem backfill. Os primeiros pedidos reais são verificados à mão.

- **Memórias por confirmar:** a Mida não apaga uma memória se o nome não prova a identidade ou se a memória mudou antes da repetição. O ID fica em `lead_deletions.mida_memory_review_ids` e há um aviso no log (`LF-100644: memórias da Mida…`) e no `mida:reconcile-erasures`.
- **`mida_purged_at` não quer dizer «tudo apagado»:** quer dizer que o varrimento automático terminou. Os pedidos com memórias por confirmar são as linhas com `mida_memory_review_ids IS NOT NULL`.
- **Rotação da `APP_KEY`:** as impressões digitais das memórias (`LeadDeletion::memoryFingerprint`) são HMAC com a `APP_KEY`. Se a chave rodar, todos os apagamentos de memórias pendentes deixam de coincidir e vão para confirmação (as memórias ficam, não são apagadas).
- **Sem backfill:** só os apagamentos feitos depois do deploy marcam `real_estate_leads.erased_at`. As linhas anonimizadas antes não ficam protegidas pelo trigger `real_estate_leads_erased_fence`.
