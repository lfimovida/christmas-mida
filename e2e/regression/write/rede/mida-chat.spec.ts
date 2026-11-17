import { test, expect } from "../../../fixtures/test";
import { gotoReady } from "../../../helpers/wait.helper";
import { dismissHomepagePopups } from "../../../helpers/homepage.helper";
import { expectNoPageErrors } from "../../../helpers/page-errors.helper";

// LF-100700 — smoke pré-deploy: a Mida responde a uma pergunta (uma chamada
// ao fornecedor de IA, conta de uma mensagem no limite diário do CEO de
// teste). Só na staging (escrita): enviar uma mensagem é um POST. MIDA_ENABLED=true
// na lf-staging-authz desde 10/11 (Release & Ops); chave Azure partilhada dev/staging.
test.describe("Mida — responde a uma pergunta", { tag: "@predeploy" }, () => {
    // Na staging a Mida vê-se só por CEO/SuperAdmin/Marketing/3D Designer.
    test.use({ role: "ceo" });

    test("o CEO abre a Mida, pergunta e recebe uma resposta", async ({
        page,
        pageErrors,
    }) => {
        await gotoReady(page, "/pagina-inicial");
        await dismissHomepagePopups(page);

        await page
            .getByRole("button", { name: "Abrir assistente Mida" })
            .click();
        const panel = page.getByRole("dialog");
        await expect(panel).toBeVisible();

        // Pergunta com ferramenta (get_process_pipeline_counts), sugerida pela área
        // Mida (t3m, 10/11): um «olá» nunca exercita as ferramentas.
        const question = "Quantos processos estão em cada fase?";
        const reply = page.waitForResponse(
            (r) =>
                /\/web-api\/mida\/conversations\/\d+\/messages(\/stream)?$/.test(
                    new URL(r.url()).pathname,
                ) && r.request().method() === "POST",
            { timeout: 90_000 },
        );
        await panel.getByPlaceholder("Escreva a sua mensagem…").fill(question);
        await panel.getByRole("button", { name: "Enviar" }).click();

        const response = await reply;
        // O pedido em si tem de ser aceite. No endpoint de streaming um erro do
    // fornecedor (ex.: 429 do deployment partilhado de dev/staging, 30k TPM) chega
    // como HTTP 200 + `event: error`: é a verificação dos números, abaixo, que o
    // apanha. O predeploy.sh repete os ficheiros falhados uma vez ao fim de ~90 s.
    expect(response.status(), 'o pedido à Mida falhou').toBe(200);

        // A pergunta fica no painel e, a seguir, uma resposta da Mida com texto.
        await expect(panel.getByText(question)).toBeVisible();
        const answer = panel
            .locator("div.justify-start")
            .filter({ hasText: /\p{L}{3,}/u })
            .last();
        await expect(answer).toBeVisible({ timeout: 90_000 });
        await expect(
            panel.getByText("Ocorreu um erro ao contactar a Mida"),
        ).toHaveCount(0);
        // A resposta traz números (as contagens por fase).
        await expect(answer).toContainText(/\d/, { timeout: 90_000 });

        expectNoPageErrors(pageErrors);
    });
});
