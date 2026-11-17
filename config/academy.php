<?php

use App\Support\EnvDefault;

return [

    /*
    |--------------------------------------------------------------------------
    | Academia — video uploads (LF-100061)
    |--------------------------------------------------------------------------
    |
    | App-side cap, in megabytes, for each video file uploaded to an Academia
    | module. The limit actually enforced (and shown to the user) is the
    | minimum of this value and PHP's own upload_max_filesize/post_max_size —
    | see App\Support\UploadLimit. Keep dev environments low (e.g. 64) and
    | production at 2048 (2 GB) once the server-side PHP limits allow it.
    |
    */

    'video_max_upload_mb' => (int) env('ACADEMY_VIDEO_MAX_UPLOAD_MB', 512),

    /*
    |--------------------------------------------------------------------------
    | Academia — auto-send tests (LF-258)
    |--------------------------------------------------------------------------
    |
    | The academy:auto-send-tests command only auto-completes training sessions
    | ('aula') whose end_time falls inside a bounded window ending "now". This
    | lookback (in hours) is the LOWER bound of that window — it prevents the
    | first cron run after a deploy from sweeping the entire historic backlog
    | and blasting a real quiz email for months-old aulas. Keep it small
    | (a couple of days at most); the scheduler runs every few minutes so a
    | short window still catches every session as it ends.
    |
    | ACADEMY_AUTO_SEND_FLOOR (optional, Y-m-d or a full datetime) is a hard
    | absolute floor — set it to the deploy date so nothing before go-live is
    | ever touched, regardless of the lookback.
    |
    */

    'auto_send_lookback_hours' => (int) env('ACADEMY_AUTO_SEND_LOOKBACK_HOURS', 48),

    'auto_send_floor' => env('ACADEMY_AUTO_SEND_FLOOR'),

    /*
    |--------------------------------------------------------------------------
    | Academia → Consultor (LF-100170)
    |--------------------------------------------------------------------------
    |
    | Fraction of a quiz's maximum score that counts as a pass. When a trainee
    | holds a passing attempt for every active module of their profile that
    | has an active quiz, the pre-filled consultant contract is generated and
    | the sign-and-return flow starts. Same 50% default the "trainee reproved"
    | warning (LF-072) already uses.
    |
    */

    'contract_passing_threshold' => (float) env('ACADEMY_CONTRACT_PASSING_THRESHOLD', 0.5),

    /*
    |--------------------------------------------------------------------------
    | Academia → Consultor — retenção da cópia do BI/CC (LF-100185)
    |--------------------------------------------------------------------------
    |
    | A cópia do documento de identificação que o formando entrega com o
    | contrato assinado existe para UM fim: conferir a assinatura. Assim que a
    | Academia decide (validar ou rejeitar), o ficheiro é apagado do disco
    | privado na hora e fica só o registo de que foi conferido, por quem e
    | quando (id_document_purged_at + validated_by/rejected_by).
    |
    | Quem entrega e nunca chega a ser decidido não pode ficar com o BI no
    | disco para sempre: o comando agendado academy:purge-contract-id-documents
    | apaga a cópia de qualquer entrega com mais de N dias sem decisão. N é
    | este valor, em dias, contados a partir da entrega (submitted_at).
    |
    | Por defeito 30 dias — a proposta do cartão LF-100185 é 90; a L&F decide e
    | ACADEMY_CONTRACT_ID_RETENTION_DAYS muda-o sem alterar código. Um valor
    | <= 0 é ignorado (o comando recusa-se a correr com uma janela inválida em
    | vez de apagar tudo).
    |
    */

    'contract_id_document_retention_days' => (int) env('ACADEMY_CONTRACT_ID_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Academia → Consultor — retenção do contrato de quem não foi convertido (LF-1159)
    |--------------------------------------------------------------------------
    |
    | O contrato de consultor — a minuta pré-preenchida e o PDF assinado que o
    | formando devolve — guarda nome, NIF, número de CC, morada e IBAN.
    |
    | De quem FOI convertido, fica: há uma relação contratual e obrigações
    | fiscais que lhe dão finalidade. De quem nunca chegou a consultor, não há
    | finalidade nenhuma — é um documento de identificação completo guardado sem
    | prazo. Passados N dias sobre a última coisa que aconteceu no contrato
    | (rejeição, entrega ou geração da minuta — a Academia não tem estado de
    | desistência), o mesmo comando agendado que trata do BI/CC apaga os
    | ficheiros e deixa a marca na linha.
    |
    | Por defeito 180 dias, e NECESSARIAMENTE mais do que a janela do BI/CC.
    | 180 e não 90: o cartão do BI/CC (LF-100185) propôs 90 dias para ESSA
    | janela, e com o contrato também em 90 bastava a L&F adotar a proposta do
    | próprio cartão para o comando se recusar a correr — e deixar de apagar as
    | cópias do BI/CC. O contrato tem de ficar acima de qualquer valor plausível
    | para o BI/CC.
    | A ordem não é um gosto: quando a cópia do BI/CC expira sem decisão, o
    | LF-100185 mantém a entrega viva e pede ao formando que entregue de novo —
    | o que exige que o CONTRATO ainda esteja no disco. Com as duas janelas
    | iguais, a mesma passagem que expira o BI/CC apaga o contrato, o
    | acceptsSubmission() passa a false e esse pedido de nova entrega morre à
    | nascença (é o que o teste do #289 apanha).
    |
    | ⚠️ Decisão da L&F em aberto, como a do LF-100185: o cartão LF-1159 pede
    | «um prazo curto, meses e não anos». Muda-se por
    | ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS, sem tocar em código, mas
    | deixando-a sempre acima da janela do BI/CC. Um valor <= 0 é inválido e o
    | comando recusa-se a correr (não apaga nada), em vez de cair no defeito sem
    | ninguém dar por isso.
    |
    */

    'unconverted_contract_retention_days' => (int) env('ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS', 180),

    /*
    |--------------------------------------------------------------------------
    | Local de celebração do contrato de consultor (LF-1509)
    |--------------------------------------------------------------------------
    |
    | O fecho da minuta diz «celebrado em <local>, com data de <data>». O local
    | é a localidade da sede da primeira outorgante, a que o próprio modelo já
    | indica na cláusula de abertura (Rua Padre Américo n.º 300, Vila Real).
    | Muda-se por ACADEMY_CONTRACT_PLACE sem tocar em código. Um valor vazio
    | conta como não definido (EnvDefault::get) e volta a Vila Real; para o
    | campo sair em branco, para preencher à mão, usar ACADEMY_CONTRACT_PLACE=(empty).
    |
    */

    'contract_place' => EnvDefault::get('ACADEMY_CONTRACT_PLACE', 'Vila Real'),

    /*
    |--------------------------------------------------------------------------
    | Leitura do Cartão de Cidadão para a minuta (LF-1509)
    |--------------------------------------------------------------------------
    |
    | Quando a candidatura não tem o n.º do CC, a validade, o NIF, o nome ou a
    | data de nascimento, a cópia do CC que o formando já carregou (cc_frente /
    | cc_verso) é lida UMA vez pelo mesmo deployment Azure OpenAI da Mida e da
    | FINE, antes de o formando confirmar os dados. Desligado por omissão: as
    | imagens de um documento de identificação saem para o Azure, e isso liga-se
    | de propósito (ACADEMY_CONTRACT_CC_READING_ENABLED=true). Desligado, o
    | formulário de confirmação continua a aparecer e pede o que faltar.
    |
    */

    'contract_cc_reading_enabled' => (bool) EnvDefault::get('ACADEMY_CONTRACT_CC_READING_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Recrutamento — retenção do currículo (LF-319)
    |--------------------------------------------------------------------------
    |
    | O formulário público de recrutamento recebe o currículo do candidato. O
    | currículo serve para UM fim: decidir a candidatura. De quem é inscrito na
    | Academia (inscrito, em formação ou concluído), fica. De quem fica
    | pendente ou é recusado, o comando agendado academy:purge-candidate-cvs
    | apaga-o (ficheiro e linha) passados N dias sobre o envio. N é este valor.
    |
    | Por defeito 180 dias (6 meses), que é também o prazo que o formulário
    | anuncia ao candidato: a página lê este mesmo valor. ⚠️ Decisão da L&F em
    | aberto; muda-se por ACADEMY_CANDIDATE_CV_RETENTION_DAYS sem tocar em
    | código. Lido por EnvDefault::get: a Coolify passa uma variável vazia como
    | "" e "" tem de valer o defeito, nunca 0. Um valor <= 0 é inválido e o
    | comando recusa-se a correr (não apaga nada).
    |
    */

    /*
    | Recrutamento — limite do formulário público (LF-319). Cada envio guarda até
    | 5 MB no disco privado; o `public-forms` (20/min por IP) deixava encher o
    | disco. Por IP (middleware, conta todos os envios): 10 por hora. Por email
    | (no controlador, conta só candidaturas guardadas, para um terceiro que
    | saiba o email não bloquear o candidato com envios inválidos): 3 por dia.
    */

    'recruitment_form_per_ip_per_hour' => (int) EnvDefault::get('RECRUITMENT_FORM_PER_IP_PER_HOUR', 10),

    'recruitment_form_per_email_per_day' => (int) EnvDefault::get('RECRUITMENT_FORM_PER_EMAIL_PER_DAY', 3),

    'candidate_cv_retention_days' => (int) EnvDefault::get('ACADEMY_CANDIDATE_CV_RETENTION_DAYS', 180),

];
