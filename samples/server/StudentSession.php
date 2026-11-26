<?php
/**
 * Sessoes temporarias do instalador dos alunos
 *
 * PORQUE EXISTE ISTO
 * ------------------
 * O executavel entregue aos alunos tem de levar alguma coisa para se
 * identificar. Nao ha cifra que resolva isso: o programa tem de conseguir ler o
 * segredo, logo o dono da maquina tambem consegue. Qualquer "chave escondida no
 * .exe" e um atraso, nao uma barreira.
 *
 * O que se pode mesmo fazer e reduzir o valor do que la esta:
 *
 *   - A chave de arranque (STUDENT_API_KEY) so serve para pedir uma sessao.
 *     Nao da acesso ao ProGet, nem ao painel, nem a apagar seja o que for.
 *   - A configuracao do feed (URL e credenciais) DEIXOU de estar no executavel.
 *     E entregue pelo servidor, so depois de o aluno estar autorizado, e so
 *     dentro de uma sessao valida.
 *   - A sessao expira (SESSAO_ALUNO_MINUTOS), fica presa ao IP e ao posto, e
 *     pode ser revogada.
 *   - Ha limite de sessoes por IP por hora, portanto uma chave extraida nao
 *     serve para abuso em massa.
 *
 * Resultado pratico: quem extrair a chave do .exe consegue, no maximo, fazer-se
 * passar por um instalador e pedir sessoes — que ficam registadas, limitadas e
 * revogaveis. Antes, conseguia a chave do ProGet e o acesso directo ao feed.
 */

require_once __DIR__ . '/Definicoes.php';

class SessaoAluno {

    /**
     * Abre uma sessao. Devolve o token em claro (so aqui e que ele existe).
     */
    public static function abrir(string $username, string $hostname): array {
        $db  = Database::getInstance();
        $ip  = Security::clientIp();

        // ── Travao de abuso ──────────────────────────────────────────────────
        $recentes = $db->one(
            "SELECT COUNT(*) AS n FROM SessaoInstalador
             WHERE ip = :ip AND criada_em >= datetime('now','-1 hour')",
            [':ip' => $ip]
        );
        if ((int)($recentes['n'] ?? 0) >= (int)Definicoes::valor('SESSAO_ALUNO_MAX_POR_IP')) {
            return ['ok' => false, 'erro' => 'Demasiados pedidos deste computador. Tente mais tarde.'];
        }

        // Guardar so o hash: se a base de dados for lida, os tokens activos
        // continuam a nao servir para nada.
        $token = Security::gerarSegredo(32);
        $db->run(
            "INSERT INTO SessaoInstalador (token_hash, username, hostname, ip, criada_em, expira_em)
             VALUES (:h, :u, :n, :ip, CURRENT_TIMESTAMP, datetime('now', :ttl))",
            [
                ':h'  => hash('sha256', $token),
                ':u'  => $username,
                ':n'  => $hostname,
                ':ip' => $ip,
                ':ttl'=> '+' . (int)Definicoes::valor('SESSAO_ALUNO_MINUTOS') . ' minutes',
            ]
        );

        return [
            'ok'      => true,
            'token'   => $token,
            'expira'  => (int)Definicoes::valor('SESSAO_ALUNO_MINUTOS'),
        ];
    }

    /**
     * Valida o header X-Session-Token. Devolve a linha da sessao ou null.
     */
    public static function validar(): ?array {
        $token = Security::header('X-Session-Token');
        return $token === '' ? null : self::validarToken($token);
    }

    /**
     * Valida um token em claro. A sessao tem de estar dentro do prazo, nao
     * revogada, e vinda do mesmo IP de onde foi aberta.
     */
    public static function validarToken(string $token): ?array {
        if ($token === '') return null;

        $s = Database::getInstance()->one(
            "SELECT * FROM SessaoInstalador
             WHERE token_hash = :h
               AND revogada = 0
               AND expira_em > CURRENT_TIMESTAMP",
            [':h' => hash('sha256', $token)]
        );
        if (!$s) return null;

        // Preso ao IP: um token copiado para outra maquina nao serve.
        if ($s['ip'] !== Security::clientIp()) return null;

        Database::getInstance()->run(
            "UPDATE SessaoInstalador SET ultimo_uso = CURRENT_TIMESTAMP WHERE id = :id",
            [':id' => (int)$s['id']]
        );
        return $s;
    }

    /**
     * Janela deslizante: enquanto o instalador estiver a descarregar, a sessao
     * nao expira a meio. Um pacote de 1 GB numa rede lenta pode passar
     * facilmente dos 45 minutos.
     */
    public static function prolongar(int $id): void {
        Database::getInstance()->run(
            "UPDATE SessaoInstalador
             SET expira_em = datetime('now', :ttl)
             WHERE id = :id AND revogada = 0
               AND expira_em < datetime('now', :ttl)",
            [':ttl' => '+' . (int)Definicoes::valor('SESSAO_ALUNO_MINUTOS') . ' minutes', ':id' => $id]
        );
    }

    /**
     * Configuracao do repositorio a entregar ao instalador autorizado.
     *
     * MODO 'proxy' (recomendado, por omissao)
     *   O Chocolatey aponta para o feed.php deste servidor e autentica-se com o
     *   TOKEN DA SESSAO. O ProGet fica fechado e a chave dele nunca sai daqui.
     *   O que chega ao portatil do aluno e um token que ja era dele, que expira
     *   e que nao serve para mais nada.
     *
     * MODO 'directo'
     *   O portatil fala directamente com o ProGet, com a chave do ProGet.
     *   Mais simples, mas essa chave passa a estar na maquina do aluno — que e
     *   administrador dela. Usar so se o proxy der problemas.
     */
    public static function configFeed(string $token): array {
        if (Definicoes::valor('FEED_ALUNOS_MODO') === 'directo') {
            return [
                'modo' => 'directo',
                'url'  => (string)Definicoes::valor('FEED_ALUNOS_URL'),
                'user' => (string)Definicoes::valor('FEED_ALUNOS_USER'),
                'pass' => Security::chaveActual(Definicoes::valor('FEED_ALUNOS_KEY')),
            ];
        }

        return [
            'modo' => 'proxy',
            'url'  => self::urlProxy(),
            'user' => 'aluno',          // ignorado pelo servidor; o que conta e a password
            'pass' => $token,           // o token da sessao
        ];
    }

    /** Endereco publico do feed.php */
    private static function urlProxy(): string {
        if (Definicoes::valor('FEED_PROXY_URL') !== '') {
            return rtrim(Definicoes::valor('FEED_PROXY_URL'), '/') . '/';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $host  = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
        // o installer_log.php e o feed.php vivem os dois em public/
        $dir   = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/\\');
        return ($https ? 'https://' : 'http://') . $host . $dir . '/feed.php/';
    }

    /** Revoga as sessoes de um utilizador (usado pelo painel) */
    public static function revogarDe(string $username): int {
        $db = Database::getInstance();
        $db->run(
            "UPDATE SessaoInstalador SET revogada = 1
             WHERE username = :u AND revogada = 0 AND expira_em > CURRENT_TIMESTAMP",
            [':u' => $username]
        );
        return $db->getConnection()->changes();
    }

    /** Limpeza periodica (cron) */
    public static function purgar(): int {
        $db = Database::getInstance();
        $db->run("DELETE FROM SessaoInstalador WHERE expira_em < datetime('now','-7 days')");
        return $db->getConnection()->changes();
    }
}
