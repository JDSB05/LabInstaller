<?php
/**
 * feed.php — repositório NuGet intermediado
 *
 * PORQUE EXISTE
 * -------------
 * O ProGet fica fechado. A chave do ProGet nunca sai deste servidor.
 *
 * O Chocolatey do portátil do aluno aponta para AQUI, não para o ProGet:
 *
 *     choco install spss --source http://servidor/labinstaller/feed.php/
 *                        --user aluno --password <token-da-sessao>
 *
 * Este ficheiro:
 *   1. valida o token de sessão (curto, preso ao IP, revogável);
 *   2. vai buscar ao ProGet com a chave verdadeira, por dentro do servidor;
 *   3. devolve, reescrevendo os endereços para voltarem a passar por aqui.
 *
 * O que isto resolve, comparado com dar a chave do ProGet ao portátil:
 *   - o aluno é administrador na máquina dele, por isso qualquer credencial
 *     que lá chegue é dele. Com este desenho, o que lhe chega é só um token
 *     que expira e que já lhe pertencia;
 *   - o token não serve para mais nada nem para outra pessoa;
 *   - quem não tenha sessão aberta não descarrega nada;
 *   - a credencial deixa de aparecer na linha de comandos do processo.
 *
 * O salto servidor→ProGet deve ser feito por loopback (FEED_ALUNOS_URL_INTERNO),
 * assim nem sequer há TLS pelo meio nem tráfego a sair da máquina.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Security.php';
require_once __DIR__ . '/../src/SessaoAluno.php';

// Ficheiros grandes: nada de buffers a encher a memória.
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
@ini_set('memory_limit', '256M');
@set_time_limit(0);
while (ob_get_level() > 0) ob_end_clean();

// ─────────────────────────────────────────────────────────────────────────────
//  Autenticação
// ─────────────────────────────────────────────────────────────────────────────

/** O Chocolatey envia HTTP Basic. Nem todos os SAPI preenchem PHP_AUTH_PW. */
function tokenDoPedido(): string {
    if (!empty($_SERVER['PHP_AUTH_PW'])) return (string)$_SERVER['PHP_AUTH_PW'];

    $auth = Security::header('Authorization');
    if ($auth === '') $auth = (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

    if (stripos($auth, 'Basic ') === 0) {
        $par = base64_decode(substr($auth, 6), true);
        if ($par !== false && strpos($par, ':') !== false) {
            return substr($par, strpos($par, ':') + 1);
        }
    }
    // Alternativa para testes e para clientes que não façam Basic
    return Security::header('X-Session-Token');
}

function exigirAutenticacao(string $motivo = 'Sessao invalida ou expirada'): void {
    header('WWW-Authenticate: Basic realm="LabInstaller"');
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    die($motivo . "\n");
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($metodo, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    die('Metodo nao suportado');
}

$ip = Security::clientIp();
if (Security::isRateLimited('feed:' . $ip)) {
    http_response_code(429);
    die('Demasiados pedidos');
}

$token  = tokenDoPedido();
$sessao = $token !== '' ? SessaoAluno::validarToken($token) : null;

if (!$sessao) {
    Security::registerFailure('feed:' . $ip, 40, 15);
    exigirAutenticacao();
}

// Downloads grandes podem passar do tempo da sessão: cada acesso ao feed
// empurra a validade para a frente (janela deslizante).
SessaoAluno::prolongar((int)$sessao['id']);

// ─────────────────────────────────────────────────────────────────────────────
//  Encaminhamento para o ProGet
// ─────────────────────────────────────────────────────────────────────────────

$caminho = $_SERVER['PATH_INFO'] ?? '/';
$query   = $_SERVER['QUERY_STRING'] ?? '';

// Endereço interno (loopback, sem TLS) para falar com o ProGet
$baseProGet = rtrim((string)Definicoes::valor('FEED_ALUNOS_URL_INTERNO'), '/');
// Endereço público deste proxy, para reescrever nas respostas
$baseProxy  = rtrim(urlProxy(), '/');

$destino = $baseProGet . $caminho . ($query !== '' ? '?' . $query : '');

/** URL absoluto deste ficheiro, tal como o cliente lhe chamou */
function urlProxy(): string {
    if (Definicoes::valor('FEED_PROXY_URL') !== '') return Definicoes::valor('FEED_PROXY_URL');
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host   = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/feed.php';
    return ($https ? 'https://' : 'http://') . $host . $script;
}

if (!function_exists('curl_init')) {
    http_response_code(500);
    die('A extensao cURL do PHP e necessaria para o feed intermediado.');
}

$ch = curl_init($destino);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER     => ['X-ApiKey: ' . Security::chaveActual(Definicoes::valor('FEED_ALUNOS_KEY')),
                               'Accept: application/atom+xml,application/xml,*/*'],
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 3,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 0,          // sem limite: pacotes de 1 GB existem
    CURLOPT_NOBODY         => ($metodo === 'HEAD'),
    // Se o salto interno for por HTTPS com a CA da escola, respeitar a config
    CURLOPT_SSL_VERIFYPEER => (bool)FEED_VERIFICAR_TLS,
    CURLOPT_SSL_VERIFYHOST => FEED_VERIFICAR_TLS ? 2 : 0,
]);

// ── Cabeçalhos: deixar passar só o que interessa ────────────────────────────
$tipoConteudo = '';
$tamanho      = null;
$codigo       = 200;

curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $linha) use (&$tipoConteudo, &$tamanho) {
    $l = trim($linha);
    if (stripos($l, 'Content-Type:') === 0)   $tipoConteudo = trim(substr($l, 13));
    if (stripos($l, 'Content-Length:') === 0) $tamanho = (int)trim(substr($l, 15));
    if (stripos($l, 'Content-Disposition:') === 0) header($l);
    return strlen($linha);
});

// ── XML é reescrito; binário é transmitido tal como vem ─────────────────────
$ehXml       = null;
$cabecalhosEnviados = false;

curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $dados) use (
    &$ehXml, &$cabecalhosEnviados, &$tipoConteudo, &$tamanho, $baseProGet, $baseProxy
) {
    if ($ehXml === null) {
        $ehXml = (stripos($tipoConteudo, 'xml') !== false
               || stripos($tipoConteudo, 'atom') !== false
               || stripos($tipoConteudo, 'json') !== false);
    }
    if (!$cabecalhosEnviados) {
        if ($tipoConteudo !== '') header('Content-Type: ' . $tipoConteudo);
        // O tamanho muda quando se reescreve o XML, por isso só se envia no binário
        if (!$ehXml && $tamanho !== null) header('Content-Length: ' . $tamanho);
        $cabecalhosEnviados = true;
    }

    if ($ehXml) {
        // Os endereços dentro do XML apontam para o ProGet; passam a apontar
        // para aqui, senão o Chocolatey ia bater à porta do ProGet directamente
        // (e sem credenciais).
        $dados = str_ireplace($baseProGet, $baseProxy, $dados);
        // Alguns ProGet devolvem o URL público em vez do interno
        if (Definicoes::valor('FEED_ALUNOS_URL') !== '') {
            $dados = str_ireplace(rtrim(Definicoes::valor('FEED_ALUNOS_URL'), '/'), $baseProxy, $dados);
        }
    }
    echo $dados;
    flush();
    return strlen($dados);
});

$ok     = curl_exec($ch);
$codigo = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$erro   = curl_error($ch);
curl_close($ch);

if ($ok === false && !$cabecalhosEnviados) {
    error_log("feed.php: falha ao contactar o ProGet ({$destino}): {$erro}");
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    die("Repositorio de software indisponivel.\n");
}

if ($codigo >= 400 && !$cabecalhosEnviados) {
    error_log("feed.php: ProGet devolveu {$codigo} em {$destino}");
    http_response_code($codigo === 404 ? 404 : 502);
}
