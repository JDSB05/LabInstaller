<?php
// Excerpt from public/installer_log.php — what the server does when an agent reports an install result.
// Each failure moves the PC one step up the strategy ladder (normal -> force -> purge); only when
// self-repair is exhausted is a human alerted.


$proximaEstrategia = 'normal';
$tentativas        = 0;
$desistiu          = false;

// ── Estado por computador + escalonamento da auto-reparacao ──────────────────
if ($pc_id && $lab_id && !$semPacote && $package !== '') {
    $apl = $db->one(
        "SELECT id FROM LabApl WHERE fk_laboratorio = :lab AND nome = :n AND versao = :v",
        [':lab' => (int)$lab_id, ':n' => $package, ':v' => $version]
    );

    if ($apl) {
        $labapl_id = (int)$apl['id'];
        $actual = $db->one(
            "SELECT tentativas, desistiu FROM ComputadorApl
             WHERE fk_computador = :pc AND fk_labapl = :apl",
            [':pc' => (int)$pc_id, ':apl' => $labapl_id]
        );
        $tentativasAntes = (int)($actual['tentativas'] ?? 0);

        if ($sucesso) {
            // Resolveu-se — limpar o contador e a bandeira de desistencia.
            $tentativas = 0;
            $db->run(
                "INSERT INTO ComputadorApl
                    (fk_computador, fk_labapl, status, instalado, ultima_atualizacao,
                     erro, tentativas, estrategia, desistiu, primeira_falha)
                 VALUES (:pc, :apl, :st, 1, CURRENT_TIMESTAMP, NULL, 0, 'normal', 0, NULL)
                 ON CONFLICT(fk_computador, fk_labapl) DO UPDATE SET
                    status = excluded.status, instalado = 1,
                    ultima_atualizacao = CURRENT_TIMESTAMP,
                    erro = NULL, tentativas = 0, estrategia = 'normal',
                    desistiu = 0, primeira_falha = NULL",
                [':pc' => (int)$pc_id, ':apl' => $labapl_id, ':st' => $status]
            );

        } elseif ($falha) {
            $tentativas = $tentativasAntes + 1;

            // Escada de estrategias: cada falha sobe um degrau.
            //   normal -> force -> purge -> (desiste)
            $escada = ['normal', 'force', 'purge'];
            $desistiu = $tentativas >= (int)ALERT_AFTER_ATTEMPTS;
            $proximaEstrategia = $desistiu
                ? 'nenhuma'
                : ($escada[min($tentativas, count($escada) - 1)]);

            $db->run(
                "INSERT INTO ComputadorApl
                    (fk_computador, fk_labapl, status, instalado, ultima_atualizacao,
                     erro, tentativas, estrategia, desistiu, primeira_falha)
                 VALUES (:pc, :apl, :st, 0, CURRENT_TIMESTAMP, :err, :t, :estr, :des, CURRENT_TIMESTAMP)
                 ON CONFLICT(fk_computador, fk_labapl) DO UPDATE SET
                    status = excluded.status, instalado = 0,
                    ultima_atualizacao = CURRENT_TIMESTAMP,
                    erro = excluded.erro,
                    tentativas = :t, estrategia = :estr, desistiu = :des,
                    primeira_falha = COALESCE(ComputadorApl.primeira_falha, CURRENT_TIMESTAMP)",
                [
                    ':pc' => (int)$pc_id, ':apl' => $labapl_id, ':st' => $status,
                    ':err' => ($detalhe ?: $status), ':t' => $tentativas,
                    ':estr' => $proximaEstrategia, ':des' => $desistiu ? 1 : 0,
                ]
            );

            // So agora — depois de esgotar a auto-reparacao — e que alguem e incomodado.
