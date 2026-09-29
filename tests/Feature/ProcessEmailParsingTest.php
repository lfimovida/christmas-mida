<?php

namespace Tests\Feature;

use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\ImapClient;
use App\Services\ProcessEmail\MimeParser;
use App\Services\ProcessEmail\ProcessEmailSummarizer;
use Tests\TestCase;

/**
 * LF-100372 — ler um email para o que a plataforma guarda (texto, anexos,
 * cabeçalhos de correlação), e decidir que anexos podem chegar ao disco.
 */
class ProcessEmailParsingTest extends TestCase
{
    public function test_multipart_with_encoded_subject_quoted_printable_latin1_and_a_pdf(): void
    {
        $pdf = "%PDF-1.4\n% FINE BPI\n%%EOF\n";
        $raw = "From: =?UTF-8?Q?Jo=C3=A3o_Gestor?= <Joao.Gestor@BPI.test>\r\n"
            . "To: \"Silva, Ana\" <ana@lfimovida.pt>, outro@lfimovida.pt\r\n"
            . "Subject: =?UTF-8?B?UmU6IFtMRi01MDAxXSBTaW11bGHDp8Ojbw==?=\r\n"
            . "Message-ID: <abc.123@bpi.test>\r\n"
            . "In-Reply-To: <lf.7.xyz@lfimovida.pt>\r\n"
            . "References: <a@x.test> <lf.7.xyz@lfimovida.pt>\r\n"
            . "Date: Mon, 28 Sep 2026 10:15:00 +0000 (UTC)\r\n"
            . "Content-Type: multipart/mixed; boundary=\"XYZ\"\r\n\r\n"
            . "--XYZ\r\n"
            . "Content-Type: text/plain; charset=ISO-8859-1\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . "Segue a simula=E7=E3o.\r\n"
            . "--XYZ\r\n"
            . "Content-Type: application/pdf\r\n"
            . "Content-Disposition: attachment; filename*=UTF-8''FINE%20Jo%C3%A3o.pdf\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($pdf))
            . "--XYZ--\r\n";

        $email = MimeParser::parse($raw);

        $this->assertSame('Re: [LF-5001] Simulação', $email->subject);
        $this->assertSame('joao.gestor@bpi.test', $email->fromEmail);
        $this->assertSame('João Gestor', $email->fromName);
        $this->assertSame(['ana@lfimovida.pt', 'outro@lfimovida.pt'], array_column($email->to, 'email'));
        $this->assertSame('Silva, Ana', $email->to[0]['name']);
        $this->assertSame('abc.123@bpi.test', $email->messageId);
        $this->assertSame('lf.7.xyz@lfimovida.pt', $email->inReplyTo);
        $this->assertSame(['lf.7.xyz@lfimovida.pt', 'a@x.test'], $email->references);
        $this->assertSame('Segue a simulação.', $email->text);
        $this->assertCount(1, $email->attachments);
        $this->assertSame('FINE João.pdf', $email->attachments[0]['filename']);
        $this->assertSame($pdf, $email->attachments[0]['content']);
        $this->assertSame('2026-09-28 10:15', $email->date->format('Y-m-d H:i'));
    }

    public function test_html_only_email_becomes_text_without_scripts(): void
    {
        $raw = "From: a@b.test\r\nSubject: x\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
            . "<html><head><style>p{}</style></head><body><p>Olá&nbsp;Ana,</p><script>alert(1)</script><p>Valor: 1.500&euro;</p></body></html>";

        $email = MimeParser::parse($raw);

        $this->assertStringContainsString("Olá Ana,", $email->text);
        $this->assertStringContainsString('Valor: 1.500€', $email->text);
        $this->assertStringNotContainsString('alert', $email->text);
        $this->assertStringNotContainsString('<', $email->text);
    }

    public function test_an_inline_signature_image_is_not_an_attachment(): void
    {
        $png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 20);
        $raw = "From: a@b.test\r\nSubject: x\r\nContent-Type: multipart/related; boundary=R\r\n\r\n"
            . "--R\r\nContent-Type: text/plain\r\n\r\nTexto\r\n"
            . "--R\r\nContent-Type: image/png\r\nContent-ID: <logo@banco>\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode($png) . "\r\n--R--\r\n";

        $this->assertSame([], MimeParser::parse($raw)->attachments);
        $this->assertSame('Texto', MimeParser::parse($raw)->text);
    }

    public function test_attachment_inspection_trusts_bytes_not_names(): void
    {
        $pdf = "%PDF-1.7\n...";
        $this->assertSame(['application/pdf', null], AttachmentStore::inspect($pdf, 'FINE.pdf'));
        // Um PDF com nome .png: a extensão contradiz o conteúdo.
        $this->assertSame([null, 'extension_mismatch'], AttachmentStore::inspect($pdf, 'foto.png'));
        // Um executável disfarçado de PDF.
        $this->assertSame([null, 'executable'], AttachmentStore::inspect("MZ\x90\0binary", 'FINE.pdf'));
        // HTML/SVG com um nome qualquer: nunca chega ao disco.
        $this->assertSame([null, 'executable'], AttachmentStore::inspect('<svg onload="x()"></svg>', 'img.pdf'));
        $this->assertSame([null, 'type_not_allowed'], AttachmentStore::inspect("PK\x03\x04docx", 'contrato.docx'));
        $this->assertSame([null, 'too_large'], AttachmentStore::inspect('%PDF-' . str_repeat('a', AttachmentStore::MAX_BYTES), 'x.pdf'));
        $this->assertSame([null, 'empty'], AttachmentStore::inspect('', 'x.pdf'));
    }

    public function test_display_names_cannot_escape_the_directory(): void
    {
        $this->assertSame('passwd', AttachmentStore::safeDisplayName('../../etc/passwd'));
        $this->assertSame('a.pdf', AttachmentStore::safeDisplayName("..\\..\\a.pdf"));
        $this->assertNull(AttachmentStore::safeDisplayName(' . '));
    }

    public function test_imap_list_lines_are_read_with_flags_and_quoted_names(): void
    {
        $this->assertSame(
            [['\\hasnochildren', '\\sent'], '.', 'INBOX.Itens Enviados'],
            ImapClient::parseListItem(['text' => '* LIST (\\HasNoChildren \\Sent) "." "INBOX.Itens Enviados"', 'literals' => []])
        );
        $this->assertSame(
            [[], '/', 'Enviados'],
            ImapClient::parseListItem(['text' => '* LIST () "/" {LITERAL}', 'literals' => ['Enviados']])
        );
        $this->assertSame('1-Sep-2026', ImapClient::imapDate(new \DateTimeImmutable('2026-09-01')));
    }

    public function test_what_goes_to_the_ai_is_redacted(): void
    {
        $text = 'Olá, o NIF 245678913 e IBAN PT50 0002 0123 1234 5678 9015 4, tel 912 345 678, email joana@cliente.test. Montante 150000.';
        $out = ProcessEmailSummarizer::redact($text);

        $this->assertStringContainsString('Montante 150000', $out);
        $this->assertStringNotContainsString('245678913', $out);
        $this->assertStringNotContainsString('PT50', $out);
        $this->assertStringNotContainsString('912 345 678', $out);
        $this->assertStringNotContainsString('joana@', $out);
        $this->assertStringContainsString('[NIF]', $out);
        $this->assertStringContainsString('[IBAN]', $out);
    }

    public function test_quoted_history_is_left_out_of_the_summary_input(): void
    {
        $body = "Aprovado pelo comité.\n\nEm 27/09/2026, Ana escreveu:\n> pedido antigo com NIF";
        $this->assertSame('Aprovado pelo comité.', ProcessEmailSummarizer::withoutQuotes($body));
    }
}
